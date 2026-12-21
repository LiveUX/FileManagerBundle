<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Model\DirectoryListing;
use LiveUX\FileManagerBundle\Model\FileItem;
use LiveUX\FileManagerBundle\Model\FolderItem;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Theme\FileManagerThemes;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Environment;

final class ApiController implements ResetInterface
{
    private const int MAX_BULK_DELETE_ITEMS = 200;
    private const int MAX_TEXT_PREVIEW_BYTES = 65536;
    private const int MAX_JSON_BODY_BYTES = 1_048_576;
    private const int MIN_HYBRID_CLIENT_LIMIT = 50;
    private const int MAX_HYBRID_CLIENT_LIMIT = 5000;
    private const array ALLOWED_DIALOG_MODES = ['modal', 'offcanvas', 'inline'];
    private const array ALLOWED_TYPE_FILTERS = ['all', 'image', 'video', 'doc', 'folder'];
    private const array SAFE_TEXT_PREVIEW_EXTENSIONS = [
        'txt', 'md', 'markdown', 'json', 'yaml', 'yml',
        'csv', 'css', 'scss', 'ts', 'sql', 'log', 'toml',
    ];

    private readonly FileManagerAuthorizer $authorizer;

    /** @var array<string, ?object> */
    private array $resolvedLazyServices = [];

    /** @var array<string, array{json: string, etag: string}> */
    private array $i18nPayloadCache = [];

