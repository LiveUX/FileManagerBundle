<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use RuntimeException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Persists images edited in the inline Canvas Image Editor (crop / rotate / flip)
 * either as an overwrite of an existing raster image or as a new "-edited" copy.
 */
final readonly class ImageEditorController
{
    private const array ALLOWED_IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    private const array ALLOWED_IMAGETYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
    private const int MAX_DIMENSION = 8192;
    private const int MAX_PIXELS = 40_000_000;

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private ThumbnailManager $thumbnailManager,
        private CsrfRequestValidator $csrfValidator,
        private EventDispatcherInterface $eventDispatcher,
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private ?StorageQuotaChecker $quotaChecker = null,
        private ?AssetUsageGuardService $usageGuard = null,
        private ImageOptimizer $imageOptimizer = new ImageOptimizer(),
        private FilenameNormalizer $filenameNormalizer = new FilenameNormalizer(),
        private ?DuplicateDetector $duplicateDetector = null,
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?FlysystemStorageFactory $storageFactory = null,
        private ?TokenStorageInterface $tokenStorage = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function __invoke(Request $request): JsonResponse
    {
        $post = $request->request->all();
        $files = $request->files->all();
        $file = $files['file'] ?? null;
        $profile = null;
        $volume = null;
        $volumeNameLog = is_string($post['volume'] ?? null) && $post['volume'] !== '' ? $post['volume'] : null;
        $volumeDriverLog = null;

        // Detect PHP post_max_size overflow BEFORE profile/CSRF checks because PHP empties $_POST & $_FILES on overflow.
        if (!$file instanceof UploadedFile && $this->isPostMaxSizeExceeded($request)) {
            $postMax = (string) ini_get('post_max_size');

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans(
                    'errors.php_post_max_size',
                    ['%limit%' => $postMax !== '' ? $postMax : 'post_max_size'],
                    $this->messageTranslator->resolveLocale($request),
                    'Upload request exceeds PHP post_max_size (%limit%).',
                ),
                'code' => 'errors.php_post_max_size',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        try {
            if (
                is_array($post['profile'] ?? null)
                || is_array($post['volume'] ?? null)
                || is_array($post['path'] ?? null)
                || is_array($post['saveMode'] ?? null)
            ) {
                return $this->privateJsonResponse([
                    'ok' => false,
                    'error' => $this->messageTranslator->trans('errors.invalid_json', [], $this->messageTranslator->resolveLocale($request), 'Invalid request parameter.'),
                    'code' => 'errors.invalid_json',
                ], Response::HTTP_BAD_REQUEST);
            }
            $profileName = is_string($post['profile'] ?? null) && $post['profile'] !== '' ? $post['profile'] : 'default';
            $volumeName = $post['volume'] ?? null;
            $sourcePath = is_string($post['path'] ?? null) ? $post['path'] : '';
            $saveMode = is_string($post['saveMode'] ?? null) ? $post['saveMode'] : 'copy';

            try {
                $profile = $this->configProvider->getProfile($profileName);
            } catch (FileManagerException $e) {
                $this->csrfValidator->assertValid($request, null);

                throw $e;
            }
            $locale = $this->messageTranslator->resolveLocale($request, $profile);
            $this->csrfValidator->assertValid($request, $profile);
            SessionLockReleaser::release($request, $this->tokenStorage);

            if (!$file instanceof UploadedFile) {
                return $this->privateJsonResponse([
                    'ok' => false,
                    'error' => $this->messageTranslator->trans('errors.no_edited_image', [], $locale, 'No edited image uploaded.'),
                    'code' => 'errors.no_edited_image',
                ], Response::HTTP_BAD_REQUEST);
            }

            if (!$file->isValid()) {
                return $this->buildPhpUploadErrorResponse($file, $locale);
            }

            if (!in_array($saveMode, ['copy', 'overwrite'], true)) {
                throw new FileManagerException('Invalid image save mode.', 'errors.action_failed');
            }

            $volStr = is_string($volumeName) && $volumeName !== '' ? $volumeName : null;
            $cleanPath = $this->pathNormalizer->normalize($sourcePath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            if ($cleanPath === '') {
                throw new FileManagerException('Original image does not exist.', 'errors.overwrite_missing');
            }
            $sourceExt = PathNormalizer::extensionUtf8($cleanPath);
            if (!in_array($sourceExt, FileSecurityGuard::SAFE_RASTER_EXTENSIONS, true)) {
                throw new FileManagerException('Image editor only supports raster image files.', 'errors.overwrite_raster_only');
            }
            $requestDate = new DateTimeImmutable();
            $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volStr, $requestDate);
            $volumeNameLog = $volume->name;
            $volumeDriverLog = $volume->driver;
            $this->assertAuthorized($profile, $cleanPath, $volume->name, $saveMode);

            $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);
            $s3Head = $this->storageFactory?->headS3Object($volume, $cleanPath, $filesystem);
            $sourceExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($cleanPath);
            if (!$sourceExists) {
                throw new FileManagerException('Original image does not exist.', 'errors.overwrite_missing');
            }

            $effectiveMaxLabel = ($volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '')
                ? trim($volume->uploadMaxSize)
                : $profile->uploadMaxSize;
            $mime = $this->assertValidUpload($file, $profile, $effectiveMaxLabel);
            if ($saveMode === 'overwrite') {
                $this->assertOverwriteAllowedBeforeDecode($profile, $volume, $cleanPath, $mime);
            }
            [$workPath, $mime, $binarySize] = $this->prepareSanitizedRasterTempFile($file, $profile, $cleanPath, $mime, $saveMode, $effectiveMaxLabel);

            try {
                $strictDuplicateReject = $saveMode !== 'overwrite'
                    && $this->duplicateDetector !== null
                    && $this->duplicateDetector->isEnabled($profile)
                    && $this->duplicateDetector->getPolicy($profile) === 'reject';

                $cleanDir = PathNormalizer::dirnameUtf8($cleanPath);

                $targetPath = '';
                $canonical = '';
                $duplicateRecorded = false;
                $commitWrite = function () use (
                    $filesystem,
                    $cleanPath,
                    $cleanDir,
                    $saveMode,
                    $mime,
                    $workPath,
                    $binarySize,
                    $profile,
                    $volume,
                    $requestDate,
                    $strictDuplicateReject,
                    &$targetPath,
                    &$canonical,
                    &$duplicateRecorded,
                ): void {
                    if ($strictDuplicateReject) {
                        $this->assertNotDuplicateFile($profile, $volume->name, $workPath);
                    }

                    $canonicalDirKey = null;
                    $reservedTargetPath = null;
                    $overwriteS3Head = null;
                    try {
                        if (!$volume->isLocalFilesystem() && $saveMode === 'copy') {
                            $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);
                            $targetPath = CloudPathReservationStore::withLockedReservations(
                                $canonicalDirKey,
                                function (array &$reserved, int $now) use ($filesystem, $volume, $cleanPath, $saveMode, $mime, $profile, $requestDate, &$reservedTargetPath): string {
                                    $candidate = $this->resolveTargetPath($filesystem, $volume, $cleanPath, $saveMode, $mime, $profile, true, $reserved, $requestDate);
                                    $reservedTargetPath = $candidate;
                                    $reserved[CloudPathReservationStore::normalizeEntryKey($candidate)] = $now + 120;

                                    return $candidate;
                                },
                            );
                        } elseif ($saveMode === 'overwrite') {
                            if (!$volume->isLocalFilesystem()) {
                                $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);
                                $normKey = CloudPathReservationStore::normalizeEntryKey($cleanPath);
                                $overwriteStatus = CloudPathReservationStore::withLockedReservations(
                                    $canonicalDirKey,
                                    static function (array &$reserved, int $now, array $dirLeases = []) use ($filesystem, $cleanPath, $normKey): string {
                                        if (isset($dirLeases[$normKey]) || $filesystem->directoryExists($cleanPath)) {
                                            return 'dir_exists';
                                        }
                                        if (!isset($reserved[$normKey])) {
                                            $reserved[$normKey] = $now + 120;

                                            return 'reserved';
                                        }

                                        return 'busy';
                                    },
                                );
                                if ($overwriteStatus === 'dir_exists') {
                                    throw new FileManagerException('Cannot overwrite an existing folder.', 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($cleanPath)]);
                                }
                                if ($overwriteStatus === 'busy') {
                                    throw new FileManagerException('Target file is currently locked by another operation. Please retry.', 'errors.destination_exists', ['%name%' => PathNormalizer::basenameUtf8($cleanPath)]);
                                }
                                if ($overwriteStatus === 'reserved') {
                                    $reservedTargetPath = $cleanPath;
                                }
                            }
                            $overwriteS3Head = $this->storageFactory?->headS3Object($volume, $cleanPath, $filesystem);
                            if ($overwriteS3Head !== null && !$overwriteS3Head['exists']) {
                                throw new FileManagerException('Original image does not exist to overwrite.', 'errors.overwrite_missing');
                            }
                            $targetPath = $this->resolveTargetPath($filesystem, $volume, $cleanPath, $saveMode, $mime, $profile, $overwriteS3Head !== null, [], $requestDate);
                        } else {
                            $targetPath = $this->resolveTargetPath($filesystem, $volume, $cleanPath, $saveMode, $mime, $profile, true, [], $requestDate);
                        }

                        $this->fileSecurityGuard->assertAccessiblePath($targetPath, $profile);
                        if ($saveMode === 'copy') {
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $targetPath, $volume->name);
                            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $targetPath, $volume->name);
                        }
                        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $targetPath, $profile->basePath);

                        // Re-read the existing size under the quota lock only when quota accounting is active (avoids a redundant S3 HeadObject RTT).
                        $hasQuota = $this->quotaChecker !== null && ByteSizeParser::parse($profile->storageQuota) > 0;
                        $existingSize = ($saveMode === 'overwrite' && $hasQuota)
                            ? ($overwriteS3Head !== null ? $overwriteS3Head['size'] : $this->readExistingObjectSize($filesystem, $volume, $targetPath))
                            : 0;
                        $netDelta = $binarySize - $existingSize;
                        if ($hasQuota && $netDelta > 0) {
                            $this->quotaChecker->assertHasQuota($profile, $volume->name, $netDelta, $volume);
                        }

                        $stream = @fopen($workPath, 'rb');
                        if (!is_resource($stream)) {
                            throw new FileManagerException('Unable to read edited image.', 'errors.edited_image_unreadable');
                        }
                        try {
                            $filesystem->writeStream($targetPath, $stream);
                        } finally {
                            fclose($stream);
                        }
                        $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, $netDelta, $canonical, $volume);
                        if ($strictDuplicateReject && $this->duplicateDetector !== null && $this->duplicateDetector->isEnabled($profile)) {
                            $this->duplicateDetector->recordUploadedFile($profile, $volume->name, $targetPath, $binarySize, $canonical);
                            $duplicateRecorded = true;
                        }
                    } finally {
                        if ($canonicalDirKey !== null && $reservedTargetPath !== null) {
                            CloudPathReservationStore::release($canonicalDirKey, $reservedTargetPath);
                        }
                    }
                };

                if ($this->quotaChecker !== null) {
                    $lockScope = $strictDuplicateReject ? null : $cleanDir;
                    $this->quotaChecker->withQuotaLock($profile, $volume->name, $commitWrite, true, $lockScope, $volume);
                } else {
                    $commitWrite();
                }
                if (!$duplicateRecorded && $this->duplicateDetector !== null && $this->duplicateDetector->isEnabled($profile)) {
                    $this->duplicateDetector->recordUploadedFile($profile, $volume->name, $targetPath, $binarySize, $canonical);
                }
                $this->eventDispatcher->dispatch(new FileUploadedEvent($profile, $volume, $targetPath, $canonical, $binarySize, $mime));
                // Pre-warm the updated thumbnail directly from the single local temp file (0 cloud downloads on grid refresh).
                try {
                    if ($profile->isThumbnailEnabled()) {
                        $this->thumbnailManager->regenerateFromFile($profile, $canonical, $workPath);
                    }
                } catch (Throwable) {
                    // Best-effort thumbnail pre-warm; grid falls back to on-demand thumbnail generation.
                }

                return $this->privateJsonResponse([
                    'ok' => true,
                    'path' => $targetPath,
                    'message' => $this->messageTranslator->trans('messages.image_saved', ['%name%' => PathNormalizer::basenameUtf8($targetPath)], $locale, 'Image saved: %name%'),
                ]);
            } finally {
                @unlink($workPath);
            }
        } catch (AccessDeniedException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->translateException($e, $locale),
                'code' => $e->getTranslationKey(),
            ], Response::HTTP_FORBIDDEN);
        } catch (FileManagerException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->translateException($e, $locale),
                'code' => $e->getTranslationKey(),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (FilesystemException|RuntimeException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);
            $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'image_edit', $volumeNameLog, $volumeDriverLog);
            $body = [
                'ok' => false,
                'error' => $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']),
                'code' => $classified['translationKey'],
            ];
            if ($classified['debugHint'] !== null) {
                $body['debug'] = $classified['debugHint'];
            }
            $status = $classified['translationKey'] === 'errors.cloud_storage_error'
                ? Response::HTTP_UNPROCESSABLE_ENTITY
                : $classified['httpStatus'];

            return $this->privateJsonResponse($body, $status);
        }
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

    private function assertValidUpload(UploadedFile $file, ProfileConfig $profile, string $maxSizeLabel): string
    {
        $maxBytes = ByteSizeParser::parse($maxSizeLabel);
        $size = $file->getSize();
        if ($maxBytes > 0 && is_int($size) && $size > $maxBytes) {
            throw new FileManagerException(sprintf('Edited image exceeds maximum allowed size (%s).', $maxSizeLabel), 'errors.edited_image_too_large', ['%max%' => $maxSizeLabel]);
        }

        $mime = (string) $file->getMimeType();
        if (!in_array($mime, self::ALLOWED_IMAGE_MIMES, true)) {
            throw new FileManagerException('Only JPEG, PNG, and WebP edited outputs are allowed.', 'errors.edited_image_mime');
        }

        $this->assertProfileAllowsMime($profile, $mime);

        return $mime;
    }

    private function assertProfileAllowsMime(ProfileConfig $profile, string $mime): void
    {
        if ($this->fileSecurityGuard->matchesMimeList($mime, $profile->uploadDeny)) {
            throw new FileManagerException(sprintf('MIME type "%s" is denied by upload_deny policy.', $mime), 'errors.upload_mime_denied', ['%mime%' => $mime]);
        }

        if ($profile->uploadAllow !== [] && !$this->fileSecurityGuard->matchesMimeList($mime, $profile->uploadAllow)) {
            throw new FileManagerException(sprintf('MIME type "%s" is not in upload_allow list.', $mime), 'errors.upload_mime_not_allowed', ['%mime%' => $mime]);
        }
    }

    /**
     * Validates, re-encodes, and optimizes the uploaded edited image inside a single working temp file
     * (avoiding 3–4× full-image PHP string allocations and redundant temp-file round-trips).
     * Caller owns unlinking the returned `$workPath`.
     *
     * @return array{0: string, 1: string, 2: int} [workPath, finalMime, finalBytes]
     */
    private function prepareSanitizedRasterTempFile(
        UploadedFile $file,
        ProfileConfig $profile,
        string $cleanPath,
        string $expectedMime,
        string $saveMode,
        string $maxSizeLabel,
    ): array {
        $srcPath = $file->getPathname();
        if (!is_file($srcPath) || !is_readable($srcPath)) {
            throw new FileManagerException('Unable to read edited image.', 'errors.edited_image_unreadable');
        }

        $info = @getimagesize($srcPath);
        if (!is_array($info)) {
            throw new FileManagerException('Uploaded payload is not a valid raster image.', 'errors.edited_image_invalid');
        }

        $w = (int) $info[0];
        $h = (int) $info[1];
        $type = (int) $info[2];

        if (!in_array($type, self::ALLOWED_IMAGETYPES, true)) {
            throw new FileManagerException('Unsupported raster image format.', 'errors.edited_image_unsupported');
        }

        $detectedMime = image_type_to_mime_type($type);
        if ($detectedMime !== $expectedMime) {
            throw new FileManagerException('Uploaded image format does not match detected binary content.', 'errors.edited_image_mime');
        }
        $this->assertProfileAllowsMime($profile, $detectedMime);

        if ($w <= 0 || $h <= 0 || $w > self::MAX_DIMENSION || $h > self::MAX_DIMENSION || ($w * $h) > self::MAX_PIXELS) {
            throw new FileManagerException('Image dimensions exceed safe processing limits.', 'errors.edited_image_dimensions');
        }

        $workPath = \LiveUX\FileManagerBundle\Util\PrivateTempDirectory::createTempFile('liveux_edit_');
        if ($workPath === false) {
            throw new FileManagerException('Unable to allocate temporary image buffer.', 'errors.action_failed');
        }
        if (!@copy($srcPath, $workPath)) {
            @unlink($workPath);
            throw new FileManagerException('Unable to write temporary image buffer.', 'errors.action_failed');
        }

        try {
            [$finalPath, $finalMime, $finalBytes, $finalW, $finalH] = $this->reencodeAndOptimizeTempFile(
                $workPath,
                $detectedMime,
                $profile,
                $cleanPath,
                $saveMode,
                $w,
                $h,
                $info,
            );
            $maxBytes = ByteSizeParser::parse($maxSizeLabel);
            if ($maxBytes > 0 && $finalBytes > $maxBytes) {
                throw new FileManagerException(sprintf('Edited image exceeds maximum allowed size (%s).', $maxSizeLabel), 'errors.edited_image_too_large', ['%max%' => $maxSizeLabel]);
            }
            $this->assertProfileAllowsMime($profile, $finalMime);
            $this->assertProfileImageConstraints($profile, PathNormalizer::basenameUtf8($cleanPath) ?: 'image', $finalW, $finalH);

            return [$finalPath, $finalMime, $finalBytes];
        } catch (Throwable $e) {
            @unlink($workPath);

            throw $e;
        }
    }

    /**
     * Re-encodes edited image payloads in-place to strip EXIF/polyglot trailing bytes and honor profile `image_optimization`.
     *
     * @param array<int|string, mixed>|null $precomputedInfo
     *
     * @return array{0: string, 1: string, 2: int, 3: int, 4: int} [path, mime, sizeBytes, width, height]
     */
    private function reencodeAndOptimizeTempFile(
        string $workPath,
        string $mime,
        ProfileConfig $profile,
        string $cleanPath,
        string $saveMode,
        int $origW,
        int $origH,
        ?array $precomputedInfo = null,
    ): array {
        $optCfg = $profile->imageOptimization;
        if (($optCfg['enabled'] ?? false) !== true) {
            $optCfg = [
                'enabled' => true,
                'auto_orient' => false,
                'strip_exif' => true,
                'max_width' => self::MAX_DIMENSION,
                'max_height' => self::MAX_DIMENSION,
                'convert_to_webp' => false,
                'quality' => 92,
            ];
        } elseif ($saveMode === 'overwrite') {
            // Overwriting must preserve the original file format.
            $optCfg['convert_to_webp'] = false;
        }
        // Always strip EXIF/XMP/trailing polyglot metadata from edited uploads regardless of profile default.
        $optCfg['strip_exif'] = true;

        $opt = $this->imageOptimizer->optimizeIfEnabled(
            $workPath,
            PathNormalizer::basenameUtf8($cleanPath) ?: 'image.jpg',
            $mime,
            $profile->withImageOptimization($optCfg),
            $precomputedInfo,
        );
        if ($opt['optimized'] !== true) {
            throw new FileManagerException('Image processing backend (GD or Imagick) failed to decode and sanitize the edited image.', 'errors.edited_image_invalid');
        }

        clearstatcache(true, $workPath);
        $finalBytes = is_file($workPath) ? (int) @filesize($workPath) : 0;
        if ($finalBytes <= 0) {
            throw new FileManagerException('Image processing backend returned an empty image payload.', 'errors.edited_image_invalid');
        }

        if (isset($opt['width'], $opt['height']) && $opt['width'] > 0 && $opt['height'] > 0) {
            $nw = $opt['width'];
            $nh = $opt['height'];
        } else {
            $newInfo = @getimagesize($workPath);
            $nw = is_array($newInfo) ? (int) $newInfo[0] : $origW;
            $nh = is_array($newInfo) ? (int) $newInfo[1] : $origH;
        }

        return [$workPath, $opt['mime'], $finalBytes, $nw, $nh];
    }

    private function assertNotDuplicateFile(ProfileConfig $profile, string $volumeName, string $localFilePath): void
    {
        if ($this->duplicateDetector === null) {
            return;
        }

        $dup = $this->duplicateDetector->findDuplicate(
            $profile,
            $volumeName,
            $localFilePath,
            fn (string $cand): bool => $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cand, $volumeName),
        );
        if ($dup !== null) {
            throw new FileManagerException(sprintf('Identical file already exists at "/%s".', $dup), 'errors.duplicate_file_detected', ['%existing%' => '/' . $dup]);
        }
    }

    private function assertProfileImageConstraints(ProfileConfig $profile, string $name, int $width, int $height): void
    {
        $constraints = $profile->imageConstraints;
        if ($constraints === []) {
            return;
        }

        $minW = is_int($constraints['min_width'] ?? null) && $constraints['min_width'] > 0 ? $constraints['min_width'] : null;
        $minH = is_int($constraints['min_height'] ?? null) && $constraints['min_height'] > 0 ? $constraints['min_height'] : null;
        $maxW = is_int($constraints['max_width'] ?? null) && $constraints['max_width'] > 0 ? $constraints['max_width'] : null;
        $maxH = is_int($constraints['max_height'] ?? null) && $constraints['max_height'] > 0 ? $constraints['max_height'] : null;

        if (($minW !== null && $width < $minW) || ($minH !== null && $height < $minH)) {
            throw new FileManagerException(sprintf('Image "%s" (%dx%dpx) is smaller than the minimum required.', $name, $width, $height), 'errors.image_too_small', ['%name%' => $name, '%width%' => $width, '%height%' => $height, '%minWidth%' => $minW ?? 0, '%minHeight%' => $minH ?? 0]);
        }

        if (($maxW !== null && $width > $maxW) || ($maxH !== null && $height > $maxH)) {
            throw new FileManagerException(sprintf('Image "%s" (%dx%dpx) exceeds maximum allowed dimensions.', $name, $width, $height), 'errors.image_too_large_dim', ['%name%' => $name, '%width%' => $width, '%height%' => $height, '%maxWidth%' => $maxW ?? '∞', '%maxHeight%' => $maxH ?? '∞']);
        }

        $ratioLabel = is_string($constraints['aspect_ratio'] ?? null) ? trim($constraints['aspect_ratio']) : '';
        if ($ratioLabel !== '' && preg_match('/^(\d+(?:\.\d+)?)\s*[:\/]\s*(\d+(?:\.\d+)?)$/', $ratioLabel, $m) === 1) {
            $rw = (float) $m[1];
            $rh = (float) $m[2];
            if ($rw > 0.0 && $rh > 0.0) {
                $expected = $rw / $rh;
                $tolerance = is_numeric($constraints['aspect_ratio_tolerance'] ?? null)
                    ? max(0.0, min(0.5, (float) $constraints['aspect_ratio_tolerance']))
                    : 0.05;
                if ((abs(($width / $height) - $expected) / $expected) > $tolerance) {
                    throw new FileManagerException(sprintf('Image "%s" (%dx%dpx) does not match required aspect ratio (%s).', $name, $width, $height, $ratioLabel), 'errors.image_aspect_ratio', ['%name%' => $name, '%width%' => $width, '%height%' => $height, '%expected%' => $ratioLabel]);
                }
            }
        }
    }

    private function assertAuthorized(ProfileConfig $profile, string $cleanPath, ?string $vol, string $saveMode = 'copy'): void
    {
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $vol);
        $targetDir = PathNormalizer::dirnameUtf8($cleanPath);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $saveMode === 'copy' ? $targetDir : $cleanPath, $vol);

        // Overwriting destroys the original (no trash / versioning): it additionally requires the DELETE permission.
        if ($saveMode === 'overwrite') {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $cleanPath, $vol);
        }
    }

    /**
     * Reads the current size of an object about to be overwritten with a single HEAD (S3) or a single
     * `fileSize()` metadata call (missing objects resolve to 0) instead of `fileExists()` + `fileSize()`.
     */
    private function readExistingObjectSize(FilesystemOperator $filesystem, VolumeConfig $volume, string $path): int
    {
        $head = $this->storageFactory?->headS3Object($volume, $path, $filesystem);
        if ($head !== null) {
            return $head['exists'] ? $head['size'] : 0;
        }

        try {
            return $filesystem->fileSize($path);
        } catch (Throwable) {
            return 0;
        }
    }

    private function assertOverwriteAllowedBeforeDecode(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $cleanPath,
        string $mime,
    ): void {
        if ($profile->overwritePolicy === 'reject') {
            throw new FileManagerException('Overwriting existing files is disabled for this profile.', 'errors.upload_file_exists', ['%name%' => PathNormalizer::basenameUtf8($cleanPath)]);
        }

        $this->assertOverwriteFormatMatches($cleanPath, $mime);

        $this->usageGuard?->assertAllowed($profile, $volume, $cleanPath, false, 'overwrite');
    }

    private function assertOverwriteFormatMatches(string $cleanPath, string $mime): void
    {
        $ext = PathNormalizer::extensionUtf8($cleanPath);
        $expectedMime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if ($expectedMime === null || $expectedMime !== $mime) {
            throw new FileManagerException('Overwrite is only allowed when the output format matches the original JPEG, PNG, or WebP file.', 'errors.overwrite_format_mismatch');
        }
    }

    /**
     * @param array<string, int> $reservedLowerPaths Lowercased in-flight reserved paths in the same directory
     */
    private function resolveTargetPath(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $cleanPath,
        string $saveMode,
        string $mime,
        ProfileConfig $profile,
        bool $sourceVerified = false,
        array $reservedLowerPaths = [],
        ?DateTimeImmutable $requestDate = null,
    ): string {
        $isLocalFilesystem = $volume->isLocalFilesystem();
        if ($saveMode === 'overwrite') {
            if ($cleanPath === '') {
                throw new FileManagerException('Original image does not exist to overwrite.', 'errors.overwrite_missing');
            }

            $ext = PathNormalizer::extensionUtf8($cleanPath);
            $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));
            if (!in_array($ext, FileSecurityGuard::SAFE_RASTER_EXTENSIONS, true)) {
                throw new FileManagerException('Overwrite is only allowed on existing raster image files.', 'errors.overwrite_raster_only');
            }
            $this->assertOverwriteFormatMatches($cleanPath, $mime);
            if (!$sourceVerified && !$filesystem->fileExists($cleanPath)) {
                throw new FileManagerException('Original image does not exist to overwrite.', 'errors.overwrite_missing');
            }

            return $cleanPath;
        }

        $ext = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'jpg',
        };

        $dir = PathNormalizer::dirnameUtf8($cleanPath);
        $stem = PathNormalizer::stemUtf8($cleanPath);
        $rawBase = UnicodeHelper::stripIgnorableFillers(UnicodeHelper::toNfc($stem !== '' ? $stem : 'image'));
        $sanitizedBase = trim(preg_replace('/[^\p{L}\p{M}\p{N}\x{200C}_-]+/u', '-', $rawBase) ?? '', '-');
        $sanitizedBase = preg_replace('/(?<=^|-)[\p{M}]+/u', '', $sanitizedBase) ?? $sanitizedBase;
        $sanitizedBase = UnicodeHelper::truncateStemBytes($sanitizedBase, 190);
        $base = $sanitizedBase !== '' ? $sanitizedBase : 'image';

        $normalizedSeed = $this->filenameNormalizer->normalizeForUpload($base . '.' . $ext, $profile, PathNormalizer::basenameUtf8($dir), $requestDate);
        $seedStem = UnicodeHelper::truncateStemBytes(PathNormalizer::stemUtf8($normalizedSeed), 185);
        if ($seedStem === '') {
            $seedStem = 'image';
        }

        // Fast-path the first `-edited.<ext>` candidate with a single HEAD/exists probe before listing large cloud directories.
        $firstFilename = $seedStem . '-edited.' . $ext;
        $this->fileSecurityGuard->assertSafeFilename($firstFilename);
        $firstCandidate = $this->pathNormalizer->join($dir, $firstFilename);
        $this->fileSecurityGuard->assertAccessiblePath($firstCandidate, $profile);
        $firstReserved = isset($reservedLowerPaths[CloudPathReservationStore::normalizeEntryKey($firstCandidate)]);
        if ($firstReserved) {
            $firstTaken = true;
        } else {
            $firstS3Head = !$isLocalFilesystem ? $this->storageFactory?->headS3Object($volume, $firstCandidate, $filesystem) : null;
            if ($firstS3Head !== null) {
                $firstTaken = $firstS3Head['exists'] || $filesystem->directoryExists($firstCandidate);
            } else {
                $firstTaken = $filesystem->fileExists($firstCandidate) || $filesystem->directoryExists($firstCandidate);
            }
        }
        if (!$firstTaken) {
            return $firstCandidate;
        }

        // On network/cloud volumes, snapshot up to 5,000 entries once instead of firing up to 200 sequential HEAD probes.
        $existingEntries = $isLocalFilesystem ? null : $this->snapshotExistingPaths($filesystem, $dir, 5000);
        $pathTaken = static function (string $candidate) use ($filesystem, $existingEntries, $reservedLowerPaths): bool {
            if (isset($reservedLowerPaths[CloudPathReservationStore::normalizeEntryKey($candidate)])) {
                return true;
            }
            $normalizedLower = PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($candidate));
            if ($existingEntries !== null) {
                return isset($existingEntries[$normalizedLower]);
            }

            return $filesystem->fileExists($candidate) || $filesystem->directoryExists($candidate);
        };

        $counter = 2;
        do {
            $filename = sprintf('%s-edited-%d.%s', $seedStem, $counter, $ext);
            $this->fileSecurityGuard->assertSafeFilename($filename);
            $candidate = $this->pathNormalizer->join($dir, $filename);
            $this->fileSecurityGuard->assertAccessiblePath($candidate, $profile);
            ++$counter;
        } while ($counter <= 100 && $pathTaken($candidate));

        if ($pathTaken($candidate)) {
            $filename = $seedStem . '-edited-' . bin2hex(random_bytes(4)) . '.' . $ext;
            $this->fileSecurityGuard->assertSafeFilename($filename);
            $candidate = $this->pathNormalizer->join($dir, $filename);
            $this->fileSecurityGuard->assertAccessiblePath($candidate, $profile);
            if ($pathTaken($candidate)) {
                throw new FileManagerException('Unable to resolve unique filename for edited image.', 'errors.upload_file_exists', ['%name%' => $filename]);
            }
        }

        return $candidate;
    }

    /**
     * @return array<string, true>|null
     */
    private function snapshotExistingPaths(FilesystemOperator $filesystem, string $dir, int $maxEntries = 5000): ?array
    {
        try {
            $existing = [];
            $count = 0;
            foreach ($filesystem->listContents($dir, false) as $item) {
                $existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc(ltrim($item->path(), '/')))] = true;
                if (++$count >= $maxEntries) {
                    return null;
                }
            }

            return $existing;
        } catch (Throwable) {
            return null;
        }
    }

    private function buildPhpUploadErrorResponse(UploadedFile $file, string $locale): JsonResponse
    {
        if ($file->getError() === UPLOAD_ERR_INI_SIZE || $file->getError() === UPLOAD_ERR_FORM_SIZE) {
            $iniMax = (string) ini_get('upload_max_filesize');

            return $this->privateJsonResponse([
                'ok' => false,
                'error' => $this->messageTranslator->trans(
                    'errors.php_upload_max_filesize',
                    ['%limit%' => $iniMax !== '' ? $iniMax : 'upload_max_filesize'],
                    $locale,
                    'Upload chunk exceeds PHP upload_max_filesize (%limit%).',
                ),
                'code' => 'errors.php_upload_max_filesize',
            ], Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        return $this->privateJsonResponse([
            'ok' => false,
            'error' => $this->messageTranslator->trans('errors.no_edited_image', [], $locale, 'No edited image uploaded.'),
            'code' => 'errors.no_edited_image',
        ], Response::HTTP_BAD_REQUEST);
    }

    private function isPostMaxSizeExceeded(Request $request): bool
    {
        $rawLength = trim((string) $request->headers->get('Content-Length', ''));
        if ($rawLength === '' || !ctype_digit($rawLength)) {
            return false;
        }
        $digits = ltrim($rawLength, '0');
        $contentLength = $digits === '' ? 0 : (strlen($digits) > 18 ? PHP_INT_MAX : (int) $digits);
        if ($contentLength <= 0 || $request->request->count() > 0 || $request->files->count() > 0) {
            return false;
        }

        $postMaxBytes = ByteSizeParser::parse((string) ini_get('post_max_size'));

        return $postMaxBytes > 0 && $contentLength > $postMaxBytes;
    }
}
