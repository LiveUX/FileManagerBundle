<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\SymbolicLinkEncountered;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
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
        $profileName = is_string($q['profile'] ?? null) ? $q['profile'] : 'default';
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

        try {
            $volStr = is_string($volumeName) && $volumeName !== '' ? $volumeName : null;
            $rawVolume = $this->volumeRegistry->getRawVolumeForProfile($profile, $volStr);
            $volume = $this->volumeRegistry->resolveRawVolume($rawVolume);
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
        $getFilesystem = function () use ($profile, $volume, $locale, &$filesystem): FilesystemOperator {
            if ($filesystem !== null) {
                return $filesystem;
            }
            try {
                return $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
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
        $forceAttachment = $this->isActiveDocument($lowerMime, $ext);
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

        $asciiFallback = preg_replace('/[^\x20-\x7E]/', '_', $filename) ?: 'download';
        $asciiFallback = str_replace(['/', '\\', '"', '%'], '_', $asciiFallback);
        $safeContentType = $lowerMime === 'text/plain' ? 'text/plain; charset=UTF-8' : $lowerMime;
        $contentDisposition = HeaderUtils::makeDisposition($disposition, $filename, $asciiFallback);

        $presignedRedirect = (!$forceProxy && !$forceAttachment)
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
        $allowRange = $isLocal || $canS3Range;
        $hasRangeHeader = $request->headers->has('Range');
        $localFile = $isLocal
            ? ($resolvedLocalFile ?? $this->resolveSafeLocalFilePath($volume, $getFilesystem(), $cleanPath))
            : null;
        $isPrivateContext = $volume->private
            || $profile->isVoterEnabled()
            || ShareLinkService::volumeUsesUserIdToken($rawVolume)
            || ($this->security?->getUser() !== null)
            || $request->headers->has('Authorization')
            || $request->hasPreviousSession();
        $allowInlineRevalidation = $disposition === HeaderUtils::DISPOSITION_INLINE && !$volume->private;
        $isNoStore = $isPrivateContext && !$allowInlineRevalidation;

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
            $etag = md5($volume->name . ':' . $cleanPath . ':' . (string) $s3Head['size'] . ':' . (string) $s3Head['lastModified']);
        }

        $remoteMtime = ($s3Head !== null && $s3Head['lastModified'] > 0) ? $s3Head['lastModified'] : null;
        $ignoreRange = $hasRangeHeader && !$this->matchesIfRange($request, $etag, $localMtime ?? $remoteMtime);
        $invalidLocalRange = false;
        if ($localFile !== null && $hasRangeHeader && !$ignoreRange && $fileSize > 0) {
            $rangeHeader = $request->headers->get('Range');
            if (is_string($rangeHeader) && $rangeHeader !== '') {
                $parsedRange = \LiveUX\FileManagerBundle\Util\HttpByteRangeParser::parseSingleByteRange($rangeHeader, $fileSize);
                if ($parsedRange['status'] === 'invalid') {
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
                ? new BinaryFileResponse($localFile, Response::HTTP_OK, [], false, null, false, true)
                : $this->buildStreamResponse($request, $getFilesystem(), $volume, $cleanPath, $fileSize, $allowRange && !$ignoreRange, $canS3Range);
        }
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if ($isPrivateContext) {
            $response->headers->set('Cache-Control', $isNoStore ? 'private, no-store, max-age=0' : 'private, no-cache, must-revalidate');
            $response->headers->set('Vary', 'Cookie, Authorization');
        } else {
            $response->headers->set('Cache-Control', 'public, max-age=3600, must-revalidate');
        }

        if ($response->getStatusCode() === Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE) {
            $response->headers->set('Content-Security-Policy', "default-src 'none'");

            return $response;
        }

        $response->headers->set('Content-Type', $safeContentType);
        $response->headers->set('Content-Disposition', $contentDisposition);
        $response->headers->set('Accept-Ranges', ($allowRange && $fileSize > 0) ? 'bytes' : 'none');

        $isInlinePdf = $disposition === HeaderUtils::DISPOSITION_INLINE && $lowerMime === 'application/pdf';
        $response->headers->set(
            'Content-Security-Policy',
            $isInlinePdf
                ? "default-src 'self'; script-src 'none'; style-src 'self' 'unsafe-inline'; object-src 'self'; frame-ancestors 'self'"
                : "default-src 'none'; sandbox",
        );

        if (!$isNoStore && $etag !== null) {
            $response->setEtag($etag);
            if ($response->getStatusCode() === Response::HTTP_OK && $response->isNotModified($request)) {
                return $response;
            }
        }

        if ($response instanceof BinaryFileResponse && $hasRangeHeader && $fileSize > 0 && !$ignoreRange) {
            $response->prepare($request);
        }

        return $response;
    }

    private function matchesIfRange(Request $request, ?string $etag, ?int $mtime): bool
    {
        $ifRange = $request->headers->get('If-Range');
        if (!is_string($ifRange) || trim($ifRange) === '') {
            return true;
        }

        $trimmed = trim($ifRange);
        if (str_starts_with($trimmed, 'W/') || str_starts_with($trimmed, '"')) {
            return $etag !== null && $trimmed === '"' . $etag . '"';
        }

        if ($mtime === null) {
            return false;
        }

        $ifRangeTs = strtotime($trimmed);

        return $ifRangeTs !== false && $mtime <= $ifRangeTs;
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
        $redirect->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $redirect->headers->set('Referrer-Policy', 'no-referrer');
        $redirect->headers->set('X-Content-Type-Options', 'nosniff');

        return $redirect;
    }

    private function isActiveDocument(string $lowerMime, string $ext): bool
    {
        return in_array($lowerMime, self::ACTIVE_MIME_TYPES, true)
            || $ext === 'svg'
            || $ext === 'svgz'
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
            $parsedRange = \LiveUX\FileManagerBundle\Util\HttpByteRangeParser::parseSingleByteRange($rangeHeader, $fileSize);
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
                                fpassthru($rangeStream);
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
                        \LiveUX\FileManagerBundle\Util\HttpByteRangeParser::echoStreamRange($stream, $start, $length);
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
