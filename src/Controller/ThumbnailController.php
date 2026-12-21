<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Controller;

use DateTimeImmutable;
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
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use LiveUX\FileManagerBundle\Util\SessionLockReleaser;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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

final readonly class ThumbnailController
{
    private const int MAX_THUMBNAIL_SOURCE_BYTES = 26_214_400; // 25 MB memory DoS guard
    private const array SAFE_FALLBACK_MIMES = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
        'image/bmp', 'image/x-icon', 'image/vnd.microsoft.icon',
    ];

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private ThumbnailManager $thumbnailManager,
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private MessageTranslator $messageTranslator = new MessageTranslator(),
        private SvgSanitizer $svgSanitizer = new SvgSanitizer(),
        ?Security $security = null,
        private CloudErrorClassifier $cloudErrorClassifier = new CloudErrorClassifier(),
        private ?FlysystemStorageFactory $storageFactory = null,
        private ?TokenStorageInterface $tokenStorage = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        unset($security);
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function __invoke(Request $request): Response
    {
        $q = $request->query->all();
        if (
            is_array($q['profile'] ?? null)
            || is_array($q['volume'] ?? null)
            || is_array($q['path'] ?? null)
        ) {
            throw new BadRequestHttpException('Invalid query parameter.');
        }
        $profileName = is_string($q['profile'] ?? null) && $q['profile'] !== '' ? $q['profile'] : 'default';
        $volumeName = $q['volume'] ?? null;
        $rawPath = is_string($q['path'] ?? null) ? $q['path'] : '';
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

        if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name)) {
            throw new AccessDeniedHttpException($this->messageTranslator->trans('errors.access_denied', [], $locale, 'Access denied.'));
        }

        $ext = PathNormalizer::extensionUtf8($cleanPath);
        if ($cleanPath === '' || !in_array($ext, FileSecurityGuard::SAFE_THUMBNAIL_EXTENSIONS, true)) {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
        }

        // Release PHP session lock before remote I/O & GD/Imagick resize so parallel gallery thumbnails run concurrently.
        SessionLockReleaser::release($request, $this->tokenStorage);

        $resolvedFilesystem = null;
        $getFilesystem = function () use (&$resolvedFilesystem, $profile, $volume, $locale, $requestDate): FilesystemOperator {
            if ($resolvedFilesystem !== null) {
                return $resolvedFilesystem;
            }
            try {
                return $resolvedFilesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);
            } catch (FileManagerException $e) {
                throw new BadRequestHttpException($this->messageTranslator->translateException($e, $locale), $e);
            }
        };

        // Explicitly public volumes without voter or per-user path scoping remain publicly cacheable
        // even when the browser carries a host session cookie, while Authorization headers always stay private.
        $isPrivateContext = $volume->private
            || $profile->isVoterEnabled()
            || ShareLinkService::volumeUsesUserIdToken($rawVolume, $profile)
            || $request->headers->has('Authorization');
        $usesDateTokens = ShareLinkService::volumeUsesDateTokens($rawVolume);
        $emitLastModified = !$isPrivateContext && !$usesDateTokens;

        $privateMaxAge = $usesDateTokens ? 0 : max(0, min(86400, (int) ($profile->thumbnail['private_max_age'] ?? 0)));

        $canonicalPath = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $cacheEnabled = ($profile->cache['enabled'] ?? true) === true;
        $browserFreshnessCacheEnabled = $cacheEnabled && !$usesDateTokens;
        $effectiveTtl = $cacheEnabled
            ? ($volume->cacheTtl ?? (int) ($profile->cache['ttl'] ?? 0))
            : 0;
        $thumbnailEnabled = ($profile->thumbnail['enabled'] ?? true) === true
            && ($profile->thumbnail['driver'] ?? 'auto') !== 'none';

        if ($ext === 'svg') {
            try {
                return $this->serveSanitizedSvgResponse($request, $volume, $getFilesystem, $profile, $cleanPath, $canonicalPath, $locale, $isPrivateContext, $browserFreshnessCacheEnabled, $effectiveTtl, $privateMaxAge, $thumbnailEnabled, $emitLastModified);
            } catch (HttpExceptionInterface $e) {
                throw $e;
            } catch (SymbolicLinkEncountered) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            } catch (FilesystemException|RuntimeException $e) {
                $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'thumbnail_svg', $volume->name, $volume->driver);

                throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
            }
        }

        $cachedFile = $thumbnailEnabled ? $this->thumbnailManager->getCachedPath($profile, $canonicalPath) : '';
        $cachedStat = ($cachedFile !== '' && is_file($cachedFile)) ? @stat($cachedFile) : false;
        $hasCachedFile = is_array($cachedStat);
        $cachedMtime = $hasCachedFile ? (int) $cachedStat['mtime'] : null;

        $isStale = false;
        $skipRemoteStat = false;
        if ($hasCachedFile && $volume->isNetwork() && $effectiveTtl > 0 && $cachedMtime !== null && (time() - $cachedMtime) < $effectiveTtl) {
            // Skip remote HeadObject round-trips AND lazy S3Client construction on fresh cloud thumbnail cache hits.
            $skipRemoteStat = true;
        }

        $s3Head = null;
        $localReal = null;
        $localStat = null;
        $filesystem = null;
        $sourceMtime = null;
        if (!$skipRemoteStat) {
            try {
                // Managed local volumes check confinement & stat directly without booting Flysystem (even on 404/symlinks).
                if ($this->volumeRegistry->isManagedLocalVolume($volume)) {
                    $directLocalReal = $this->volumeRegistry->resolveManagedLocalFileDirect($volume, $cleanPath);
                    $directStat = $directLocalReal !== null ? @stat($directLocalReal) : false;
                    if (is_array($directStat)) {
                        $localReal = $directLocalReal;
                        $localStat = $directStat;
                        $exists = true;
                    } else {
                        $exists = false;
                    }
                } else {
                    $filesystem = $getFilesystem();
                    $localReal = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath);
                    $statAttempt = $localReal !== null ? @stat($localReal) : false;
                    if (is_array($statAttempt)) {
                        $localStat = $statAttempt;
                    } else {
                        $localReal = null;
                    }
                    $s3Head = $localStat === null ? $this->storageFactory?->headS3Object($volume, $cleanPath, $filesystem) : null;
                    $exists = $localStat !== null || ($s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($cleanPath));
                }
            } catch (HttpExceptionInterface $e) {
                throw $e;
            } catch (SymbolicLinkEncountered) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            } catch (FilesystemException|RuntimeException $e) {
                $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'thumbnail', $volume->name, $volume->driver);

                throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
            }
            if (!$exists) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            }

            if ($hasCachedFile && $cachedMtime !== null) {
                try {
                    $sourceMtime = $localStat !== null
                        ? (int) $localStat['mtime']
                        : ($s3Head !== null ? $s3Head['lastModified'] : $getFilesystem()->lastModified($cleanPath));
                    if ($sourceMtime > $cachedMtime) {
                        $isStale = true;
                    }
                } catch (Throwable) {
                    // Keep cached thumbnail when source mtime is unavailable.
                }
            }
        }

        if (!$hasCachedFile || $isStale) {
            try {
                $driver = $this->thumbnailManager->resolveDriver($profile);
            } catch (FileManagerException $e) {
                return $this->serviceUnavailableTextResponse($e, $locale);
            }
            if ($driver === null) {
                $strategy = (string) ($profile->thumbnail['on_missing_driver'] ?? 'fallback_original');
                if ($strategy === 'icon' || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD, $cleanPath, $volume->name)) {
                    throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
                }
            }

            if ($localStat !== null) {
                $sourceSize = (int) $localStat['size'];
            } elseif ($s3Head !== null) {
                $sourceSize = $s3Head['size'];
            } else {
                try {
                    $filesystem ??= $getFilesystem();
                    $sourceSize = $filesystem->fileSize($cleanPath);
                } catch (Throwable) {
                    $sourceSize = -1;
                }
            }
            if ($sourceSize > self::MAX_THUMBNAIL_SOURCE_BYTES) {
                return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }

            if ($driver !== null) {
                $tempToCleanup = null;
                $exceededMax = false;
                $wasEmpty = false;
                try {
                    $loader = function () use ($volume, $getFilesystem, &$filesystem, $cleanPath, $localReal, $localStat, &$tempToCleanup, &$exceededMax, &$wasEmpty): ?string {
                        $resolved = $this->resolveOrStreamBoundedSourceFile(
                            $volume,
                            $localReal !== null ? null : ($filesystem ??= $getFilesystem()),
                            $cleanPath,
                            self::MAX_THUMBNAIL_SOURCE_BYTES,
                            $localReal,
                            $localStat !== null ? (int) $localStat['size'] : null,
                        );
                        if ($resolved['status'] === 'too_large') {
                            $exceededMax = true;

                            return null;
                        }
                        if ($resolved['status'] === 'empty') {
                            $wasEmpty = true;

                            return null;
                        }
                        if ($resolved['isTemp']) {
                            $tempToCleanup = $resolved['path'];
                        }

                        return $resolved['path'];
                    };

                    try {
                        $result = $this->thumbnailManager->generateFromLazyFile($profile, $canonicalPath, $loader, $isStale, $sourceMtime);
                    } catch (FileManagerException $e) {
                        return $this->serviceUnavailableTextResponse($e, $locale);
                    } catch (FilesystemException|RuntimeException $e) {
                        $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'thumbnail', $volume->name, $volume->driver);

                        throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
                    }

                    if ($exceededMax) {
                        return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
                    }
                    if ($wasEmpty) {
                        throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
                    }

                    $generated = $result['path'];
                    if ($generated === null) {
                        $this->assertOriginalFallbackAllowed($profile, $volume->name, $cleanPath, $locale);
                        $fallbackFile = $result['loadedFile'];
                        $fallbackIsTemp = $tempToCleanup !== null && $fallbackFile === $tempToCleanup;
                        if ($fallbackFile === null) {
                            try {
                                $resolvedFallback = $this->resolveOrStreamBoundedSourceFile(
                                    $volume,
                                    $localReal !== null ? null : ($filesystem ??= $getFilesystem()),
                                    $cleanPath,
                                    self::MAX_THUMBNAIL_SOURCE_BYTES,
                                    $localReal,
                                    $localStat !== null ? (int) $localStat['size'] : null,
                                );
                            } catch (FileManagerException $e) {
                                throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans('errors.action_failed', [], $locale, 'Storage unavailable.'), $e);
                            } catch (FilesystemException|RuntimeException $e) {
                                $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'thumbnail', $volume->name, $volume->driver);

                                throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
                            }
                            if ($resolvedFallback['status'] === 'too_large') {
                                return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
                            }
                            if ($resolvedFallback['status'] === 'empty') {
                                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
                            }
                            if ($resolvedFallback['isTemp']) {
                                $tempToCleanup = $resolvedFallback['path'];
                            }
                            $fallbackIsTemp = $resolvedFallback['isTemp'];
                            $fallbackFile = $resolvedFallback['path'];
                        }
                        if (is_string($fallbackFile) && is_file($fallbackFile)) {
                            $response = $this->serveValidatedOriginalFileFallback(
                                $request,
                                $profile,
                                $volume->name,
                                $cleanPath,
                                $fallbackFile,
                                $locale,
                                $isPrivateContext,
                                $privateMaxAge,
                                $fallbackIsTemp,
                                true,
                                $emitLastModified,
                                $usesDateTokens,
                            );
                            if ($fallbackIsTemp) {
                                // Ownership transferred to BinaryFileResponse::deleteFileAfterSend(true).
                                $tempToCleanup = null;
                            }

                            return $response;
                        }

                        throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
                    }

                    $cachedFile = $generated;
                    $cachedStat = @stat($cachedFile);
                } finally {
                    if (is_string($tempToCleanup) && is_file($tempToCleanup)) {
                        @unlink($tempToCleanup);
                    }
                }
            } else {
                $missingDriverTemp = null;
                try {
                    try {
                        $resolvedFallback = $this->resolveOrStreamBoundedSourceFile(
                            $volume,
                            $localReal !== null ? null : ($filesystem ??= $getFilesystem()),
                            $cleanPath,
                            self::MAX_THUMBNAIL_SOURCE_BYTES,
                            $localReal,
                            $localStat !== null ? (int) $localStat['size'] : null,
                        );
                    } catch (FileManagerException $e) {
                        throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans('errors.action_failed', [], $locale, 'Storage unavailable.'), $e);
                    } catch (FilesystemException|RuntimeException $e) {
                        $classified = $this->cloudErrorClassifier->classifyAndLog($e, 'thumbnail', $volume->name, $volume->driver);

                        throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans($classified['translationKey'], [], $locale, $classified['fallbackMessage']), $e);
                    }
                    if ($resolvedFallback['status'] === 'too_large') {
                        return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
                    }
                    if ($resolvedFallback['status'] === 'empty' || !is_string($resolvedFallback['path']) || !is_file($resolvedFallback['path'])) {
                        throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
                    }
                    if ($resolvedFallback['isTemp']) {
                        $missingDriverTemp = $resolvedFallback['path'];
                    }

                    $response = $this->serveValidatedOriginalFileFallback(
                        $request,
                        $profile,
                        $volume->name,
                        $cleanPath,
                        $resolvedFallback['path'],
                        $locale,
                        $isPrivateContext,
                        $privateMaxAge,
                        $resolvedFallback['isTemp'],
                        true,
                        $emitLastModified,
                        $usesDateTokens,
                    );
                    if ($resolvedFallback['isTemp']) {
                        $missingDriverTemp = null;
                    }

                    return $response;
                } finally {
                    if (is_string($missingDriverTemp) && is_file($missingDriverTemp)) {
                        @unlink($missingDriverTemp);
                    }
                }
            }
        }

        $etagMtime = is_array($cachedStat) ? (string) $cachedStat['mtime'] : (string) @filemtime($cachedFile);
        $etagSize = is_array($cachedStat) ? (string) $cachedStat['size'] : (string) @filesize($cachedFile);
        $etag = md5($cachedFile . ':' . $etagMtime . ':' . $etagSize);
        $response = new BinaryFileResponse($cachedFile, Response::HTTP_OK, [], false, null, false, $emitLastModified);
        $this->applyBrowserCacheHeaders($response, $etag, $isPrivateContext, $browserFreshnessCacheEnabled, $this->hasCacheBustingVersion($request), $privateMaxAge);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * @param callable(): FilesystemOperator $getFilesystem
     */
    private function serveSanitizedSvgResponse(
        Request $request,
        VolumeConfig $volume,
        callable $getFilesystem,
        ProfileConfig $profile,
        string $cleanPath,
        string $canonicalPath,
        string $locale,
        bool $isPrivateContext,
        bool $cacheEnabled,
        int $effectiveTtl,
        int $privateMaxAge = 0,
        bool $thumbnailEnabled = true,
        bool $emitLastModified = false,
    ): Response {
        $sanitizeSvg = ($profile->security['sanitize_svg'] ?? true) === true;
        $maxSvgBytes = $sanitizeSvg ? SvgSanitizer::MAX_SVG_BYTES : self::MAX_THUMBNAIL_SOURCE_BYTES;
        // Only persist sanitized SVGs into the shared thumbnail cache directory when thumbnails are enabled.
        $cachedSvgFile = ($sanitizeSvg && $thumbnailEnabled)
            ? $this->thumbnailManager->getCachedSvgPath($profile, $canonicalPath)
            : '';
        $cachedSvgStat = ($cachedSvgFile !== '' && is_file($cachedSvgFile)) ? @stat($cachedSvgFile) : false;
        $hasCachedSvg = is_array($cachedSvgStat);
        $cachedSvgMtime = $hasCachedSvg ? (int) $cachedSvgStat['mtime'] : null;

        $skipRemoteStat = false;
        if ($hasCachedSvg && $volume->isNetwork() && $effectiveTtl > 0 && $cachedSvgMtime !== null && (time() - $cachedSvgMtime) < $effectiveTtl) {
            $skipRemoteStat = true;
        }

        $isStale = false;
        $s3Head = null;
        $localReal = null;
        $localStat = null;
        $filesystem = null;
        $sourceMtime = null;
        if (!$skipRemoteStat) {
            if ($this->volumeRegistry->isManagedLocalVolume($volume)) {
                $directLocalReal = $this->volumeRegistry->resolveManagedLocalFileDirect($volume, $cleanPath);
                $directStat = $directLocalReal !== null ? @stat($directLocalReal) : false;
                if (is_array($directStat)) {
                    $localReal = $directLocalReal;
                    $localStat = $directStat;
                    $exists = true;
                } else {
                    $exists = false;
                }
            } else {
                $filesystem = $getFilesystem();
                $localReal = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath);
                $statAttempt = $localReal !== null ? @stat($localReal) : false;
                if (is_array($statAttempt)) {
                    $localStat = $statAttempt;
                } else {
                    $localReal = null;
                }
                $s3Head = $localStat === null ? $this->storageFactory?->headS3Object($volume, $cleanPath, $filesystem) : null;
                $exists = $localStat !== null || ($s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($cleanPath));
            }
            if (!$exists) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            }

            if ($hasCachedSvg && $cachedSvgMtime !== null) {
                try {
                    $sourceMtime = $localStat !== null
                        ? (int) $localStat['mtime']
                        : ($s3Head !== null ? $s3Head['lastModified'] : $getFilesystem()->lastModified($cleanPath));
                    if ($sourceMtime > $cachedSvgMtime) {
                        $isStale = true;
                    }
                } catch (Throwable) {
                    // Keep cached sanitized SVG when source mtime is unavailable.
                }
            }
        }

        if ($hasCachedSvg && !$isStale) {
            return $this->buildCachedSvgResponse($request, $cachedSvgFile, $isPrivateContext, $cacheEnabled, $privateMaxAge, is_array($cachedSvgStat) ? $cachedSvgStat : null, $emitLastModified);
        }

        if ($localStat !== null) {
            $sourceSize = (int) $localStat['size'];
        } elseif ($s3Head !== null) {
            $sourceSize = $s3Head['size'];
        } else {
            try {
                $filesystem ??= $getFilesystem();
                $sourceSize = $filesystem->fileSize($cleanPath);
            } catch (Throwable) {
                $sourceSize = -1;
            }
        }
        if ($sourceSize > $maxSvgBytes) {
            return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $exceededMaxSvg = false;
        $emptySvg = false;
        $loadAndSanitizeSvg = function () use (
            $volume,
            $getFilesystem,
            &$filesystem,
            $cleanPath,
            $localReal,
            $maxSvgBytes,
            $sanitizeSvg,
            $locale,
            &$exceededMaxSvg,
            &$emptySvg,
        ): ?string {
            try {
                if ($localReal !== null) {
                    $raw = @file_get_contents($localReal, false, null, 0, $maxSvgBytes + 1);
                    $binary = $raw === false ? '' : (strlen($raw) > $maxSvgBytes ? null : $raw);
                } else {
                    $binary = $this->readBoundedSourceBinary($volume, $filesystem ??= $getFilesystem(), $cleanPath, $maxSvgBytes);
                }
            } catch (FileManagerException $e) {
                throw new ServiceUnavailableHttpException(null, $this->messageTranslator->trans('errors.action_failed', [], $locale, 'Storage unavailable.'), $e);
            }
            if ($binary === null) {
                $exceededMaxSvg = true;

                return null;
            }
            if ($binary === '') {
                $emptySvg = true;

                return null;
            }

            if ($sanitizeSvg) {
                $clean = $this->svgSanitizer->sanitize($binary);
            } else {
                $clean = SvgSanitizer::hasUnsafeRawXmlPrologOrDoctype($binary)
                    ? ''
                    : $binary;
            }

            if ($clean === '') {
                $emptySvg = true;

                return null;
            }

            return $clean;
        };

        if ($sanitizeSvg && $cachedSvgFile !== '') {
            $svgResult = $this->thumbnailManager->generateCachedSvgFromLazy($profile, $canonicalPath, $loadAndSanitizeSvg, $isStale, $sourceMtime);
            if ($exceededMaxSvg) {
                return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
            if ($emptySvg) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            }
            if ($svgResult['path'] !== null && is_file($svgResult['path'])) {
                return $this->buildCachedSvgResponse($request, $svgResult['path'], $isPrivateContext, $cacheEnabled, $privateMaxAge, null, $emitLastModified);
            }
            $cleanSvg = $svgResult['svg'] ?? '';
        } else {
            $cleanSvg = $loadAndSanitizeSvg() ?? '';
            if ($exceededMaxSvg) {
                return $this->emptyStatusResponse(Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
            }
            if ($emptySvg) {
                throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
            }
        }

        if ($cleanSvg === '') {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
        }

        $response = new Response($cleanSvg);
        $response->headers->set('Content-Type', 'image/svg+xml');
        $this->applyBrowserCacheHeaders($response, md5($cleanSvg), $isPrivateContext, $cacheEnabled, $this->hasCacheBustingVersion($request), $privateMaxAge);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * @param array<int|string, int>|null $precomputedStat
     */
    private function buildCachedSvgResponse(
        Request $request,
        string $cachedSvgFile,
        bool $isPrivateContext,
        bool $cacheEnabled,
        int $privateMaxAge = 0,
        ?array $precomputedStat = null,
        bool $emitLastModified = false,
    ): Response {
        $st = $precomputedStat ?? @stat($cachedSvgFile);
        $mtime = is_array($st) ? (string) $st['mtime'] : (string) @filemtime($cachedSvgFile);
        $size = is_array($st) ? (string) $st['size'] : (string) @filesize($cachedSvgFile);
        $etag = md5($cachedSvgFile . ':' . $mtime . ':' . $size);
        $response = new BinaryFileResponse($cachedSvgFile, Response::HTTP_OK, [], false, null, false, $emitLastModified);
        $response->headers->set('Content-Type', 'image/svg+xml');
        $this->applyBrowserCacheHeaders($response, $etag, $isPrivateContext, $cacheEnabled, $this->hasCacheBustingVersion($request), $privateMaxAge);
        $response->isNotModified($request);

        return $response;
    }

    private function emptyStatusResponse(int $statusCode): Response
    {
        $response = new Response('', $statusCode);
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    private function assertOriginalFallbackAllowed(
        ProfileConfig $profile,
        string $volumeName,
        string $cleanPath,
        string $locale,
    ): void {
        $strategy = (string) ($profile->thumbnail['on_missing_driver'] ?? 'fallback_original');
        if ($strategy === 'icon') {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
        }

        if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DOWNLOAD, $cleanPath, $volumeName)) {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
        }
    }

    private function serveValidatedOriginalFileFallback(
        Request $request,
        ProfileConfig $profile,
        string $volumeName,
        string $cleanPath,
        string $localFilePath,
        string $locale,
        bool $isPrivateContext,
        int $privateMaxAge = 0,
        bool $deleteAfterSend = false,
        bool $downloadAlreadyChecked = false,
        bool $emitLastModified = false,
        bool $usesDateTokens = false,
    ): Response {
        if (!$downloadAlreadyChecked) {
            $this->assertOriginalFallbackAllowed($profile, $volumeName, $cleanPath, $locale);
        }

        $detectedMime = '';
        $info = @getimagesize($localFilePath);
        if (is_array($info)) {
            $detectedMime = strtolower(trim($info['mime']));
        } else {
            $guessed = MimeTypes::getDefault()->guessMimeType($localFilePath);
            $detectedMime = is_string($guessed) ? trim(explode(';', strtolower($guessed), 2)[0]) : '';
        }

        if (!in_array($detectedMime, self::SAFE_FALLBACK_MIMES, true)) {
            throw new NotFoundHttpException($this->messageTranslator->trans('errors.image_not_found', [], $locale, 'Image not found.'));
        }

        if ($deleteAfterSend) {
            $fileHash = @hash_file('md5', $localFilePath);
            $etag = is_string($fileHash) ? $fileHash : md5($volumeName . ':' . $cleanPath . ':' . (string) @filesize($localFilePath));
        } else {
            $stat = @stat($localFilePath);
            $etagMtime = is_array($stat) ? (string) $stat['mtime'] : (string) @filemtime($localFilePath);
            $etagSize = is_array($stat) ? (string) $stat['size'] : (string) @filesize($localFilePath);
            $etag = md5($localFilePath . ':' . $etagMtime . ':' . $etagSize);
        }

        $response = new BinaryFileResponse($localFilePath, Response::HTTP_OK, [], false, null, false, $emitLastModified && !$deleteAfterSend);
        if ($deleteAfterSend) {
            $response->deleteFileAfterSend(true);
        }
        $response->headers->set('Content-Type', $detectedMime);
        $fallbackCacheEnabled = (($profile->cache['enabled'] ?? true) === true) && !$usesDateTokens;
        $this->applyBrowserCacheHeaders($response, $etag, $isPrivateContext, $fallbackCacheEnabled, $this->hasCacheBustingVersion($request), $privateMaxAge);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Resolves a verified local file path directly (0 bytes copied to PHP RAM) or streams remote/cloud
     * images into a bounded temporary file (preventing 25 MB PHP string allocation).
     *
     * @return array{status: 'ok'|'too_large'|'empty', path: ?string, isTemp: bool}
     */
    private function resolveOrStreamBoundedSourceFile(
        VolumeConfig $volume,
        ?FilesystemOperator $filesystem,
        string $cleanPath,
        int $maxBytes = self::MAX_THUMBNAIL_SOURCE_BYTES,
        ?string $preResolvedLocalReal = null,
        ?int $preResolvedLocalSize = null,
    ): array {
        $targetReal = $preResolvedLocalReal ?? ($filesystem !== null ? $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath) : null);
        if ($targetReal !== null) {
            $size = $preResolvedLocalSize ?? @filesize($targetReal);
            if (!is_int($size) || $size <= 0) {
                return ['status' => 'empty', 'path' => null, 'isTemp' => false];
            }
            if ($size > $maxBytes) {
                return ['status' => 'too_large', 'path' => null, 'isTemp' => false];
            }

            return ['status' => 'ok', 'path' => $targetReal, 'isTemp' => false];
        }

        if ($filesystem === null) {
            return ['status' => 'empty', 'path' => null, 'isTemp' => false];
        }

        $stream = $filesystem->readStream($cleanPath);
        if (!is_resource($stream)) {
            return ['status' => 'empty', 'path' => null, 'isTemp' => false];
        }

        $tmpPath = PrivateTempDirectory::createTempFile('liveux_thumb_src_');
        if ($tmpPath === false) {
            fclose($stream);

            throw new FileManagerException('Unable to allocate temporary file for thumbnail source.', 'errors.action_failed');
        }

        $out = @fopen($tmpPath, 'wb');
        if ($out === false) {
            fclose($stream);
            @unlink($tmpPath);

            throw new FileManagerException('Unable to write temporary file for thumbnail source.', 'errors.action_failed');
        }

        $total = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new FileManagerException('Failed to read image stream.', 'errors.action_failed');
                }
                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read from image stream.', 'errors.action_failed');
                }
                $total += strlen($chunk);
                if ($total > $maxBytes) {
                    fclose($out);
                    $out = null;
                    @unlink($tmpPath);

                    return ['status' => 'too_large', 'path' => null, 'isTemp' => false];
                }
                if (fwrite($out, $chunk) !== strlen($chunk)) {
                    throw new FileManagerException('Failed to write thumbnail source temp file.', 'errors.action_failed');
                }
            }
        } catch (Throwable $e) {
            if (is_resource($out)) {
                fclose($out);
                $out = null;
            }
            @unlink($tmpPath);

            throw $e;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($total <= 0) {
            @unlink($tmpPath);

            return ['status' => 'empty', 'path' => null, 'isTemp' => false];
        }

        return ['status' => 'ok', 'path' => $tmpPath, 'isTemp' => true];
    }

    private function readBoundedSourceBinary(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanPath,
        int $maxBytes = self::MAX_THUMBNAIL_SOURCE_BYTES,
    ): ?string {
        $targetReal = $this->volumeRegistry->resolveManagedLocalFile($volume, $filesystem, $cleanPath);
        if ($targetReal !== null) {
            $size = @filesize($targetReal);
            if (is_int($size) && $size > $maxBytes) {
                return null;
            }
            $readLimit = max(1, $maxBytes) + 1;
            $data = @file_get_contents($targetReal, false, null, 0, $readLimit);
            if (is_string($data)) {
                return strlen($data) > $maxBytes ? null : $data;
            }
        }

        return $this->readBoundedBinary($filesystem, $cleanPath, $maxBytes);
    }

    private function readBoundedBinary(
        FilesystemOperator $filesystem,
        string $cleanPath,
        int $maxBytes = self::MAX_THUMBNAIL_SOURCE_BYTES,
    ): ?string {
        $stream = $filesystem->readStream($cleanPath);
        if (!is_resource($stream)) {
            return '';
        }

        try {
            $buffer = '';
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new FileManagerException('Failed to read image stream.', 'errors.action_failed');
                }
                if ($chunk === '') {
                    if (feof($stream)) {
                        break;
                    }
                    throw new FileManagerException('Unexpected empty read from image stream.', 'errors.action_failed');
                }
                $buffer .= $chunk;
                if (strlen($buffer) > $maxBytes) {
                    return null;
                }
            }

            return $buffer;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private function serviceUnavailableTextResponse(FileManagerException $e, string $locale): Response
    {
        $errResp = new Response($this->messageTranslator->translateException($e, $locale), Response::HTTP_SERVICE_UNAVAILABLE);
        $errResp->headers->set('Content-Type', 'text/plain; charset=UTF-8');
        $errResp->headers->set('X-Content-Type-Options', 'nosniff');
        $errResp->headers->set('Content-Security-Policy', "default-src 'none'");
        $errResp->headers->set('Referrer-Policy', 'no-referrer');
        $errResp->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $errResp->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $errResp;
    }

    private function hasCacheBustingVersion(Request $request): bool
    {
        $rawV = $request->query->all()['v'] ?? null;

        return is_string($rawV) && trim($rawV) !== '';
    }

    private function applyBrowserCacheHeaders(
        Response $response,
        string $etag,
        bool $isPrivate,
        bool $cacheEnabled = true,
        bool $isVersioned = false,
        int $privateMaxAge = 0,
    ): void {
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; sandbox");
        $response->headers->set('Referrer-Policy', 'no-referrer');
        if ($isPrivate) {
            if ($cacheEnabled && $isVersioned && $privateMaxAge > 0) {
                $response->headers->set('Cache-Control', sprintf('private, max-age=%d', $privateMaxAge));
            } else {
                $response->headers->set('Cache-Control', 'private, no-cache, must-revalidate');
            }
            $response->headers->set('Vary', 'Cookie, Authorization');
        } elseif (!$cacheEnabled) {
            $response->headers->set('Cache-Control', 'public, no-cache, must-revalidate');
        } elseif ($isVersioned) {
            $response->setPublic();
            $response->setMaxAge(2592000);
            $response->setSharedMaxAge(2592000);
            $response->setImmutable(true);
        } else {
            $response->headers->set('Cache-Control', 'public, max-age=3600, must-revalidate');
        }
        $response->setEtag($etag);
    }
}
