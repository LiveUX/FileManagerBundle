<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
use DateTimeZone;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\SymbolicLinkEncountered;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\HttpByteRangeParser;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Throwable;

final readonly class DownloadController
{
    private const array ACTIVE_MIME_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'text/javascript',
        'application/javascript',
        'application/x-javascript',
        'image/svg+xml',
        'text/xml',
        'application/xml',
    ];

    private const array INCONCLUSIVE_MIME_TYPES = [
        'application/x-empty',
        'text/plain',
        'text/x-asm',
        'application/octet-stream',
        'inode/x-empty',
    ];

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private ?Security $security = null,
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?FlysystemStorageFactory $storageFactory = null,
        private ?TokenStorageInterface $tokenStorage = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function __invoke(Request $request): Response
    {
        $q = $request->query->all();
        if (
            is_array($q['profile'] ?? null)
            || is_array($q['volume'] ?? null)
            || is_array($q['path'] ?? null)
            || is_array($q['inline'] ?? null)
            || is_array($q['proxy'] ?? null)
        ) {
            throw new BadRequestHttpException('Invalid query parameter.');
        }
        $profileName = is_string($q['profile'] ?? null) && $q['profile'] !== '' ? $q['profile'] : 'default';
        $volumeName = $q['volume'] ?? null;
        $rawPath = is_string($q['path'] ?? null) ? $q['path'] : '';
        $inline = filter_var($q['inline'] ?? false, FILTER_VALIDATE_BOOL);
        $forceProxy = filter_var($q['proxy'] ?? false, FILTER_VALIDATE_BOOL);
        $profile = null;

        try {
            $profile = $this->configProvider->getProfile($profileName);
            $cleanPath = $this->pathNormalizer->normalize($rawPath);
            $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
            if ($cleanPath !== '') {
                $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));
            }
        } catch (FileManagerException $e) {
            $locale = $this->messageTranslator->resolveLocale($request, $profile);

            throw new BadRequestHttpException($this->messageTranslator->translateException($e, $locale), $e);
        }

        $locale = $this->messageTranslator->resolveLocale($request, $profile);

        $requestDate = new DateTimeImmutable();
        try {
            $volStr = is_string($volumeName) && $volumeName !== '' ? $volumeName : null;
            $rawVolume = $this->volumeRegistry->getRawVolumeForProfile($profile, $volStr);
            $volume = $this->volumeRegistry->resolveRawVolume($rawVolume, $profile, $requestDate);
        } catch (AccessDeniedException $e) {
            throw new AccessDeniedHttpException($this->messageTranslator->translateException($e, $locale), $e);
        } catch (FileManagerException $e) {
            throw new BadRequestHttpException($this->messageTranslator->translateException($e, $locale), $e);
        }

        // Always require VIEW (including ancestors) first; attachment/non-previewable files will additionally require DOWNLOAD below.
        if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name)) {
            throw new AccessDeniedHttpException($this->messageTranslator->trans('errors.access_denied', [], $locale, 'Access denied.'));
        }
        $downloadAlreadyChecked = false;
        if (!$inline) {
            if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD, $cleanPath, $volume->name)) {
                throw new AccessDeniedHttpException($this->messageTranslator->trans('errors.access_denied', [], $locale, 'Access denied.'));
            }
            $downloadAlreadyChecked = true;
        }

        // Release PHP session lock before remote metadata checks & file streaming so downloads never freeze other requests.
        SessionLockReleaser::release($request, $this->tokenStorage);

        $filesystem = null;
        $getFilesystem = function () use ($profile, $volume, $locale, $requestDate, &$filesystem): FilesystemOperator {
            if ($filesystem !== null) {
                return $filesystem;
            }
            try {
                return $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);
            } catch (FileManagerException $e) {
                throw new BadRequestHttpException($this->messageTranslator->translateException($e, $locale), $e);
            }
        };

        $resolvedLocalFile = null;
        $resolvedLocalStat = null;
        $s3Head = null;
        try {
            if ($cleanPath !== '' && $this->volumeRegistry->isManagedLocalVolume($volume)) {
                $directLocal = $this->volumeRegistry->resolveManagedLocalFileDirect($volume, $cleanPath);
                $statAttempt = $directLocal !== null ? @stat($directLocal) : false;
                if (is_array($statAttempt)) {
                    $resolvedLocalFile = $directLocal;
                    $resolvedLocalStat = $statAttempt;
                }
                $exists = $resolvedLocalStat !== null;
            } else {
                $fs = $getFilesystem();
                $resolvedLocalFile = $cleanPath !== '' ? $this->resolveSafeLocalFilePath($volume, $fs, $cleanPath) : null;
                $statAttempt = $resolvedLocalFile !== null ? @stat($resolvedLocalFile) : false;
                if (is_array($statAttempt)) {
                    $resolvedLocalStat = $statAttempt;
                } else {
                    $resolvedLocalFile = null;
                }

                $s3Head = ($resolvedLocalStat === null && $cleanPath !== '') ? $this->storageFactory?->headS3Object($volume, $cleanPath, $fs) : null;
                $exists = $cleanPath !== '' && ($resolvedLocalStat !== null || ($s3Head !== null ? $s3Head['exists'] : $fs->fileExists($cleanPath)));
            }
            if (!$exists) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.file_not_found', [], $locale, 'File not found.'));
            }

            if ($s3Head !== null && $s3Head['mimeType'] !== '') {
                $mimeType = $s3Head['mimeType'];
            } elseif ($resolvedLocalFile !== null) {
                $mimeType = $this->detectLocalMimeType($resolvedLocalFile);
            } else {
                try {
                    $mimeType = $getFilesystem()->mimeType($cleanPath);
                } catch (Throwable) {
                    $mimeType = 'application/octet-stream';
                }
            }
            $filename = PathNormalizer::basenameUtf8($cleanPath);
            $fileSize = $resolvedLocalStat !== null
                ? (int) $resolvedLocalStat['size']
                : ($s3Head !== null ? $s3Head['size'] : $getFilesystem()->fileSize($cleanPath));
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (SymbolicLinkEncountered) {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.file_not_found', [], $locale, 'File not found.'));
        } catch (FilesystemException|RuntimeException $e) {
            $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'download', $volume->name, $volume->driver);

            throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
        }

        $effectiveMime = $mimeType !== '' ? $mimeType : 'application/octet-stream';
        if (preg_match('/^[a-z0-9!#$&^_.+-]+\/[a-z0-9!#$&^_.+-]+$/i', trim(explode(';', $effectiveMime, 2)[0])) !== 1) {
            $effectiveMime = 'application/octet-stream';
        }
        $lowerMime = trim(explode(';', strtolower($effectiveMime), 2)[0]);
        $ext = PathNormalizer::extensionUtf8($filename);
        $forceAttachment = $this->isActiveDocument($lowerMime, $ext, $filename);
        $previewDisabledByConfig = ($lowerMime === 'application/pdf' && ($profile->ui['allow_pdf_preview'] ?? true) === false)
            || (str_starts_with($lowerMime, 'video/') && ($profile->ui['allow_video_preview'] ?? true) === false);
        $isPreviewableInline = !$forceAttachment && $this->isInlinePreviewableMime($lowerMime);
        $disposition = ($inline && !$forceAttachment && !$previewDisabledByConfig && $isPreviewableInline)
            ? HeaderUtils::DISPOSITION_INLINE
            : HeaderUtils::DISPOSITION_ATTACHMENT;

        if (!$downloadAlreadyChecked
            && $disposition === HeaderUtils::DISPOSITION_ATTACHMENT
            && !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD, $cleanPath, $volume->name)
        ) {
            throw new AccessDeniedHttpException($this->messageTranslator->trans('errors.access_denied', [], $locale, 'Access denied.'));
        }

        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $filename);
        if (!is_string($asciiFallback) || $asciiFallback === '') {
            $asciiFallback = 'download';
        }
        $asciiFallback = str_replace(['/', '\\', '"', '%'], '_', $asciiFallback);
        $safeContentType = $lowerMime === 'text/plain' ? 'text/plain; charset=UTF-8' : $lowerMime;
        $contentDisposition = HeaderUtils::makeDisposition($disposition, $filename, $asciiFallback);

        $isGet = $request->isMethod('GET');
        $presignedRedirect = ($isGet && !$forceProxy && !$forceAttachment)
            ? $this->tryBuildPresignedRedirect(
                $profile,
                $volume,
                $cleanPath,
                $fileSize,
                $disposition,
                $contentDisposition,
                $safeContentType,
            )
            : null;
        if ($presignedRedirect !== null) {
            return $presignedRedirect;
        }

        $isLocal = $volume->isLocalFilesystem();
        $canS3Range = !$isLocal
            && $volume->driver === 'AwsS3'
            && $this->storageFactory !== null
            && $this->storageFactory->canRunS3CommandPool($volume, $getFilesystem());
        $supportsRange = $isLocal || $canS3Range;
        $allowRange = $isGet && $supportsRange;
        $hasRangeHeader = $isGet && $request->headers->has('Range');
        $localFile = $isLocal
            ? ($resolvedLocalFile ?? $this->resolveSafeLocalFilePath($volume, $getFilesystem(), $cleanPath))
            : null;
        $usesUserIdToken = ShareLinkService::volumeUsesUserIdToken($rawVolume, $profile);
        $usesDateTokens = ShareLinkService::volumeUsesDateTokens($rawVolume);
        $isPrivateContext = $volume->private
            || $profile->isVoterEnabled()
            || $usesUserIdToken
            || ($this->security?->getUser() !== null)
            || $request->headers->has('Authorization')
            || $request->hasPreviousSession();
        $allowInlineRevalidation = $disposition === HeaderUtils::DISPOSITION_INLINE
            && !$volume->private
            && !$usesUserIdToken;
        $isNoStore = $isPrivateContext && !$allowInlineRevalidation;
        $emitLastModified = !$isNoStore && !$usesDateTokens;

        $etag = null;
        $localMtime = null;
        if ($localFile !== null) {
            $st = $resolvedLocalStat ?? @stat($localFile);
            $localMtime = is_array($st) ? (int) $st['mtime'] : ((@filemtime($localFile)) ?: null);
            if (!$isNoStore) {
                $sizeStr = is_array($st) ? (string) $st['size'] : (string) @filesize($localFile);
                $etag = md5($localFile . ':' . (string) ($localMtime ?? '') . ':' . $sizeStr);
            }
        } elseif (!$isNoStore && $s3Head !== null) {
            $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
            $etag = md5($canonicalKey . ':' . (string) $s3Head['size'] . ':' . (string) $s3Head['lastModified'] . ':' . $s3Head['etag']);
        }

        $remoteMtime = ($s3Head !== null && $s3Head['lastModified'] > 0) ? $s3Head['lastModified'] : null;
        $effectiveMtime = $localMtime ?? $remoteMtime;

        // Per RFC 9110 §13.2.2, evaluate conditional GET/HEAD validators (If-None-Match / If-Modified-Since)
        // BEFORE Range for both local and remote files so conditional requests with Range return 304 (never 416/206).
        if (!$isNoStore && ($etag !== null || ($emitLastModified && $effectiveMtime !== null))) {
            $notModifiedProbe = new Response('', Response::HTTP_OK);
            if ($etag !== null) {
                $notModifiedProbe->setEtag($etag);
            }
            if ($emitLastModified && $effectiveMtime !== null) {
                $notModifiedProbe->setLastModified((new DateTimeImmutable())->setTimestamp($effectiveMtime));
            }
            if ($notModifiedProbe->isNotModified($request)) {
                $this->applyCommonSecurityAndCacheHeaders($notModifiedProbe, $isPrivateContext, $isNoStore, $usesDateTokens);
                $notModifiedProbe->headers->set('Content-Security-Policy', "default-src 'none'");

                return $notModifiedProbe;
            }
        }

        $ignoreRange = $hasRangeHeader && !$this->matchesIfRange($request, $etag, $emitLastModified ? $effectiveMtime : null);
        $invalidLocalRange = false;
        $parsedLocalRange = null;
        if ($localFile !== null && $hasRangeHeader && !$ignoreRange && $fileSize > 0) {
            $rangeHeader = $request->headers->get('Range');
            if (is_string($rangeHeader) && $rangeHeader !== '') {
                $parsedLocalRange = HttpByteRangeParser::parseSingleByteRange($rangeHeader, $fileSize);
                if ($parsedLocalRange['status'] === 'invalid') {
                    $invalidLocalRange = true;
                }
            }
        }
        if ($invalidLocalRange) {
            $response = new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, [
                'Content-Range' => sprintf('bytes */%d', $fileSize),
                'Accept-Ranges' => 'bytes',
            ]);
        } elseif ($localFile !== null && $fileSize === 0 && $hasRangeHeader) {
            $response = new Response('', Response::HTTP_OK);
            $response->headers->set('Content-Length', '0');
        } else {
            $response = $localFile !== null
                ? new BinaryFileResponse($localFile, Response::HTTP_OK, [], false, null, false, $emitLastModified)
                : $this->buildStreamResponse($request, $getFilesystem(), $volume, $cleanPath, $fileSize, $allowRange && !$ignoreRange, $canS3Range);
        }
        $this->applyCommonSecurityAndCacheHeaders($response, $isPrivateContext, $isNoStore, $usesDateTokens);

        if ($response->getStatusCode() === Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'");

            return $response;
        }

        $response->headers->set('Content-Type', $safeContentType);
        $response->headers->set('Content-Disposition', $contentDisposition);
        $response->headers->set('Accept-Ranges', ($supportsRange && $fileSize > 0) ? 'bytes' : 'none');

        $isInlinePdf = $disposition === HeaderUtils::DISPOSITION_INLINE && $lowerMime === 'application/pdf';
        $response->headers->set(
            'Content-Security-Policy',
            $isInlinePdf
                ? "default-src 'self'; script-src 'none'; style-src 'self' 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'"
                : "default-src 'none'; sandbox",
        );

        if (!$isNoStore) {
            if ($etag !== null) {
                $response->setEtag($etag);
            }
            if ($emitLastModified && $effectiveMtime !== null && !$response->headers->has('Last-Modified')) {
                $response->setLastModified((new DateTimeImmutable())->setTimestamp($effectiveMtime));
            }
        }

        if ($response instanceof BinaryFileResponse && $hasRangeHeader) {
            if ($fileSize > 0 && !$ignoreRange && $parsedLocalRange !== null && $parsedLocalRange['status'] === 'ok') {
                $request->headers->set('Range', sprintf('bytes=%d-%d', $parsedLocalRange['start'], $parsedLocalRange['end']));
                $request->headers->remove('If-Range');
                $response->prepare($request);
            } else {
                $request->headers->remove('Range');
                $request->headers->remove('If-Range');
            }
        }

        return $response;
    }

    private function matchesIfRange(Request $request, ?string $etag, ?int $mtime): bool
    {
        if (!$request->headers->has('If-Range')) {
            return true;
        }

        $ifRange = $request->headers->get('If-Range');
        if ($ifRange === null || trim($ifRange) === '') {
            return false;
        }

        $trimmed = trim($ifRange);
        if (str_starts_with($trimmed, 'W/') || str_starts_with($trimmed, '"')) {
            return $etag !== null && $trimmed === '"' . $etag . '"';
        }

        if ($mtime === null) {
            return false;
        }

        $ifRangeDt = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $trimmed, new DateTimeZone('UTC'));

        return $ifRangeDt !== false && $ifRangeDt->format('D, d M Y H:i:s \G\M\T') === $trimmed && $mtime === $ifRangeDt->getTimestamp();
    }

    private function resolveSafeLocalFilePath(VolumeConfig $volume, FilesystemOperator $filesystem, string $cleanPath): ?string
    {
        return $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath);
    }

    private function tryBuildPresignedRedirect(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $cleanPath,
        int $fileSize,
        string $disposition,
        string $contentDisposition,
        string $contentType,
    ): ?RedirectResponse {
        $cfg = $profile->directDownload;
        if (($cfg['enabled'] ?? false) !== true || $volume->driver !== 'AwsS3' || $this->storageFactory === null) {
            return null;
        }

        if ($disposition === HeaderUtils::DISPOSITION_INLINE && ($cfg['inline_preview'] ?? true) !== true) {
            return null;
        }

        $minBytes = max(0, ByteSizeParser::parse((string) ($cfg['min_size'] ?? '0')));
        if ($minBytes > 0 && $fileSize < $minBytes) {
            return null;
        }

        $ttl = is_int($cfg['expires'] ?? null) ? $cfg['expires'] : 300;
        try {
            $url = $this->storageFactory->createPresignedGetUrl($volume, $cleanPath, $ttl, $contentDisposition, $contentType);
        } catch (Throwable) {
            return null;
        }

        $redirect = new RedirectResponse($url, Response::HTTP_FOUND);
        $redirect->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $redirect->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $redirect->headers->set('Referrer-Policy', 'no-referrer');
        $redirect->headers->set('X-Content-Type-Options', 'nosniff');
        $redirect->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $redirect;
    }

    private function applyCommonSecurityAndCacheHeaders(Response $response, bool $isPrivateContext, bool $isNoStore, bool $usesDateTokens = false): void
    {
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if ($isPrivateContext) {
            $response->headers->set('Cache-Control', $isNoStore ? 'private, no-store, max-age=0' : 'private, no-cache, must-revalidate');
            $response->headers->set('Vary', 'Cookie, Authorization');
        } else {
            $response->headers->set('Cache-Control', $usesDateTokens ? 'public, no-cache, must-revalidate' : 'public, max-age=3600, must-revalidate');
        }
    }

    private function isActiveDocument(string $lowerMime, string $ext, string $filename = ''): bool
    {
        return in_array($lowerMime, self::ACTIVE_MIME_TYPES, true)
            || $ext === 'svg'
            || $ext === 'svgz'
            || ($filename !== '' && FileSecurityGuard::isSvgFilename($filename))
            || str_contains($lowerMime, 'svg')
            || str_contains($lowerMime, 'xml')
            || str_contains($lowerMime, 'html')
            || str_contains($lowerMime, 'script');
    }

    private function isInlinePreviewableMime(string $lowerMime): bool
    {
        if (in_array($lowerMime, self::ACTIVE_MIME_TYPES, true)) {
            return false;
        }

        return str_starts_with($lowerMime, 'image/')
            || str_starts_with($lowerMime, 'video/')
            || str_starts_with($lowerMime, 'audio/')
            || $lowerMime === 'application/pdf'
            || $lowerMime === 'text/plain';
    }

    private function buildStreamResponse(
        Request $request,
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $cleanPath,
        int $fileSize,
        bool $allowRange = true,
        bool $canS3Range = false,
    ): Response {
        $rangeHeader = $allowRange ? $request->headers->get('Range') : null;
        if ($fileSize > 0 && is_string($rangeHeader) && $rangeHeader !== '') {
            $parsedRange = HttpByteRangeParser::parseSingleByteRange($rangeHeader, $fileSize);
            if ($parsedRange['status'] === 'invalid') {
                $invalid = new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE);
                $invalid->headers->set('Content-Range', sprintf('bytes */%d', $fileSize));
                $invalid->headers->set('Accept-Ranges', 'bytes');

                return $invalid;
            }
            if ($parsedRange['status'] === 'ok') {
                $start = $parsedRange['start'];
                $end = $parsedRange['end'];
                $length = ($end - $start) + 1;
                $storageFactory = $canS3Range ? $this->storageFactory : null;
                $response = new StreamedResponse(static function () use ($filesystem, $volume, $cleanPath, $start, $end, $length, $storageFactory): void {
                    if ($storageFactory !== null) {
                        $rangeStream = $storageFactory->openS3ObjectRangeStream($volume, $cleanPath, $start, $end, $filesystem);
                        if (is_resource($rangeStream)) {
                            try {
                                HttpByteRangeParser::echoStreamRange($rangeStream, 0, $length);
                            } finally {
                                if (is_resource($rangeStream)) {
                                    fclose($rangeStream);
                                }
                            }

                            return;
                        }
                    }

                    $stream = $filesystem->readStream($cleanPath);
                    if (!is_resource($stream)) {
                        return;
                    }
                    try {
                        HttpByteRangeParser::echoStreamRange($stream, $start, $length);
                    } finally {
                        if (is_resource($stream)) {
                            fclose($stream);
                        }
                    }
                }, Response::HTTP_PARTIAL_CONTENT);

                $response->headers->set('Content-Range', sprintf('bytes %d-%d/%d', $start, $end, $fileSize));
                $response->headers->set('Content-Length', (string) $length);

                return $response;
            }
        }

        $response = new StreamedResponse(static function () use ($filesystem, $cleanPath): void {
            $stream = $filesystem->readStream($cleanPath);
            if (!is_resource($stream)) {
                return;
            }
            try {
                fpassthru($stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
        });
        if ($fileSize >= 0) {
            $response->headers->set('Content-Length', (string) $fileSize);
        }

        return $response;
    }

    /**
     * Mirrors Flysystem's FallbackMimeTypeDetector on verified local files without constructing a Flysystem
     * operator: inconclusive fileinfo sniffs (e.g. ASCII text inside a `.bin` file) fall back to extension mapping.
     */
    private function detectLocalMimeType(string $resolvedLocalFile): string
    {
        $mimeTypes = MimeTypes::getDefault();
        $guessed = $mimeTypes->guessMimeType($resolvedLocalFile);
        if (is_string($guessed) && $guessed !== '' && !in_array($guessed, self::INCONCLUSIVE_MIME_TYPES, true)) {
            return $guessed;
        }

        $ext = PathNormalizer::extensionUtf8($resolvedLocalFile);
        if ($ext === '') {
            return is_string($guessed) && $guessed !== '' ? $guessed : 'application/octet-stream';
        }

        $byExt = $mimeTypes->getMimeTypes($ext);
        if (isset($byExt[0]) && $byExt[0] !== '') {
            return $byExt[0];
        }

        return 'application/octet-stream';
    }
}