    /** @var array<string, array{download: ?string, thumb: ?string}> */
    private array $fastUrlBasesCache = [];

    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly VolumeRegistry $volumeRegistry,
        private readonly ?DirectoryLister $directoryLister = null,
        private readonly ?FileOperationsService $operations = null,
        private readonly ?RemoteUrlImporter $remoteUrlImporter = null,
        private readonly ?TrashManager $trashManager = null,
        private readonly DirectoryCacheManager $cacheManager = new DirectoryCacheManager(),
        private readonly ?ThumbnailManager $thumbnailManager = null,
        private readonly PathNormalizer $pathNormalizer = new PathNormalizer(),
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
        private readonly ?Environment $twig = null,
        private readonly CsrfRequestValidator $csrfValidator = new CsrfRequestValidator(),
        ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?Security $security = null,
        private readonly FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private readonly ?IconSetRegistry $iconSetRegistry = null,
        private readonly MessageTranslator $messageTranslator = new MessageTranslator(),
        private readonly ?StorageQuotaChecker $quotaChecker = null,
        private readonly ?ZipArchiveService $zipArchiveService = null,
        private readonly ?ShareLinkService $shareLinkService = null,
        private readonly ?AssetEnrichmentService $aiEnrichmentService = null,
        private readonly ?AssetUsageGuardService $usageGuardService = null,
        private readonly ?UploadManager $uploadManager = null,
        private readonly ?ProfileFileScanner $profileFileScanner = null,
        private readonly ?CloudErrorClassifier $cloudErrorClassifier = null,
        private readonly ?CacheInvalidationListener $cacheInvalidationListener = null,
        private readonly ?FlysystemStorageFactory $storageFactory = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?MetadataSyncListener $metadataSyncListener = null,
        private readonly ?ContainerInterface $lazyServices = null,
        private readonly ?CacheItemPoolInterface $cachePool = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function reset(): void
    {
        $this->fastUrlBasesCache = [];
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param T|null          $direct
     *
     * @return T|null
     */
    private function resolveLazyService(string $key, string $class, ?object $direct): ?object
    {
        if ($direct !== null) {
            return $direct;
        }
        if (array_key_exists($key, $this->resolvedLazyServices)) {
            $cached = $this->resolvedLazyServices[$key];

            return $cached instanceof $class ? $cached : null;
        }
        $resolved = ($this->lazyServices !== null && $this->lazyServices->has($key))
            ? $this->lazyServices->get($key)
            : null;
        $typed = $resolved instanceof $class ? $resolved : null;
        $this->resolvedLazyServices[$key] = $typed;

        return $typed;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     * @param T|null          $direct
     *
     * @return T
     */
    private function requireLazyService(string $key, string $class, ?object $direct): object
    {
        $service = $this->resolveLazyService($key, $class, $direct);
        if ($service === null) {
            throw new RuntimeException(sprintf('Required ApiController service "%s" is not configured.', $key));
        }

        return $service;
    }

    private function getDirectoryLister(): DirectoryLister
    {
        return $this->requireLazyService('directoryLister', DirectoryLister::class, $this->directoryLister);
    }

    private function getSecurity(): ?Security
    {
        return $this->resolveLazyService('security', Security::class, $this->security);
    }

    private function getCloudErrorClassifier(): CloudErrorClassifier
    {
        return $this->resolveLazyService('cloudErrorClassifier', CloudErrorClassifier::class, $this->cloudErrorClassifier)
            ?? new CloudErrorClassifier();
    }

    private function getStorageFactory(): ?FlysystemStorageFactory
    {
        return $this->resolveLazyService('storageFactory', FlysystemStorageFactory::class, $this->storageFactory);
    }

    private function getUrlGenerator(): UrlGeneratorInterface
    {
        return $this->requireLazyService('urlGenerator', UrlGeneratorInterface::class, $this->urlGenerator);
    }

    private function getTwig(): Environment
    {
        return $this->requireLazyService('twig', Environment::class, $this->twig);
    }

    private function getOperations(): FileOperationsService
    {
        return $this->requireLazyService('operations', FileOperationsService::class, $this->operations);
    }

    private function getRemoteUrlImporter(): RemoteUrlImporter
    {
        return $this->requireLazyService('remoteUrlImporter', RemoteUrlImporter::class, $this->remoteUrlImporter);
    }

    private function getTrashManager(): TrashManager
    {
        return $this->requireLazyService('trashManager', TrashManager::class, $this->trashManager);
    }

    private function getThumbnailManager(): ThumbnailManager
    {
        return $this->requireLazyService('thumbnailManager', ThumbnailManager::class, $this->thumbnailManager);
    }

    private function getIconSetRegistry(): ?IconSetRegistry
    {
        return $this->resolveLazyService('iconSetRegistry', IconSetRegistry::class, $this->iconSetRegistry);
    }

    private function getQuotaChecker(): ?StorageQuotaChecker
    {
        return $this->resolveLazyService('quotaChecker', StorageQuotaChecker::class, $this->quotaChecker);
    }

    private function hasQuotaCheckerConfigured(): bool
    {
        return $this->quotaChecker !== null
            || ($this->lazyServices !== null && $this->lazyServices->has('quotaChecker'));
    }

    /**
     * Returns the quota summary for list/trash payloads without instantiating `StorageQuotaChecker`
     * when `storage_quota` is unset or non-positive on the profile.
     *
     * @return array{
     *     enabled: bool,
     *     usedBytes: int,
     *     maxBytes: int,
     *     remainingBytes: int,
     *     percent: float,
     *     usedFormatted: string,
     *     maxFormatted: string,
     *     remainingFormatted: string
     * }|null
     */
    private function resolveQuotaSummaryForPayload(ProfileConfig $profile, string $volumeName, bool $canViewRoot): ?array
    {
        if (!$canViewRoot || ($profile->ui['show_quota'] ?? true) === false || !$this->hasQuotaCheckerConfigured()) {
            return null;
        }

        if (
            $profile->storageQuota === null
            || trim($profile->storageQuota) === ''
            || ByteSizeParser::parse($profile->storageQuota) <= 0
        ) {
            return [
                'enabled' => false,
                'usedBytes' => 0,
                'maxBytes' => 0,
                'remainingBytes' => 0,
                'percent' => 0.0,
                'usedFormatted' => '0 B',
                'maxFormatted' => '',
                'remainingFormatted' => '',
            ];
        }

        return $this->getQuotaChecker()?->getQuotaSummary($profile, $volumeName);
    }

    private function getZipArchiveService(): ?ZipArchiveService
    {
        return $this->resolveLazyService('zipArchiveService', ZipArchiveService::class, $this->zipArchiveService);
    }

    private function getShareLinkService(): ?ShareLinkService
    {
        return $this->resolveLazyService('shareLinkService', ShareLinkService::class, $this->shareLinkService);
    }

    private function getAiEnrichmentService(): ?AssetEnrichmentService
    {
        return $this->resolveLazyService('aiEnrichmentService', AssetEnrichmentService::class, $this->aiEnrichmentService);
    }

    private function getUsageGuardService(): ?AssetUsageGuardService
    {
        return $this->resolveLazyService('usageGuardService', AssetUsageGuardService::class, $this->usageGuardService);
    }

    private function getUploadManager(): ?UploadManager
    {
        return $this->resolveLazyService('uploadManager', UploadManager::class, $this->uploadManager);
    }

    private function getProfileFileScanner(): ?ProfileFileScanner
    {
        return $this->resolveLazyService('profileFileScanner', ProfileFileScanner::class, $this->profileFileScanner);
    }

    private function getCacheInvalidationListener(): ?CacheInvalidationListener
    {
        return $this->resolveLazyService('cacheInvalidationListener', CacheInvalidationListener::class, $this->cacheInvalidationListener);
    }

    private function getMetadataSyncListener(): ?MetadataSyncListener
    {
        return $this->resolveLazyService('metadataSyncListener', MetadataSyncListener::class, $this->metadataSyncListener);
    }

    public function dialog(Request $request): Response
    {
        $profile = null;
        try {
            $q = $request->query->all();
            $rawProfile = $this->scalarString($q, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $rawVol = $this->scalarString($q, 'volume', '');
            $volStr = $rawVol !== '' ? $rawVol : null;
            $rawPath = $this->scalarString($q, 'path', '');
            $multiple = $this->scalarBool($q, 'multiple', false);
            $rawMode = $this->scalarString($q, 'mode', 'modal');
            $mode = in_array($rawMode, self::ALLOWED_DIALOG_MODES, true) ? $rawMode : 'modal';
            $rawIconSetStr = $this->scalarString($q, 'iconSet', '');
            $rawIconSet = $rawIconSetStr !== '' ? $rawIconSetStr : null;
            $rawLocaleStr = $this->scalarString($q, 'locale', '');
            $rawLocale = $rawLocaleStr !== '' ? $rawLocaleStr : null;
            $rawThemeStr = $this->scalarString($q, 'theme', '');
            $rawTheme = $rawThemeStr !== '' ? $rawThemeStr : null;
            $rawType = strtolower(trim($this->scalarString($q, 'type', 'all')));
            $safeType = in_array($rawType, self::ALLOWED_TYPE_FILTERS, true) ? $rawType : 'all';
            $omitShared = $this->scalarBool($q, 'omitShared', false);

            $profile = $this->configProvider->getProfile($profileName);
            $resolvedVol = $this->volumeRegistry->getVolumeForProfile($profile, $volStr);
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        } catch (AccessDeniedException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);

            return $this->plainTextErrorResponse(
                $this->messageTranslator->translateException($e, $locale),
                Response::HTTP_FORBIDDEN,
            );
        } catch (FileManagerException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);

            return $this->plainTextErrorResponse(
                $this->messageTranslator->translateException($e, $locale),
                Response::HTTP_BAD_REQUEST,
            );
        }

        $locale = $this->messageTranslator->resolveLocale($request, $profile);
        if (!$this->isGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $resolvedVol->name)) {
            return $this->plainTextErrorResponse(
                $this->messageTranslator->trans('errors.access_denied', [], $locale, 'Access denied.'),
                Response::HTTP_FORBIDDEN,
            );
        }

        $safeIconSet = $this->sanitizeDynamicIconSet($rawIconSet);
        $safeLocale = is_string($rawLocale) && MessageTranslator::isValidLocaleString($rawLocale)
            ? trim($rawLocale)
            : null;
        $safeTheme = FileManagerThemes::sanitizeDynamic($rawTheme);

        // Materialize CSRF token in session before releasing the session lock ahead of SSR storage I/O.
        if (($profile->security['csrf_protection'] ?? true) === true) {
            $this->csrfValidator->getTokenValue();
        }
        SessionLockReleaser::release($request, $this->tokenStorage);

        $html = $this->getTwig()->render('@LiveUXFileManager/components/DialogFrame.html.twig', [
            'profile' => $profileName,
            'volume' => $volStr,
            'path' => $cleanPath,
            'multiple' => $multiple,
            'mode' => $mode,
            'iconSet' => $safeIconSet,
            'locale' => $safeLocale,
            'theme' => $safeTheme,
            'typeFilter' => $safeType,
            'omitShared' => $omitShared,
        ]);

        $response = new Response($html);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->headers->set('X-LiveUX-FM-Dialog', '1');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * Public cacheable translation catalog for lazy browser modules (modals, context menus,
     * lightbox, image editor, trash, quota breakdown). Keeps SSR HTML ~5 KB smaller by shipping
     * only ~45 first-paint keys inline and hydrating the rest once per locale/version.
     */
    public function i18n(Request $request): JsonResponse
    {
        $q = $request->query->all();
        $rawLocaleParam = $q['locale'] ?? '';
        $rawVersionParam = $q['v'] ?? '';
        if (is_array($rawLocaleParam) || is_array($rawVersionParam)) {
            return $this->privateJsonResponse(['error' => 'Invalid query parameter.', 'code' => 'errors.invalid_json'], Response::HTTP_BAD_REQUEST);
        }

        $rawLocale = is_scalar($rawLocaleParam) ? trim((string) $rawLocaleParam) : '';
        $requestedLocale = MessageTranslator::isValidLocaleString($rawLocale) ? $rawLocale : 'en';
        $locale = $this->messageTranslator->resolveEffectiveCatalogLocale($requestedLocale);
        $hasVersion = is_scalar($rawVersionParam) && trim((string) $rawVersionParam) !== '';
        SessionLockReleaser::release($request, $this->tokenStorage);

        $cacheKey = FileManagerBundle::VERSION . ':' . $locale;
        if (!isset($this->i18nPayloadCache[$cacheKey])) {
            $cachedEntry = $this->readI18nPayloadFromPool($cacheKey);
            if ($cachedEntry === null) {
                $messages = $this->messageTranslator->transMany(BrowserComponent::ALL_JS_I18N_KEYS, $locale);
                $encoded = json_encode($messages, JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
                if (!is_string($encoded)) {
                    return $this->privateJsonResponse([
                        'ok' => false,
                        'error' => 'Unable to encode translation catalog.',
                        'code' => 'errors.action_failed',
                    ], Response::HTTP_INTERNAL_SERVER_ERROR);
                }
                $cachedEntry = [
                    'json' => $encoded,
                    'etag' => sha1($cacheKey . ':' . $encoded),
                ];
                $this->writeI18nPayloadToPool($cacheKey, $cachedEntry);
            }
            if (count($this->i18nPayloadCache) >= 16) {
                $this->i18nPayloadCache = array_slice($this->i18nPayloadCache, -8, null, true);
            }
            $this->i18nPayloadCache[$cacheKey] = $cachedEntry;
        }
        $cached = $this->i18nPayloadCache[$cacheKey];

        $response = new JsonResponse($cached['json'], Response::HTTP_OK, [], true);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', $hasVersion ? 'public, max-age=86400, immutable' : 'public, max-age=3600, must-revalidate');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setEtag($cached['etag'], false);
        if ($response->isNotModified($request)) {
            return $response;
        }

        return $response;
    }

    /**
     * @return array{json: string, etag: string}|null
     */
    private function readI18nPayloadFromPool(string $cacheKey): ?array
    {
        if ($this->cachePool === null) {
            return null;
        }

        try {
            $item = $this->cachePool->getItem('liveux_fm_i18n_' . hash('xxh128', $cacheKey));
            if (!$item->isHit()) {
                return null;
            }
            $val = $item->get();
            if (is_array($val) && is_string($val['json'] ?? null) && is_string($val['etag'] ?? null)) {
                return ['json' => $val['json'], 'etag' => $val['etag']];
            }
        } catch (Throwable) {
        }

        return null;
    }

    /**
     * @param array{json: string, etag: string} $entry
     */
    private function writeI18nPayloadToPool(string $cacheKey, array $entry): void
    {
        if ($this->cachePool === null) {
            return;
        }

        try {
            $item = $this->cachePool->getItem('liveux_fm_i18n_' . hash('xxh128', $cacheKey));
            $item->set($entry);
            $item->expiresAfter(86400);
            $this->cachePool->save($item);
        } catch (Throwable) {
        }
    }

    public function list(Request $request): JsonResponse
    {
        $profile = null;
        try {
            $q = $request->query->all();
            $rawProfile = $this->scalarString($q, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $volumeName = $this->scalarString($q, 'volume', '');
            $path = $this->scalarString($q, 'path', '');
            $all = $this->scalarBool($q, 'all', false);
            $compact = $this->scalarBool($q, 'compact', false);
            $recursive = $this->scalarBool($q, 'recursive', false);
            $forceRefresh = $this->scalarBool($q, 'refresh', false);
            $allowFallback = $this->scalarBool($q, 'fallback', false);
            $includeTree = $this->scalarBool($q, 'includeTree', false);
            $page = $all ? 1 : ($this->parseStrictBoundedIntQuery($q['page'] ?? null, 1, PHP_INT_MAX, 'page') ?? 1);
            $rawPerPage = $q['perPage'] ?? null;
            if (is_array($rawPerPage)) {
                throw new FileManagerException('Parameter "perPage" must be a scalar integer.', 'errors.invalid_json');
            }
            $requestedPerPage = $this->parseBoundedIntQuery($rawPerPage, 1, 500);
            $hybridLimit = $this->resolveHybridClientLimit($q, $all, $recursive);
            $perPage = $all
                ? ($hybridLimit ?? 10000)
                : $requestedPerPage;
            $rawTypeFilter = ($all && !$recursive && $hybridLimit === null) ? 'all' : $this->scalarString($q, 'type', 'all');
            $typeFilter = strtolower(trim($rawTypeFilter));
            $filesOnly = $this->scalarBool($q, 'filesOnly', false);
            $emptyByFilterConflict = false;
            if ($filesOnly) {
                if ($typeFilter === 'all' || $typeFilter === '') {
                    $typeFilter = 'file';
                } elseif ($typeFilter === 'folder') {
                    $emptyByFilterConflict = true;
                }
            }
            $search = ($all && !$recursive && $hybridLimit === null) ? '' : $this->scalarString($q, 'search', '');
            $sortBy = $this->scalarString($q, 'sortBy', 'name');
            $sortDir = $this->scalarString($q, 'sortDir', 'asc');

            $profile = $this->configProvider->getProfile($profileName);
            $vol = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName !== '' ? $volumeName : null);
            $cleanPath = $this->pathNormalizer->normalize($path);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $vol->name);
            $forceRefresh = $forceRefresh && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, $cleanPath, $vol->name);
            SessionLockReleaser::release($request, $this->tokenStorage);

            $fallbackApplied = false;
            $requestedCleanPath = $cleanPath;
            if ($cleanPath !== '' && ($allowFallback || $forceRefresh)) {
                $resolved = $this->getDirectoryLister()->resolveExistingPath($profile, $vol, $cleanPath, false);
                if ($resolved['path'] !== $cleanPath) {
                    $cleanPath = $resolved['path'];
                    $fallbackApplied = $resolved['fallbackApplied'];
                    $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
                    $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $vol->name);
                    $canClearFallback = $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, $cleanPath, $vol->name);
                    if ($canClearFallback) {
                        $canInvalidateRootTreeForFallback = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $vol->name)
                            && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $vol->name);
                        $this->getDirectoryLister()->invalidateFallbackCaches($profile, $vol, $requestedCleanPath, $cleanPath, $canInvalidateRootTreeForFallback);
                    }
                    $forceRefresh = $forceRefresh && $canClearFallback;
                }
            }

            $canViewRoot = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $vol->name);
            $wantsInlineTree = $includeTree && $canViewRoot && ($profile->ui['show_folder_tree'] ?? true) !== false;
            $allowTreeRefresh = $forceRefresh && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $vol->name);
            $inlineTree = null;
            $prewarmedCloudTree = false;
            $treeAlreadyRefreshed = false;
            if ($wantsInlineTree && !($recursive && trim($search) !== '') && (!$vol->isLocalFilesystem() || $allowTreeRefresh)) {
                // Run the tree scan BEFORE list() on cloud volumes (warms __tree__, __quota__, and <=250 subfolder
                // listings in 1 ListObjectsV2 call) and on local ?refresh=1&includeTree=1 requests (prevents a
                // double full-volume recursive scan for folder counts + inline tree in the same request).
                $inlineTree = $this->getDirectoryLister()->listFullTree($profile, $vol->name, 6, $allowTreeRefresh);
                $prewarmedCloudTree = !$vol->isLocalFilesystem();
                $treeAlreadyRefreshed = $allowTreeRefresh;
            }

            $skipRedundantCloudRefresh = $prewarmedCloudTree
                && $allowTreeRefresh
                && $this->getDirectoryLister()->wasDirectoryPrewarmedInRequest($profile, $vol, $cleanPath);
            $hybridFallbackSize = max(1, $requestedPerPage ?? (int) ($profile->ui['per_page'] ?? 24));
            $useRecursiveListing = $recursive && (trim($search) !== '' || $filesOnly || $typeFilter === 'file');
            if ($emptyByFilterConflict) {
                $listing = new DirectoryListing(
                    items: [],
                    total: 0,
                    page: 1,
                    perPage: max(1, $requestedPerPage ?? $hybridFallbackSize),
                    totalPages: 1,
                    fromCache: false,
                    durationMs: 0.0,
                    serverPaginated: !$all,
                );
            } else {
                $listing = $useRecursiveListing
                    ? $this->getDirectoryLister()->searchRecursive(
                        profile: $profile,
                        volumeName: $vol->name,
                        basePath: $cleanPath,
                        search: $search,
                        typeFilter: $typeFilter,
                        maxResults: 300,
                        sortBy: $sortBy,
                        sortDirection: $sortDir,
                        forceRefresh: $forceRefresh && !$skipRedundantCloudRefresh,
                    )
                    : $this->getDirectoryLister()->list(
                        profile: $profile,
                        volumeName: $vol->name,
                        path: $cleanPath,
                        page: $page,
                        perPage: $perPage,
                        typeFilter: $typeFilter,
                        search: $search,
                        sortBy: $sortBy,
                        sortDirection: $sortDir,
                        forceRefresh: $forceRefresh && !$skipRedundantCloudRefresh,
                        treeAlreadyRefreshed: $treeAlreadyRefreshed,
                        hybridLimit: $hybridLimit,
                        hybridFallbackPerPage: $hybridFallbackSize,
                    );
            }

            $serverPaginated = (!$all && !$recursive) || $listing->serverPaginated;
            $responseItems = $listing->items;
            $responsePage = $listing->page;
            $responsePerPage = $listing->perPage;
            $responseTotalPages = $listing->totalPages;
            if ($useRecursiveListing && !$emptyByFilterConflict && $requestedPerPage !== null && !$all && ($filesOnly || $typeFilter === 'file') && trim($search) === '') {
                $responsePerPage = max(1, $requestedPerPage);
                $responseTotalPages = max(1, (int) ceil($listing->total / $responsePerPage));
                $responsePage = min(max(1, $page), $responseTotalPages);
                $responseItems = array_slice($listing->items, ($responsePage - 1) * $responsePerPage, $responsePerPage);
                $serverPaginated = true;
            }

            $hasFileItems = false;
            foreach ($responseItems as $item) {
                if ($item instanceof FileItem) {
                    $hasFileItems = true;
                    break;
                }
            }
            $urlTemplates = $hasFileItems
                ? $this->resolveFastItemUrlBases()
                : ['download' => null, 'thumb' => null];
            $downloadPrefix = null;
            $thumbPrefix = null;
            if (!$compact && $hasFileItems) {
                $encodedProfileVolQuery = 'profile=' . rawurlencode($profile->name) . '&volume=' . rawurlencode($vol->name) . '&path=';
                $downloadPrefix = $urlTemplates['download'] !== null ? $urlTemplates['download'] . '?' . $encodedProfileVolQuery : null;
                $thumbPrefix = $urlTemplates['thumb'] !== null ? $urlTemplates['thumb'] . '?' . $encodedProfileVolQuery : null;
            }
            $serialized = [];
            foreach ($responseItems as $item) {
                $serialized[] = $this->serializeItem(
                    $item,
                    $profile->name,
                    $vol->name,
                    $urlTemplates['download'],
                    $urlTemplates['thumb'],
                    $compact,
                    $downloadPrefix,
                    $thumbPrefix,
                );
            }

            if ($wantsInlineTree && $inlineTree === null) {
                $inlineTree = $this->getDirectoryLister()->listFullTree($profile, $vol->name, 6, $allowTreeRefresh);
            }

            $quota = $this->resolveQuotaSummaryForPayload($profile, $vol->name, $canViewRoot);

            $payload = [
                'ok' => true,
                'volume' => $vol->name,
                'volumeLabel' => $vol->label,
                'path' => $cleanPath,
                'fallbackApplied' => $fallbackApplied,
                'recursive' => $useRecursiveListing,
                'serverPaginated' => $serverPaginated,
                'filterApplied' => $serverPaginated,
                'breadcrumbs' => $this->buildBreadcrumbs($cleanPath),
                'items' => $serialized,
                'total' => $listing->total,
                'page' => $responsePage,
                'perPage' => $responsePerPage,
                'totalPages' => $responseTotalPages,
                'fromCache' => $listing->fromCache,
                'durationMs' => $listing->durationMs,
                'quota' => $quota,
            ];
            if ($compact) {
                $payload['compact'] = true;
                $urlBases = $urlTemplates;
                if (!$vol->isLocalFilesystem()) {
                    $urlBases['noCreatedAt'] = true;
                }
                $payload['urlBases'] = $urlBases;
            }
            if ($inlineTree !== null) {
                $payload['tree'] = $inlineTree;
            }

            return $this->privateConditionalJsonResponse($request, $payload);
        } catch (AccessDeniedException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_BAD_REQUEST, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->filesystemErrorJsonResponse($e, Response::HTTP_BAD_GATEWAY, $request, $profile);
        }
    }

    public function tree(Request $request): JsonResponse
    {
        $profile = null;
        try {
            $q = $request->query->all();
            $rawProfile = $this->scalarString($q, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $volumeName = $this->scalarString($q, 'volume', '');
            $rawPath = $this->scalarString($q, 'path', '');
            $full = $this->scalarBool($q, 'full', false);
            $forceRefresh = $this->scalarBool($q, 'refresh', false);

            $profile = $this->configProvider->getProfile($profileName);
            $vol = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName !== '' ? $volumeName : null);
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $vol->name);
            SessionLockReleaser::release($request, $this->tokenStorage);

            if ($full) {
                $this->assertGranted($profile, FileManagerPermissions::VIEW, '', $vol->name);
                $allowTreeRefresh = $forceRefresh
                    && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $vol->name);

                return $this->privateConditionalJsonResponse($request, [
                    'ok' => true,
                    'volume' => $vol->name,
                    'folders' => $this->getDirectoryLister()->listFullTree($profile, $vol->name, 6, $allowTreeRefresh),
                ]);
            }

            $allowDirRefresh = $forceRefresh && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, $cleanPath, $vol->name);
            $folders = $this->getDirectoryLister()->listSubfolders($profile, $vol->name, $cleanPath, $allowDirRefresh);
            $result = [];
            foreach ($folders as $folder) {
                $result[] = [
                    'name' => $folder->name,
                    'path' => $folder->path,
                    'parent' => $cleanPath,
                    'color' => $folder->metadata->color,
                    'icon' => $folder->metadata->icon,
                    'pinned' => $folder->metadata->pinned,
                    'itemCount' => $folder->itemCount,
                ];
            }

            return $this->privateConditionalJsonResponse($request, ['ok' => true, 'volume' => $vol->name, 'folders' => $result]);
        } catch (AccessDeniedException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_BAD_REQUEST, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->filesystemErrorJsonResponse($e, Response::HTTP_BAD_GATEWAY, $request, $profile);
        }
    }

    public function trash(Request $request): JsonResponse
    {
        $profile = null;
        try {
            $q = $request->query->all();
            $rawProfile = $this->scalarString($q, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $volumeName = $this->scalarString($q, 'volume', '');
            $profile = $this->configProvider->getProfile($profileName);
            $vol = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName !== '' ? $volumeName : null);
            if (($profile->trash['enabled'] ?? true) !== true) {
                throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
            }
            $trashManager = $this->getTrashManager();
            $canAccessRootTrash = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $vol->name)
                && (
                    $this->isGranted($profile, FileManagerPermissions::DELETE, '', $vol->name)
                    || $this->isGranted($profile, FileManagerPermissions::TRASH_RESTORE, '', $vol->name)
                    || $this->isGranted($profile, FileManagerPermissions::TRASH_PURGE, '', $vol->name)
                );

            if (!$canAccessRootTrash && !$this->canAttemptTrashScan($profile)) {
                throw new AccessDeniedException('Access denied.', 'errors.access_denied');
            }

            SessionLockReleaser::release($request, $this->tokenStorage);
            $visibleEntries = $trashManager->listTrash($profile, $vol->name, true);

            if (!$canAccessRootTrash && $visibleEntries === []) {
                throw new AccessDeniedException('Access denied.', 'errors.access_denied');
            }

            $entries = array_map(static fn ($e): array => [
                'id' => $e->id,
                'name' => $e->name,
                'originalPath' => $e->originalPath,
                'isFolder' => $e->isFolder,
                'size' => $e->size,
                'deletedAt' => date('Y-m-d H:i', $e->deletedAt),
                'deletedAtTs' => $e->deletedAt,
            ], $visibleEntries);

            $canViewRoot = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $vol->name);
            $quota = $this->resolveQuotaSummaryForPayload($profile, $vol->name, $canViewRoot);

            return $this->privateJsonResponse([
                'ok' => true,
                'entries' => $entries,
                'quota' => $quota,
            ]);
        } catch (AccessDeniedException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_BAD_REQUEST, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->filesystemErrorJsonResponse($e, Response::HTTP_BAD_GATEWAY, $request, $profile);
        }
    }

    public function previewText(Request $request): JsonResponse
    {
        $profile = null;
        try {
            $q = $request->query->all();
            $rawProfile = $this->scalarString($q, 'profile', 'default');
            $profileName = $rawProfile !== '' ? $rawProfile : 'default';
            $volumeName = $this->scalarString($q, 'volume', '');
            $rawPath = $this->scalarString($q, 'path', '');

            $requestDate = new DateTimeImmutable();
            $profile = $this->configProvider->getProfile($profileName);
            $vol = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName !== '' ? $volumeName : null, $requestDate);
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $vol->name);

            $ext = PathNormalizer::extensionUtf8($cleanPath);
            if ($cleanPath === '' || !in_array($ext, self::SAFE_TEXT_PREVIEW_EXTENSIONS, true)) {
                throw new FileManagerException('Text preview is not supported for this file type.', 'errors.preview_unsupported');
            }

            SessionLockReleaser::release($request, $this->tokenStorage);
            [$size, $rawContent] = $this->readPreviewTextWithFastPath($profile, $vol, $cleanPath, $requestDate);

            $decodedProbe = \LiveUX\FileManagerBundle\Util\UnicodeHelper::decodeTextPreview($rawContent, self::MAX_TEXT_PREVIEW_BYTES + 1);
            if ($decodedProbe === null) {
                throw new FileManagerException('Binary files cannot be previewed as text.', 'errors.preview_unsupported');
            }
            $expandedPastLimit = strlen($decodedProbe) > self::MAX_TEXT_PREVIEW_BYTES;
            $decodedText = $expandedPastLimit
                ? mb_strcut($decodedProbe, 0, self::MAX_TEXT_PREVIEW_BYTES, 'UTF-8')
                : $decodedProbe;

            return $this->privateConditionalJsonResponse($request, [
                'ok' => true,
                'name' => PathNormalizer::basenameUtf8($cleanPath),
                'extension' => $ext,
                'content' => $decodedText,
                'truncated' => $size > self::MAX_TEXT_PREVIEW_BYTES || strlen($rawContent) > self::MAX_TEXT_PREVIEW_BYTES || $expandedPastLimit,
                'size' => $size,
            ]);
        } catch (AccessDeniedException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_FORBIDDEN, $request, $profile);
        } catch (FileManagerException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_BAD_REQUEST, $request, $profile);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->filesystemErrorJsonResponse($e, Response::HTTP_BAD_GATEWAY, $request, $profile);
        }
    }

    public function action(Request $request): JsonResponse
    {
        $rawBody = $this->readBoundedRequestBody($request, self::MAX_JSON_BODY_BYTES);
        if ($rawBody === null) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $payload = json_decode($rawBody, true, 16);
        if (!is_array($payload)) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_BAD_REQUEST);
        }

        if (
            (array_key_exists('action', $payload) && !is_string($payload['action']))
            || (array_key_exists('profile', $payload) && !is_string($payload['profile']) && $payload['profile'] !== null)
            || (array_key_exists('volume', $payload) && !is_string($payload['volume']) && $payload['volume'] !== null)
        ) {
            $locale = $this->messageTranslator->resolveLocale($request);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans('errors.invalid_json', [], $locale, 'Invalid JSON payload.'),
                'code' => 'errors.invalid_json',
            ], Response::HTTP_BAD_REQUEST);
        }

        $action = is_string($payload['action'] ?? null) ? $payload['action'] : '';
        $profileName = is_string($payload['profile'] ?? null) && $payload['profile'] !== '' ? $payload['profile'] : 'default';
        $volumeName = is_string($payload['volume'] ?? null) && $payload['volume'] !== '' ? $payload['volume'] : null;

        $profile = null;
        try {
            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (FileManagerException $e) {
                // Validate CSRF even when profile does not exist to prevent unauthenticated profile enumeration.
                $this->csrfValidator->assertValid($request, null);

                throw $e;
            }
            $locale = $this->messageTranslator->resolveLocale($request, $profile, $payload);
            $this->csrfValidator->assertValid($request, $profile);
            SessionLockReleaser::release($request, $this->tokenStorage);
            $result = $this->dispatchAction($action, $profile, $volumeName, $payload, $locale);
            if (is_array($result)) {
                return $this->privateJsonResponse(['ok' => true, ...$result]);
            }

            return $this->privateJsonResponse(['ok' => true, 'message' => $result]);
        } catch (AccessDeniedException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_FORBIDDEN, $request, $profile, $payload);
        } catch (FileManagerException $e) {
            return $this->errorJsonResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY, $request, $profile, $payload);
        } catch (FilesystemException|RuntimeException $e) {
            return $this->filesystemErrorJsonResponse($e, Response::HTTP_UNPROCESSABLE_ENTITY, $request, $profile, $payload);
        }
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return string|array<string, mixed>
     */
    private function dispatchAction(string $action, ProfileConfig $profile, ?string $volumeName, array $payload, string $locale): string|array
    {
        return match ($action) {
            'createFolder' => $this->handleCreateFolder($profile, $volumeName, $payload, $locale),
            'rename' => $this->handleRename($profile, $volumeName, $payload, $locale),
            'clone' => $this->handleClone($profile, $volumeName, $payload, $locale),
            'move' => $this->handleMove($profile, $volumeName, $payload, $locale),
            'bulkMove' => $this->handleBulkMove($profile, $volumeName, $payload, $locale),
            'checkUsage' => $this->handleCheckUsage($profile, $volumeName, $payload),
            'delete' => $this->handleDelete($profile, $volumeName, $payload, $locale),
            'restoreTrash' => $this->handleRestoreTrash($profile, $volumeName, $payload, $locale),
            'purgeTrash' => $this->handlePurgeTrash($profile, $volumeName, $payload, $locale),
            'emptyTrash' => $this->handleEmptyTrash($profile, $volumeName, $locale),
            'saveMetadata' => $this->handleSaveMetadata($profile, $volumeName, $payload, $locale),
            'saveFileMetadata' => $this->handleSaveFileMetadata($profile, $volumeName, $payload, $locale),
            'togglePin' => $this->handleTogglePin($profile, $volumeName, $payload, $locale),
            'extractZip' => $this->handleExtractZip($profile, $volumeName, $payload, $locale),
            'createShareLink' => $this->handleCreateShareLink($profile, $volumeName, $payload, $locale),
            'suggestFileMetadata' => $this->handleSuggestFileMetadata($profile, $volumeName, $payload, $locale),
            'quotaDetails' => $this->handleQuotaDetails($profile, $volumeName),
            'clearCache' => $this->handleClearCache($profile, $volumeName, $payload, $locale),
            'importUrl' => $this->handleImportUrl($profile, $volumeName, $payload, $locale),
            'abortUpload' => $this->handleAbortUpload($profile, $volumeName, $payload),
            default => throw new FileManagerException(sprintf('Unknown action "%s".', $action), 'errors.unknown_action', ['%action%' => $action]),
        };
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{path: string, message: string}
     */
    private function handleCreateFolder(ProfileConfig $profile, ?string $vol, array $p, string $locale): array
    {
        $ifNotExists = $this->strictBool($p, 'ifNotExists', false);
        $created = $this->getOperations()->createFolder(
            $profile,
            $this->requireString($p, 'parentPath', ''),
            $this->requireString($p, 'name', ''),
            $vol,
            $ifNotExists,
        );

        return [
            'path' => $created,
            'message' => $this->messageTranslator->trans('messages.folder_created', ['%name%' => PathNormalizer::basenameUtf8($created)], $locale, 'Folder created: %name%'),
        ];
    }

    /**
     * @param array<string, mixed> $bag
     */
    private function scalarString(array $bag, string $key, string $default = ''): string
    {
        $val = $bag[$key] ?? null;
        if (is_string($val)) {
            return $val;
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }
        if (is_array($val)) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a scalar string.', $key), 'errors.invalid_json');
        }

        return $default;
    }

    /**
     * @param array<string, mixed> $bag
     */
    private function scalarBool(array $bag, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $bag) || $bag[$key] === null || $bag[$key] === '') {
            return $default;
        }

        return $this->parseStrictBoolValue($bag[$key], $key);
    }

    /**
     * @param array<string, mixed> $bag
     */
    private function strictBool(array $bag, string $key, bool $default = false): bool
    {
        if (!array_key_exists($key, $bag) || $bag[$key] === null) {
            return $default;
        }

        return $this->parseStrictBoolValue($bag[$key], $key);
    }

    private function parseStrictBoolValue(mixed $value, string $key): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_array($value) || is_object($value)) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a boolean.', $key), 'errors.invalid_json');
        }
        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a boolean.', $key), 'errors.invalid_json');
        }

        return $parsed;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireOptionalString(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return null;
        }
        if (!is_string($payload[$key])) {
            throw new FileManagerException(sprintf('Parameter "%s" must be a string.', $key), 'errors.invalid_json');
        }

        return $payload[$key];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function parseOptionalPatternString(array $payload, string $key, string $pattern): ?string
    {
        $raw = $this->requireOptionalString($payload, $key);
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match($pattern, $trimmed) !== 1) {
            throw new FileManagerException(sprintf('Parameter "%s" has an invalid format.', $key), 'errors.invalid_json');
        }

        return $trimmed;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function parseMetadataTags(array $payload): array
    {
        if (!array_key_exists('tags', $payload) || $payload['tags'] === null) {
            return [];
        }
        $raw = $payload['tags'];
        if (is_string($raw)) {
            return \LiveUX\FileManagerBundle\Metadata\FolderMetadata::sanitizeTags($raw);
        }
        if (!is_array($raw)) {
            throw new FileManagerException('Parameter "tags" must be a string or array of strings.', 'errors.invalid_json');
        }
        foreach ($raw as $item) {
            if (!is_string($item)) {
                throw new FileManagerException('Parameter "tags" must contain only strings.', 'errors.invalid_json');
            }
        }

        return \LiveUX\FileManagerBundle\Metadata\FolderMetadata::sanitizeTags($raw);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{x: float, y: float}|null
     */
    private function parseMetadataFocalPoint(array $payload): ?array
    {
        if (!array_key_exists('focalPoint', $payload) || $payload['focalPoint'] === null) {
            return null;
        }
        $focalPoint = \LiveUX\FileManagerBundle\Metadata\FolderMetadata::sanitizeFocalPoint($payload['focalPoint']);
        if ($focalPoint === null) {
            throw new FileManagerException('Parameter "focalPoint" must contain finite numeric x and y coordinates.', 'errors.invalid_json');
        }

        return $focalPoint;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function parseOptionalTtl(array $payload): ?int
    {
        if (!array_key_exists('ttl', $payload) || $payload['ttl'] === null) {
            return null;
        }
        $rawTtl = $payload['ttl'];
        if (is_int($rawTtl)) {
            if ($rawTtl < 0) {
                throw new FileManagerException('Parameter "ttl" must be a non-negative integer.', 'errors.invalid_json');
            }

            return $rawTtl;
        }
        if (!is_string($rawTtl)) {
            throw new FileManagerException('Parameter "ttl" must be a non-negative integer.', 'errors.invalid_json');
        }
        $trimmedTtl = trim($rawTtl);
        if ($trimmedTtl === '') {
            return null;
        }
        if (!ctype_digit($trimmedTtl)) {
            throw new FileManagerException('Parameter "ttl" must be a non-negative integer.', 'errors.invalid_json');
        }
        $digits = ltrim($trimmedTtl, '0');
        if ($digits === '') {
            return 0;
        }

        return strlen($digits) > 18 ? PHP_INT_MAX : (int) $digits;
    }

    /** @param array<string, mixed> $p */
    private function handleRename(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $renamed = $this->getOperations()->rename($profile, $this->requireString($p, 'path', ''), $this->requireString($p, 'newName', ''), $vol);

        return $this->messageTranslator->trans('messages.renamed', ['%name%' => PathNormalizer::basenameUtf8($renamed)], $locale, 'Renamed to: %name%');
    }

    /** @param array<string, mixed> $p */
    private function handleClone(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $cloned = $this->getOperations()->cloneItem($profile, $this->requireString($p, 'path', ''), $this->requireString($p, 'newName', ''), $vol);

        return $this->messageTranslator->trans('messages.cloned', ['%name%' => PathNormalizer::basenameUtf8($cloned)], $locale, 'Cloned: %name%');
    }

    /** @param array<string, mixed> $p */
    private function handleMove(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $isCopy = $this->strictBool($p, 'isCopy', false);
        $rawTargetVol = $this->requireString($p, 'targetVolume', '');
        $targetVol = $rawTargetVol !== '' ? $rawTargetVol : null;
        $this->getOperations()->moveOrCopy($profile, $this->requireString($p, 'sourcePath', ''), $this->requireString($p, 'targetDir', ''), $isCopy, $vol, $targetVol);

        return $isCopy
            ? $this->messageTranslator->trans('messages.copied', [], $locale, 'Copied successfully.')
            : $this->messageTranslator->trans('messages.moved', [], $locale, 'Moved successfully.');
    }

    /** @param array<string, mixed> $p */
    private function handleBulkMove(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $rawInputPaths = $p['paths'] ?? [];
        if (!is_array($rawInputPaths)) {
            throw new FileManagerException('Parameter "paths" must be an array of strings.', 'errors.invalid_json');
        }
        if (count($rawInputPaths) > self::MAX_BULK_DELETE_ITEMS) {
            throw new FileManagerException(sprintf('Maximum %d items can be moved in a single request.', self::MAX_BULK_DELETE_ITEMS), 'errors.bulk_move_limit', ['%max%' => self::MAX_BULK_DELETE_ITEMS]);
        }
        $rawPaths = [];
        foreach ($rawInputPaths as $item) {
            if (!is_string($item)) {
                throw new FileManagerException('Parameter "paths" must contain only strings.', 'errors.invalid_json');
            }
            $rawPaths[] = $item;
        }

        $isCopy = $this->strictBool($p, 'isCopy', false);
        $targetDir = $this->requireString($p, 'targetDir', '');
        $rawTargetVol = $this->requireString($p, 'targetVolume', '');
        $targetVol = $rawTargetVol !== '' ? $rawTargetVol : null;

        $sourceVolume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $paths = $this->pruneNestedPaths($rawPaths, $sourceVolume->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin'));
        if ($paths === []) {
            throw new FileManagerException('No valid items selected.', 'errors.zip_no_selection');
        }

        // Pre-validate and transfer all selected paths in a single pass with parallel S3 CopyObject/DeleteObjects batching
        // (`moveOrCopyBatch` enforces stricter `assertPathAndAncestorsGranted()` on target + every source path).
        $executeMoves = fn () => $this->getOperations()->moveOrCopyBatch($profile, $paths, $targetDir, $isCopy, $vol, $targetVol, $this->getUsageGuardService());
        $this->runInBulkListenerBatch($executeMoves);

        $count = count($paths);

        return $isCopy
            ? $this->messageTranslator->trans('messages.bulk_copied', ['%count%' => $count], $locale, '%count% item(s) copied.')
            : $this->messageTranslator->trans('messages.bulk_moved', ['%count%' => $count], $locale, '%count% item(s) moved.');
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array<string, mixed>
     */
    private function handleCheckUsage(ProfileConfig $profile, ?string $vol, array $p): array
    {
        $rawInputPaths = $p['paths'] ?? [];
        if (!is_array($rawInputPaths)) {
            throw new FileManagerException('Parameter "paths" must be an array of strings.', 'errors.invalid_json');
        }
        if (count($rawInputPaths) > self::MAX_BULK_DELETE_ITEMS) {
            throw new FileManagerException(sprintf('Maximum %d items can be deleted in a single request.', self::MAX_BULK_DELETE_ITEMS), 'errors.bulk_delete_limit', ['%max%' => self::MAX_BULK_DELETE_ITEMS]);
        }
        $paths = [];
        foreach ($rawInputPaths as $item) {
            if (!is_string($item)) {
                throw new FileManagerException('Parameter "paths" must contain only strings.', 'errors.invalid_json');
            }
            $paths[] = $item;
        }

        $resolvedVol = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        if ($paths === []) {
            $this->assertGranted($profile, FileManagerPermissions::VIEW, '', $resolvedVol->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, '', $resolvedVol->name);
        }
        $normalizedPaths = [];
        foreach ($paths as $rawPath) {
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            $this->fileSecurityGuard->assertNotTrashAncestor($cleanPath, $profile);
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $resolvedVol->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, $cleanPath, $resolvedVol->name);
            $normalizedPaths[] = $cleanPath;
        }
        $usageGuard = $this->getUsageGuardService();
        if ($usageGuard === null || !$usageGuard->isEnabledForProfile($profile)) {
            return [
                'enabled' => false,
                'policy' => AssetUsageGuardService::POLICY_WARN,
                'blocked' => false,
                'totalUsages' => 0,
                'truncated' => false,
                'items' => [],
            ];
        }

        $knownIsFolderMap = [];
        if ($normalizedPaths !== []) {
            $knownIsFolderMap = $this->getOperations()->preValidateDeleteItems($profile, $normalizedPaths, $resolvedVol->name, false, null, false);
        }

        return $usageGuard->inspectPaths($profile, $normalizedPaths, $resolvedVol->name, $knownIsFolderMap);
    }

    /** @param array<string, mixed> $p */
    private function handleDelete(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $rawInputPaths = $p['paths'] ?? [];
        if (!is_array($rawInputPaths)) {
            throw new FileManagerException('Parameter "paths" must be an array of strings.', 'errors.invalid_json');
        }
        if (count($rawInputPaths) > self::MAX_BULK_DELETE_ITEMS) {
            throw new FileManagerException(sprintf('Maximum %d items can be deleted in a single request.', self::MAX_BULK_DELETE_ITEMS), 'errors.bulk_delete_limit', ['%max%' => self::MAX_BULK_DELETE_ITEMS]);
        }
        $rawPaths = [];
        foreach ($rawInputPaths as $item) {
            if (!is_string($item)) {
                throw new FileManagerException('Parameter "paths" must contain only strings.', 'errors.invalid_json');
            }
            $rawPaths[] = $item;
        }

        $user = $this->getSecurity()?->getUser()?->getUserIdentifier();
        $forcePermanent = $this->strictBool($p, 'force', false);

        $resolvedVol = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $paths = $this->pruneNestedPaths($rawPaths, $resolvedVol->isLocalFilesystem() && (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin'));
        if ($paths === []) {
            throw new FileManagerException('No valid items selected.', 'errors.zip_no_selection');
        }

        $trashEnabled = ($profile->trash['enabled'] ?? true) === true;
        $needsPurgePerm = $forcePermanent && $trashEnabled;
        foreach ($paths as $path) {
            $this->assertGranted($profile, FileManagerPermissions::VIEW, $path, $resolvedVol->name);
            $this->assertGranted($profile, FileManagerPermissions::DELETE, $path, $resolvedVol->name);
            if ($needsPurgePerm) {
                $this->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, $path, $resolvedVol->name);
            }
        }

        // Pre-validate all selected paths in a single pass and batch permanent/trash cloud deletes via S3 CommandPool.
        $deleteCallback = fn (): bool => $this->getOperations()->deleteBatch($profile, $paths, $vol, $forcePermanent, $user, $this->getUsageGuardService());
        $executeDeletes = ($trashEnabled && !$forcePermanent)
            ? fn (): bool => $this->getTrashManager()->withBulkTrashBatch($deleteCallback)
            : $deleteCallback;
        $trashed = $this->runInBulkListenerBatch($executeDeletes);

        $count = count($paths);

        return $trashed
            ? $this->messageTranslator->trans('messages.deleted_to_trash', ['%count%' => $count], $locale, '%count% item(s) moved to Trash.')
            : $this->messageTranslator->trans('messages.deleted_permanently', ['%count%' => $count], $locale, '%count% item(s) permanently deleted.');
    }

    /**
     * Removes duplicate paths and any child path whose ancestor folder is already queued for deletion.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function pruneNestedPaths(array $paths, bool $caseInsensitive = false): array
    {
        $normalized = [];
        foreach ($paths as $raw) {
            $clean = $this->pathNormalizer->normalize($raw);
            if ($clean === '') {
                continue;
            }
            $dedupKey = $caseInsensitive ? mb_strtolower($clean, 'UTF-8') : $clean;
            $normalized[$dedupKey] ??= $clean;
        }

        $sorted = array_values($normalized);
        usort($sorted, static fn (string $a, string $b): int => (substr_count($a, '/') <=> substr_count($b, '/')) ?: (strlen($a) <=> strlen($b)));

        $kept = [];
        $keptKeySet = [];
        foreach ($sorted as $candidate) {
            $candidateKey = $caseInsensitive ? mb_strtolower($candidate, 'UTF-8') : $candidate;
            $covered = false;
            $cursor = $candidateKey;
            while (($pos = strrpos($cursor, '/')) !== false) {
                $cursor = substr($cursor, 0, $pos);
                if ($cursor !== '' && isset($keptKeySet[$cursor])) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                $kept[] = $candidate;
                $keptKeySet[$candidateKey] = true;
            }
        }

        return $kept;
    }

    /** @param array<string, mixed> $p */
    private function handleRestoreTrash(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        if (($profile->trash['enabled'] ?? true) !== true) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $canRoot = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
            && $this->isGranted($profile, FileManagerPermissions::TRASH_RESTORE, '', $volume->name);
        if (!$canRoot && !$this->canAttemptTrashScan($profile)) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $trashId = trim($this->requireString($p, 'trashId', ''));
        if (!$canRoot && $trashId === '') {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $existing = $this->getTrashManager()->findEntry($profile, $trashId, $volume->name, !$profile->isVoterEnabled());
        if ($existing === null) {
            if (!$canRoot) {
                throw new AccessDeniedException('Access denied.', 'errors.access_denied');
            }
        } else {
            $targetAuthPath = $this->pathNormalizer->normalize($existing->originalPath);
            if (!$this->isGranted($profile, FileManagerPermissions::VIEW, $targetAuthPath, $volume->name)) {
                if (!$canRoot) {
                    throw new AccessDeniedException('Access denied.', 'errors.access_denied');
                }

                throw new FileManagerException(sprintf('Trash entry "%s" was not found.', $trashId), 'errors.trash_entry_not_found', ['%id%' => $trashId]);
            }
            $this->assertGranted($profile, FileManagerPermissions::TRASH_RESTORE, $targetAuthPath, $volume->name);
        }
        $entry = $this->getTrashManager()->restore($profile, $trashId, $volume->name, true, $existing);

        return $this->messageTranslator->trans('messages.restored', ['%name%' => $entry->name], $locale, 'Restored: %name%');
    }

    /** @param array<string, mixed> $p */
    private function handlePurgeTrash(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        if (($profile->trash['enabled'] ?? true) !== true) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $canRoot = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
            && $this->isGranted($profile, FileManagerPermissions::TRASH_PURGE, '', $volume->name);
        if (!$canRoot && !$this->canAttemptTrashScan($profile)) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $trashId = trim($this->requireString($p, 'trashId', ''));
        if (!$canRoot && $trashId === '') {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $existing = $this->getTrashManager()->findEntry($profile, $trashId, $volume->name, !$profile->isVoterEnabled());
        if ($existing === null) {
            if (!$canRoot) {
                throw new AccessDeniedException('Access denied.', 'errors.access_denied');
            }

            throw new FileManagerException(sprintf('Trash entry "%s" was not found.', $trashId), 'errors.trash_entry_not_found', ['%id%' => $trashId]);
        }
        $targetAuthPath = $this->pathNormalizer->normalize($existing->originalPath);
        if (!$this->isGranted($profile, FileManagerPermissions::VIEW, $targetAuthPath, $volume->name)) {
            if (!$canRoot) {
                throw new AccessDeniedException('Access denied.', 'errors.access_denied');
            }

            throw new FileManagerException(sprintf('Trash entry "%s" was not found.', $trashId), 'errors.trash_entry_not_found', ['%id%' => $trashId]);
        }
        $this->assertGranted($profile, FileManagerPermissions::TRASH_PURGE, $targetAuthPath, $volume->name);
        $this->getTrashManager()->deletePermanently($profile, $trashId, $volume->name, true, $existing);

        return $this->messageTranslator->trans('messages.purged', [], $locale, 'Item permanently deleted.');
    }

    private function handleEmptyTrash(ProfileConfig $profile, ?string $vol, string $locale): string
    {
        if (($profile->trash['enabled'] ?? true) !== true) {
            throw new AccessDeniedException('Trash is disabled for this profile.', 'errors.access_denied');
        }
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $canRoot = $this->isGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
            && $this->isGranted($profile, FileManagerPermissions::TRASH_PURGE, '', $volume->name);
        if (!$canRoot && !$this->canAttemptTrashScan($profile)) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
        $executeEmpty = fn (): int => $this->getTrashManager()->purgeExpired($profile, $volume->name, 0, true, !$canRoot);
        $count = $this->runInBulkListenerBatch($executeEmpty);

        return $this->messageTranslator->trans('messages.trash_emptied', ['%count%' => $count], $locale, 'Trash emptied (%count% item(s)).');
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    private function runInBulkListenerBatch(callable $callback): mixed
    {
        $metaSync = $this->getMetadataSyncListener();
        $wrapped = $metaSync !== null
            ? fn () => $metaSync->runInBatch($callback)
            : $callback;

        $cacheInvalidator = $this->getCacheInvalidationListener();

        return $cacheInvalidator !== null
            ? $cacheInvalidator->runInBatch($wrapped)
            : $wrapped();
    }

    private function canAttemptTrashScan(ProfileConfig $profile): bool
    {
        if (!$profile->isVoterEnabled() || !$this->authorizer->hasExternalVoters()) {
            return false;
        }
        if ($profile->getPermissionRule('view') === false) {
            return false;
        }
        $sec = $this->getSecurity();
        if ($sec !== null && $sec->getUser() === null) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $p */
    private function handleSaveMetadata(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $safeColor = $this->parseOptionalPatternString($p, 'color', '/^#[0-9a-fA-F]{6}$/');
        $iconExplicit = array_key_exists('icon', $p);
        $safeIcon = $this->parseOptionalPatternString($p, 'icon', '/^[a-zA-Z0-9:_-]{1,40}$/');
        $pinned = (array_key_exists('pinned', $p) && $p['pinned'] !== null) ? $this->parseStrictBoolValue($p['pinned'], 'pinned') : null;

        $this->getOperations()->updateFolderAppearance(
            $profile,
            $this->requireString($p, 'path', ''),
            $safeColor,
            $safeIcon,
            $pinned,
            $vol,
            $iconExplicit,
        );

        return $this->messageTranslator->trans('messages.metadata_saved', [], $locale, 'Folder appearance updated.');
    }

    /** @param array<string, mixed> $p */
    private function handleSaveFileMetadata(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $alt = $this->requireOptionalString($p, 'alt');
        $title = $this->requireOptionalString($p, 'title');
        $caption = $this->requireOptionalString($p, 'caption');
        $tags = $this->parseMetadataTags($p);
        $focalPoint = $this->parseMetadataFocalPoint($p);

        $this->getOperations()->updateFileMetadata(
            $profile,
            $this->requireString($p, 'path', ''),
            $alt,
            $title,
            $caption,
            $tags,
            $focalPoint,
            $vol,
        );

        return $this->messageTranslator->trans('messages.file_metadata_saved', [], $locale, 'File metadata updated.');
    }

    /** @param array<string, mixed> $p */
    private function handleExtractZip(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $zipArchiveService = $this->getZipArchiveService();
        if ($zipArchiveService === null) {
            throw new FileManagerException('ZIP extraction service is unavailable.', 'errors.zip_extract_disabled');
        }

        $rawTargetDir = $this->requireString($p, 'targetDir', '');
        $targetDir = trim($rawTargetDir) !== '' ? $rawTargetDir : null;
        $archivePath = $this->requireString($p, 'path', '');
        $extract = fn (): array => $zipArchiveService->extractArchive($profile, $archivePath, $targetDir, $vol);
        $cacheInvalidator = $this->getCacheInvalidationListener();
        $result = $cacheInvalidator !== null
            ? $cacheInvalidator->runInBatch($extract)
            : $extract();

        return $this->messageTranslator->trans(
            'messages.zip_extracted',
            ['%count%' => $result['extracted'], '%dir%' => '/' . $result['targetDir']],
            $locale,
            'Extracted %count% file(s) to %dir%.',
        );
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{url: string, expiresAt: int, ttlSeconds: int, message: string}
     */
    private function handleCreateShareLink(ProfileConfig $profile, ?string $vol, array $p, string $locale): array
    {
        $shareLinkService = $this->getShareLinkService();
        if ($shareLinkService === null) {
            throw new FileManagerException('Signed share links are disabled or unavailable.', 'errors.share_disabled');
        }

        $ttl = $this->parseOptionalTtl($p);
        $inline = $this->strictBool($p, 'inline', false);
        $signed = $shareLinkService->createSignedUrl(
            $profile,
            $this->requireString($p, 'path', ''),
            $vol,
            $ttl,
            $inline,
        );

        return [
            'url' => $signed['url'],
            'expiresAt' => $signed['expiresAt'],
            'ttlSeconds' => $signed['ttlSeconds'],
            'message' => $this->messageTranslator->trans('messages.share_link_created', [], $locale, 'Signed share link generated.'),
        ];
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{suggestion: array<string, mixed>, message: string}
     */
    private function handleSuggestFileMetadata(ProfileConfig $profile, ?string $vol, array $p, string $locale): array
    {
        $aiEnrichmentService = $this->getAiEnrichmentService();
        if ($aiEnrichmentService === null) {
            throw new FileManagerException('AI enrichment is disabled or unavailable.', 'errors.ai_unavailable');
        }

        // Respect profile-configured `ai.locale` unless an explicit `aiLocale` override was sent.
        $rawAiLocale = $this->requireOptionalString($p, 'aiLocale');
        $explicitAiLocale = ($rawAiLocale !== null && trim($rawAiLocale) !== '') ? trim($rawAiLocale) : null;
        $hasProfileAiLocale = is_string($profile->ai['locale'] ?? null) && trim($profile->ai['locale']) !== '';
        $aiLocaleOverride = $explicitAiLocale ?? ($hasProfileAiLocale ? null : $locale);

        $suggestion = $aiEnrichmentService->suggestMetadata(
            $profile,
            $this->requireString($p, 'path', ''),
            $vol,
            $aiLocaleOverride,
        );

        return [
            'suggestion' => $suggestion->toArray(),
            'message' => $this->messageTranslator->trans('messages.ai_suggested', [], $locale, 'AI metadata suggestions ready.'),
        ];
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{pinned: bool, message: string}
     */
    private function handleTogglePin(ProfileConfig $profile, ?string $vol, array $p, string $locale): array
    {
        $pinned = $this->getOperations()->toggleFolderPin($profile, $this->requireString($p, 'path', ''), $vol);

        return [
            'pinned' => $pinned,
            'message' => $pinned
                ? $this->messageTranslator->trans('messages.folder_pinned', [], $locale, 'Folder pinned to Quick Access.')
                : $this->messageTranslator->trans('messages.folder_unpinned', [], $locale, 'Folder removed from Quick Access.'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function handleQuotaDetails(ProfileConfig $profile, ?string $vol): array
    {
        if (($profile->ui['show_quota'] ?? true) !== true || ($profile->ui['show_quota_details'] ?? true) !== true) {
            throw new AccessDeniedException('Storage quota details are disabled for this profile.', 'errors.access_denied');
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, '', $volume->name);

        $quotaChecker = $this->getQuotaChecker();
        if ($quotaChecker === null) {
            return [
                'volume' => $volume->name,
                'volumeLabel' => $volume->label,
                'summary' => [
                    'enabled' => false,
                    'usedBytes' => 0,
                    'maxBytes' => 0,
                    'remainingBytes' => 0,
                    'percent' => 0.0,
                    'usedFormatted' => '0 B',
                    'maxFormatted' => '',
                    'remainingFormatted' => '',
                ],
                'counts' => ['files' => 0, 'folders' => 0, 'trashFiles' => 0, 'trashBytes' => 0, 'trashFormatted' => '0 B', 'trashPercent' => 0.0],
                'categories' => [],
                'topFolders' => [],
                'largestFiles' => [],
                'capped' => false,
            ];
        }

        return $quotaChecker->getDetailedBreakdown($profile, $volume->name);
    }

    /** @param array<string, mixed> $p */
    private function handleClearCache(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $cleanPath = $this->pathNormalizer->normalize($this->requireString($p, 'path', ''));
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);

        $scope = $this->requireString($p, 'scope', 'dir');
        if (!in_array($scope, ['dir', 'profile', 'thumbs'], true)) {
            throw new FileManagerException('Invalid cache scope.', 'errors.action_failed');
        }
        $authPath = ($scope === 'thumbs' || $scope === 'profile') ? '' : $cleanPath;
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $authPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::CLEAR_CACHE, $authPath, $volume->name);

        if ($scope === 'thumbs' || $scope === 'profile') {
            foreach ($profile->volumes as $profVol) {
                if ($profVol !== $volume->name) {
                    $this->assertGranted($profile, FileManagerPermissions::VIEW, '', $profVol);
                    $this->assertGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $profVol);
                }
            }
        }

        if ($scope === 'thumbs') {
            $this->clearProfileThumbnailsSafely($profile);

            return $this->messageTranslator->trans('messages.cache_thumbs_cleared', [], $locale, 'Thumbnail cache cleared.');
        }

        if ($scope === 'profile') {
            $usesUserId = false;
            foreach ($this->volumeRegistry->getRawVolumesForProfile($profile) as $rawVol) {
                if (ShareLinkService::volumeUsesUserIdToken($rawVol, $profile)) {
                    $usesUserId = true;
                    break;
                }
            }
            if ($usesUserId) {
                $volNames = $profile->volumes !== [] ? $profile->volumes : [$volume->name];
                $scopes = [];
                foreach ($volNames as $profVolName) {
                    $resolvedProfVol = $this->volumeRegistry->getVolumeForProfile($profile, $profVolName);
                    $rootCanon = $this->pathNormalizer->buildCanonicalKey($resolvedProfVol, '', $profile->basePath);
                    $scopes[] = $this->cacheManager->resolveVolumeScopeForRoot($rootCanon);
                }
                $this->cacheManager->invalidateBatch([], $scopes);
            } else {
                $this->cacheManager->invalidateProfile($profile->name);
            }

            return $this->messageTranslator->trans('messages.cache_profile_cleared', [], $locale, 'Profile cache cleared.');
        }

        $keys = [$this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath)];
        if (
            $this->isGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
            && $this->isGranted($profile, FileManagerPermissions::CLEAR_CACHE, '', $volume->name)
        ) {
            $keys[] = $this->pathNormalizer->buildCanonicalKey($volume, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
        }
        $this->cacheManager->invalidateBatch($keys);

        return $this->messageTranslator->trans('messages.cache_dir_cleared', [], $locale, 'Directory cache cleared.');
    }

    private function clearProfileThumbnailsSafely(ProfileConfig $profile): void
    {
        $cacheDir = (string) ($profile->thumbnail['cache_dir'] ?? '');
        if ($cacheDir === '') {
            return;
        }

        if ($this->isThumbnailCacheDirShared($profile, $cacheDir)) {
            $scanner = $this->getProfileFileScanner();
            if ($scanner === null) {
                return;
            }
            $thumbManager = $this->getThumbnailManager();
            foreach ($this->volumeRegistry->getVolumesForProfile($profile) as $vol) {
                $deletedCount = 0;
                foreach ($scanner->iterateRasterImages($profile, $vol, '', FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS) as $img) {
                    if (++$deletedCount > 5000) {
                        break;
                    }
                    if (!$this->isGranted($profile, FileManagerPermissions::VIEW, $img['path'], $vol->name)) {
                        continue;
                    }
                    $thumbManager->deleteCachedThumbnail($profile, $img['canonical']);
                }
            }

            return;
        }

        $this->getThumbnailManager()->clearCacheDir($cacheDir);
    }

    private function isThumbnailCacheDirShared(ProfileConfig $profile, string $cacheDir): bool
    {
        foreach ($this->volumeRegistry->getRawVolumesForProfile($profile) as $rawVol) {
            if (ShareLinkService::volumeUsesUserIdToken($rawVol, $profile)) {
                return true;
            }
        }

        $real = realpath($cacheDir);
        $rawTarget = str_replace('\\', '/', rtrim($real !== false ? $real : $cacheDir, '/\\'));
        $targetKey = (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin')
            ? PathNormalizer::foldCaseInsensitivePath($rawTarget)
            : $rawTarget;

        foreach ($this->configProvider->getProfileNames() as $name) {
            if ($name === $profile->name) {
                continue;
            }
            $dir = (string) ($this->configProvider->getProfile($name)->thumbnail['cache_dir'] ?? '');
            if ($dir === '') {
                continue;
            }
            $otherReal = realpath($dir);
            $rawOther = str_replace('\\', '/', rtrim($otherReal !== false ? $otherReal : $dir, '/\\'));
            $otherKey = (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin')
                ? PathNormalizer::foldCaseInsensitivePath($rawOther)
                : $rawOther;
            if ($otherKey === $targetKey || $this->cacheDirsOverlap($targetKey, $otherKey)) {
                return true;
            }
        }

        return false;
    }

    private function cacheDirsOverlap(string $a, string $b): bool
    {
        if ($a === '' || $b === '') {
            return false;
        }

        return str_starts_with($a . '/', $b . '/') || str_starts_with($b . '/', $a . '/');
    }

    /** @param array<string, mixed> $p */
    private function handleImportUrl(ProfileConfig $profile, ?string $vol, array $p, string $locale): string
    {
        $result = $this->getRemoteUrlImporter()->import(
            $profile,
            $this->requireString($p, 'url', ''),
            $this->requireString($p, 'targetDir', ''),
            $vol,
        );

        return $this->messageTranslator->trans('messages.url_imported', ['%name%' => $result['name']], $locale, 'Imported: %name%');
    }

    /**
     * @param array<string, mixed> $p
     *
     * @return array{aborted: bool}
     */
    private function handleAbortUpload(ProfileConfig $profile, ?string $vol, array $p): array
    {
        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $vol);
        $cleanPath = $this->pathNormalizer->normalize($this->requireString($p, 'path', ''));
        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->assertGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name);
        $this->assertGranted($profile, FileManagerPermissions::UPLOAD, $cleanPath, $volume->name);
        $uploadId = $this->requireString($p, 'uploadId', '');
        $aborted = $uploadId !== '' && ($this->getUploadManager()?->abortChunkedUpload($profile, $uploadId, $volume->name, $cleanPath) ?? false);

        return ['aborted' => $aborted];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function requireString(array $payload, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return $default;
        }

        $val = $payload[$key];
        if (is_string($val)) {
            return $val;
        }

        throw new FileManagerException(sprintf('Expected string parameter for "%s".', $key), 'errors.invalid_json');
    }

    /**
     * Resolves static route prefixes once per listing so serializing large folders does not
     * invoke Symfony's UrlGenerator up to 3x per file item.
     *
     * @return array{download: ?string, thumb: ?string}
     */
    private function resolveFastItemUrlBases(): array
    {
        $urlGen = $this->getUrlGenerator();
        $ctx = $urlGen->getContext();
        $params = $ctx->getParameters();
        $paramsKey = '';
        $cacheable = true;
        if ($params !== []) {
            ksort($params);
            $encoded = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                $paramsKey = $encoded;
            } else {
                $cacheable = false;
            }
        }
        if (!$cacheable) {
            return [
                'download' => $this->probeStaticQueryRouteBase('liveux_file_manager_download'),
                'thumb' => $this->probeStaticQueryRouteBase('liveux_file_manager_thumb'),
            ];
        }
        $baseKey = $ctx->getScheme() . '|' . $ctx->getHost() . '|' . $ctx->getHttpPort() . '|' . $ctx->getHttpsPort() . '|' . $ctx->getBaseUrl() . '|' . $paramsKey;
        if (isset($this->fastUrlBasesCache[$baseKey])) {
            return $this->fastUrlBasesCache[$baseKey];
        }
        if (count($this->fastUrlBasesCache) >= 8) {
            $this->fastUrlBasesCache = [];
        }

        return $this->fastUrlBasesCache[$baseKey] = [
            'download' => $this->probeStaticQueryRouteBase('liveux_file_manager_download'),
            'thumb' => $this->probeStaticQueryRouteBase('liveux_file_manager_thumb'),
        ];
    }

    private function probeStaticQueryRouteBase(string $routeName): ?string
    {
        try {
            $base = $this->getUrlGenerator()->generate($routeName);
            if ($base === '' || str_contains($base, '?')) {
                return null;
            }
            $probe = $this->getUrlGenerator()->generate($routeName, [
                'profile' => '__p__',
                'volume' => '__v__',
                'path' => '__k__',
            ]);

            return $probe === ($base . '?profile=__p__&volume=__v__&path=__k__') ? $base : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function resolveHybridClientLimit(array $query, bool $all, bool $recursive): ?int
    {
        if (!$all || $recursive || !array_key_exists('hybridLimit', $query)) {
            return null;
        }

        return $this->parseStrictBoundedIntQuery($query['hybridLimit'], self::MIN_HYBRID_CLIENT_LIMIT, self::MAX_HYBRID_CLIENT_LIMIT, 'hybridLimit');
    }

    private function parseStrictBoundedIntQuery(mixed $raw, int $min, int $max, string $key): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_array($raw) || is_bool($raw) || is_object($raw) || is_float($raw)) {
            throw new FileManagerException(sprintf('Parameter "%s" must be an integer.', $key), 'errors.invalid_json');
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '') {
                return null;
            }
            if (preg_match('/^-?\d+$/D', $trimmed) !== 1) {
                throw new FileManagerException(sprintf('Parameter "%s" must be an integer.', $key), 'errors.invalid_json');
            }
        }

        return $this->parseBoundedIntQuery($raw, $min, $max);
    }

    private function readBoundedRequestBody(Request $request, int $maxBytes): ?string
    {
        $declaredLength = trim((string) ($request->headers->get('Content-Length') ?? ''));
        if ($declaredLength !== '' && ctype_digit($declaredLength)) {
            $lengthDigits = ltrim($declaredLength, '0');
            if ($lengthDigits !== '' && (strlen($lengthDigits) > 18 || (int) $lengthDigits > $maxBytes)) {
                return null;
            }
        }

        $stream = $request->getContent(true);
        try {
            $rawBody = stream_get_contents($stream, $maxBytes + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($rawBody === false || strlen($rawBody) > $maxBytes) {
            return null;
        }

        return $rawBody;
    }

    private function parseBoundedIntQuery(mixed $raw, int $min, int $max): ?int
    {
        if (is_int($raw)) {
            return max($min, min($max, $raw));
        }
        if (!is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/^-?\d+$/D', $trimmed) !== 1) {
            return null;
        }
        if ($trimmed[0] === '-') {
            $digits = ltrim(substr($trimmed, 1), '0');
            if ($digits === '') {
                return max($min, min($max, 0));
            }

            return strlen($digits) > 18 ? $min : max($min, min($max, -(int) $digits));
        }

        $digits = ltrim($trimmed, '0');
        if ($digits === '') {
            return max($min, min($max, 0));
        }

        return strlen($digits) > 18 ? $max : max($min, min($max, (int) $digits));
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeItem(
        FolderItem|FileItem $item,
        string $profileName,
        string $volumeName,
        ?string $downloadBase = null,
        ?string $thumbBase = null,
        bool $compact = false,
        ?string $downloadPrefix = null,
        ?string $thumbPrefix = null,
    ): array {
        if ($item instanceof FolderItem) {
            return $this->serializeFolderItem($item, $compact);
        }

        if ($compact && $downloadBase !== null) {
            return $this->serializeCompactFileItem($item, $thumbBase !== null);
        }

        return $this->serializeFullFileItem($item, $profileName, $volumeName, $downloadBase, $thumbBase, $downloadPrefix, $thumbPrefix);
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFolderItem(FolderItem $item, bool $compact): array
    {
        if (!$compact) {
            return [
                'kind' => 'folder',
                'name' => $item->name,
                'path' => $item->path,
                'color' => $item->metadata->color,
                'icon' => $item->metadata->icon,
                'pinned' => $item->metadata->pinned,
                'lastModified' => $item->lastModified,
                'itemCount' => $item->itemCount,
            ];
        }

        $data = [
            'kind' => 'folder',
            'name' => $item->name,
            'path' => $item->path,
            'lastModified' => $item->lastModified,
        ];
        if ($item->metadata->color !== null) {
            $data['color'] = $item->metadata->color;
        }
        if ($item->metadata->icon !== null) {
            $data['icon'] = $item->metadata->icon;
        }
        if ($item->metadata->pinned) {
            $data['pinned'] = true;
        }
        if ($item->itemCount !== null) {
            $data['itemCount'] = $item->itemCount;
        }

        return $data;
    }

    /**
     * Omits derivable downloadUrl / thumbUrl / sizeFormatted and null defaults for ~60% smaller JSON wire payloads.
     *
     * @return array<string, mixed>
     */
    private function serializeCompactFileItem(FileItem $item, bool $hasThumbBase): array
    {
        $data = [
            'kind' => 'file',
            'name' => $item->name,
            'path' => $item->path,
            'size' => $item->size,
            'extension' => $item->extension,
            'category' => $item->category,
            'lastModified' => $item->lastModified,
        ];
        if ($item->createdAt !== null && $item->createdAt !== $item->lastModified) {
            $data['createdAt'] = $item->createdAt;
        }
        if ($item->isImage()) {
            $data['isImage'] = true;
            if (!$hasThumbBase) {
                $data['thumbUrl'] = null;
            }
        }
        if ($item->publicUrl !== null) {
            $data['url'] = $item->publicUrl;
        }
        $meta = $item->metadata?->toFileMetaArray();
        if ($meta !== null) {
            $data['meta'] = $meta;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeFullFileItem(
        FileItem $item,
        string $profileName,
        string $volumeName,
        ?string $downloadBase,
        ?string $thumbBase,
        ?string $downloadPrefix = null,
        ?string $thumbPrefix = null,
    ): array {
        $resolvedDownloadPrefix = $downloadPrefix ?? ($downloadBase !== null
            ? $downloadBase . '?profile=' . rawurlencode($profileName) . '&volume=' . rawurlencode($volumeName) . '&path='
            : null);
        $resolvedThumbPrefix = $thumbPrefix ?? ($thumbBase !== null
            ? $thumbBase . '?profile=' . rawurlencode($profileName) . '&volume=' . rawurlencode($volumeName) . '&path='
            : null);
        $encodedPath = ($resolvedDownloadPrefix !== null || ($item->isImage() && $resolvedThumbPrefix !== null))
            ? rawurlencode($item->path)
            : '';

        $inlineUrl = $item->publicUrl ?? ($resolvedDownloadPrefix !== null
            ? $resolvedDownloadPrefix . $encodedPath . '&inline=1'
            : $this->getUrlGenerator()->generate('liveux_file_manager_download', [
                'profile' => $profileName,
                'volume' => $volumeName,
                'path' => $item->path,
                'inline' => 1,
            ]));

        $downloadUrl = $resolvedDownloadPrefix !== null
            ? $resolvedDownloadPrefix . $encodedPath
            : $this->getUrlGenerator()->generate('liveux_file_manager_download', [
                'profile' => $profileName,
                'volume' => $volumeName,
                'path' => $item->path,
            ]);

        $thumbUrl = null;
        if ($item->isImage()) {
            $thumbUrl = $resolvedThumbPrefix !== null
                ? $resolvedThumbPrefix . $encodedPath . '&v=' . $item->lastModified
                : $this->getUrlGenerator()->generate('liveux_file_manager_thumb', [
                    'profile' => $profileName,
                    'volume' => $volumeName,
                    'path' => $item->path,
                    'v' => $item->lastModified,
                ]);
        }

        return [
            'kind' => 'file',
            'name' => $item->name,
            'path' => $item->path,
            'size' => $item->size,
            'sizeFormatted' => $item->formatSize(),
            'extension' => $item->extension,
            'category' => $item->category,
            'lastModified' => $item->lastModified,
            'createdAt' => $item->createdAt,
            'isImage' => $item->isImage(),
            'url' => $inlineUrl,
            'downloadUrl' => $downloadUrl,
            'thumbUrl' => $thumbUrl,
            'meta' => $item->metadata?->toFileMetaArray(),
        ];
    }

    /**
     * @return list<array{label: string, path: string}>
     */
    private function buildBreadcrumbs(string $cleanPath): array
    {
        if ($cleanPath === '') {
            return [];
        }

        $crumbs = [];
        $acc = '';
        foreach (explode('/', $cleanPath) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $crumbs[] = ['label' => $seg, 'path' => $acc];
        }

        return $crumbs;
    }

    private function isGranted(ProfileConfig $profile, string $attribute, string $path, ?string $volume): bool
    {
        return $this->authorizer->isPathAndAncestorsGranted($profile, $attribute, $path, $volume);
    }

    private function assertGranted(ProfileConfig $profile, string $attribute, string $path, ?string $volume): void
    {
        $this->authorizer->assertPathAndAncestorsGranted($profile, $attribute, $path, $volume);
    }

    private function plainTextErrorResponse(string $message, int $statusCode): Response
    {
        $response = new Response($message, $statusCode);
        $response->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'");
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * Reads up to `MAX_TEXT_PREVIEW_BYTES + 4` bytes alongside total byte size using:
     * 1) verified local `file_get_contents()` fast-path (`realpath` + `!is_link()`),
     * 2) single S3 Byte-Range `GetObject` (`bytes=0-65539`, 1 round-trip instead of 3), or
     * 3) Flysystem stream fallback.
     *
     * @return array{0: int, 1: string} [totalSize, boundedRawBytes]
     */
    private function readPreviewTextWithFastPath(
        ProfileConfig $profile,
        VolumeConfig $vol,
        string $cleanPath,
        ?DateTimeImmutable $requestDate = null,
    ): array {
        $limit = self::MAX_TEXT_PREVIEW_BYTES + 4;
        if ($this->volumeRegistry->isManagedLocalVolume($vol)) {
            $directLocal = $this->volumeRegistry->resolveManagedLocalFileDirect($vol, $cleanPath);
            if ($directLocal === null) {
                throw new FileManagerException('File not found.', 'errors.file_not_found');
            }
            $localSize = @filesize($directLocal);
            $localRaw = @file_get_contents($directLocal, false, null, 0, $limit);
            if (is_int($localSize) && is_string($localRaw)) {
                return [$localSize, $localRaw];
            }

            throw new FileManagerException('File not found.', 'errors.file_not_found');
        }

        $filesystem = $requestDate !== null
            ? $this->volumeRegistry->getFilesystemWithContext($profile, $vol->name, $requestDate)
            : $this->volumeRegistry->getFilesystem($profile, $vol->name);
        $targetReal = $this->volumeRegistry->resolveManagedLocalFile($vol, $filesystem, $cleanPath);
        if ($targetReal !== null) {
            $localSize = @filesize($targetReal);
            $localRaw = @file_get_contents($targetReal, false, null, 0, $limit);
            if (is_int($localSize) && is_string($localRaw)) {
                return [$localSize, $localRaw];
            }
        }

        $s3Range = $this->getStorageFactory()?->readS3ObjectRange($vol, $cleanPath, $limit, $filesystem);
        if ($s3Range !== null) {
            if (!$s3Range['exists']) {
                throw new FileManagerException('File not found.', 'errors.file_not_found');
            }

            return [$s3Range['size'], $s3Range['content']];
        }

        if (!$filesystem->fileExists($cleanPath)) {
            throw new FileManagerException('File not found.', 'errors.file_not_found');
        }

        return [$filesystem->fileSize($cleanPath), $this->readBoundedText($filesystem, $cleanPath)];
    }

    private function readBoundedText(FilesystemOperator $filesystem, string $cleanPath): string
    {
        $stream = $filesystem->readStream($cleanPath);
        if (!is_resource($stream)) {
            return '';
        }

        try {
            $limit = self::MAX_TEXT_PREVIEW_BYTES + 4;
            $buffer = '';
            while (!feof($stream) && strlen($buffer) < $limit) {
                $remaining = $limit - strlen($buffer);
                $chunk = fread($stream, $remaining);
                if ($chunk === false) {
                    throw new FileManagerException('Unable to read text preview stream.', 'errors.action_failed');
                }
                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read from text preview stream.', 'errors.action_failed');
                }
                $buffer .= $chunk;
            }

            return $buffer;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function filesystemErrorJsonResponse(
        Throwable $exception,
        int $statusCode,
        Request $request,
        ?ProfileConfig $profile = null,
        array $payload = [],
    ): JsonResponse {
        $locale = $this->messageTranslator->resolveLocale($request, $profile, $payload);
        $qVol = $request->query->all()['volume'] ?? null;
        $volumeName = is_string($payload['volume'] ?? null)
            ? $payload['volume']
            : (is_string($qVol) ? $qVol : null);
        $classified = $this->getCloudErrorClassifier()->classifyAndLog($exception, 'api', $volumeName);

        $body = [
            'ok' => false,
            'error' => $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']),
            'code' => $classified['translationKey'],
        ];
        if ($classified['debugHint'] !== null) {
            $body['debug'] = $classified['debugHint'];
        }

        return $this->privateJsonResponse($body, $classified['httpStatus'] !== 502 ? $classified['httpStatus'] : $statusCode);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function errorJsonResponse(
        FileManagerException $exception,
        int $statusCode,
        Request $request,
        ?ProfileConfig $profile = null,
        array $payload = [],
    ): JsonResponse {
        $locale = $this->messageTranslator->resolveLocale($request, $profile, $payload);

        return $this->privateJsonResponse([
            'ok' => false,
            'error' => $this->messageTranslator->translateException($exception, $locale),
            'code' => $exception->getTranslationKey(),
        ], $statusCode);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateConditionalJsonResponse(Request $request, array $data): JsonResponse
    {
        $hasFromCache = array_key_exists('fromCache', $data);
        $hasDurationMs = array_key_exists('durationMs', $data);
        $hasVolatileMeta = $hasFromCache || $hasDurationMs;
        $baseJson = '';

        $encodeFlags = JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_INVALID_UTF8_SUBSTITUTE;
        if (!$hasVolatileMeta) {
            $encoded = json_encode($data, $encodeFlags);
            $json = is_string($encoded) ? $encoded : '{}';
            $etag = sha1($json);
            $response = new JsonResponse($json, Response::HTTP_OK, [], true);
        } else {
            $etagData = $data;
            unset($etagData['durationMs'], $etagData['fromCache']);
            $encodedBase = json_encode($etagData, $encodeFlags);
            $baseJson = is_string($encodedBase) ? $encodedBase : '{}';
            $etag = sha1($baseJson);
            $response = new JsonResponse(null, Response::HTTP_OK);
        }

        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-cache, must-revalidate');
        $response->headers->set('Vary', 'Cookie, Authorization');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->setEtag($etag, true);
        if ($response->isNotModified($request)) {
            return $response;
        }

        if ($hasVolatileMeta) {
            $response->setJson($this->spliceVolatileJsonFields($baseJson, $data, $hasFromCache, $hasDurationMs));
        }

        return $response;
    }

    /**
     * Appends small volatile metadata scalars (`fromCache`, `durationMs`) onto the already-encoded JSON object
     * so 200 OK responses avoid serializing large directory/tree payloads a second time.
     *
     * @param array<string, mixed> $data
     */
    private function spliceVolatileJsonFields(string $baseJson, array $data, bool $hasFromCache, bool $hasDurationMs): string
    {
        $encodeFlags = JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_INVALID_UTF8_SUBSTITUTE;
        $extras = [];
        if ($hasFromCache) {
            $extras[] = '"fromCache":' . json_encode($data['fromCache'], $encodeFlags);
        }
        if ($hasDurationMs) {
            $extras[] = '"durationMs":' . json_encode($data['durationMs'], $encodeFlags);
        }

        if ($extras === [] || !str_starts_with($baseJson, '{') || !str_ends_with($baseJson, '}')) {
            $fallback = json_encode($data, $encodeFlags);

            return is_string($fallback) ? $fallback : '{}';
        }

        $extraCsv = implode(',', $extras);
        if ($baseJson === '{}') {
            return '{' . $extraCsv . '}';
        }

        return substr($baseJson, 0, -1) . ',' . $extraCsv . '}';
    }

    /**
     * @param array<string, mixed> $data
     */
    private function privateJsonResponse(array $data, int $statusCode = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $statusCode);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function sanitizeDynamicIconSet(mixed $rawIconSet): ?string
    {
        if (!is_string($rawIconSet) || trim($rawIconSet) === '') {
            return null;
        }

        $trimmed = trim($rawIconSet);
        $iconSetRegistry = $this->getIconSetRegistry();
        if ($iconSetRegistry !== null) {
            return $iconSetRegistry->isBuiltinSet($trimmed) ? $trimmed : null;
        }

        return preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $trimmed) === 1 ? $trimmed : null;
    }
}
