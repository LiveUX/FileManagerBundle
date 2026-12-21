<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToRetrieveMetadata;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\AssetEnrichmentResult;
use LiveUX\FileManagerBundle\AI\NullAssetEnricher;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Orchestrates optional AI metadata enrichment (alt, title, caption, tags) with:
 * - Zero forced AI dependency (gracefully unavailable when no AssetEnricherInterface is configured)
 * - Automatic image downscaling (default 1024px) before sending to Vision LLMs (~80% token savings)
 * - Per-profile opt-in, RBAC Voter enforcement, and optional private-volume cloud privacy guard
 */
final readonly class AssetEnrichmentService
{
    private const int MAX_SOURCE_BYTES = 20_971_520; // 20 MB safety cap

    private FileManagerAuthorizer $authorizer;

    public function __construct(
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private FolderMetadataStorageInterface $metadataStorage,
        DirectoryCacheManager $cacheManager,
        private ImageOptimizer $imageOptimizer = new ImageOptimizer(),
        private ?AssetEnricherInterface $enricher = null,
        ?AuthorizationCheckerInterface $authChecker = null,
        private FileSecurityGuard $fileSecurityGuard = new FileSecurityGuard(),
        private ?FlysystemStorageFactory $storageFactory = null,
        ?FileManagerAuthorizer $authorizer = null,
    ) {
        unset($cacheManager);
        $this->authorizer = $authorizer ?? new FileManagerAuthorizer($authChecker);
    }

    public function hasActiveEnricher(): bool
    {
        if ($this->enricher === null || $this->enricher instanceof NullAssetEnricher) {
            return false;
        }
        if (method_exists($this->enricher, 'isAvailable') && !$this->enricher->isAvailable()) {
            return false;
        }

        return true;
    }

    public function isAvailableForProfile(ProfileConfig $profile): bool
    {
        return $this->hasActiveEnricher()
            && $profile->isMetadataEnabled()
            && (($profile->ai['enabled'] ?? false) === true);
    }

    public function supportsMime(string $mimeType): bool
    {
        return $this->hasActiveEnricher() && ($this->enricher?->supports($mimeType) ?? false);
    }

    /**
     * Generates AI metadata suggestions WITHOUT mutating stored metadata (for editor review in the modal).
     */
    public function suggestMetadata(
        ProfileConfig $profile,
        string $path,
        ?string $volumeName = null,
        ?string $localeOverride = null,
        bool $skipVoter = false,
        ?string $localTempPath = null,
        ?VolumeConfig $resolvedVolume = null,
    ): AssetEnrichmentResult {
        [$cleanPath, $volume] = $this->resolveAndValidateEnrichmentTarget($profile, $path, $volumeName, $skipVoter, $resolvedVolume);

        return $this->suggestMetadataForResolvedTarget($profile, $cleanPath, $volume, $localeOverride, $localTempPath, $resolvedVolume);
    }

    private function suggestMetadataForResolvedTarget(
        ProfileConfig $profile,
        string $cleanPath,
        VolumeConfig $volume,
        ?string $localeOverride = null,
        ?string $localTempPath = null,
        ?VolumeConfig $resolvedVolume = null,
    ): AssetEnrichmentResult {
        $filesystem = $this->volumeRegistry->getStorageFactory()->create($resolvedVolume ?? $volume);
        $knownSize = null;
        if ($localTempPath !== null && is_file($localTempPath) && is_readable($localTempPath)) {
            $localSize = @filesize($localTempPath);
            if (is_int($localSize) && $localSize > 0) {
                $knownSize = $localSize;
            }
        }
        if ($knownSize === null && !$volume->isLocalFilesystem() && $this->storageFactory !== null) {
            $s3Head = $this->storageFactory->headS3Object($volume, $cleanPath, $filesystem);
            if ($s3Head !== null) {
                if (!$s3Head['exists']) {
                    throw new FileManagerException('File not found.', 'errors.file_not_found');
                }
                $knownSize = $s3Head['size'];
            }
        }
        if ($knownSize === null) {
            try {
                $knownSize = $filesystem->fileSize($cleanPath);
            } catch (UnableToRetrieveMetadata|FilesystemException) {
                throw new FileManagerException('File not found.', 'errors.file_not_found');
            }
        }

        return $this->runEnricherOnFile($filesystem, $profile, $cleanPath, $localeOverride, $knownSize, $localTempPath);
    }

    /**
     * Generates AI metadata and persists it into FolderMetadataStorageInterface.
     * When $onlyMissing is true, existing manual alt/title/caption/tags are never overwritten.
     */
    public function enrichAndSave(
        ProfileConfig $profile,
        string $path,
        ?string $volumeName = null,
        bool $onlyMissing = true,
        ?string $localeOverride = null,
        bool $skipVoter = false,
        ?string $localTempPath = null,
        ?VolumeConfig $resolvedVolume = null,
    ): AssetEnrichmentResult {
        if (!$profile->isMetadataEnabled()) {
            throw new AccessDeniedException('Metadata editing is disabled for this profile.', 'errors.access_denied');
        }

        [$cleanPath, $volume] = $this->resolveAndValidateEnrichmentTarget($profile, $path, $volumeName, $skipVoter, $resolvedVolume);
        if (!$skipVoter) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::EDIT_METADATA, $cleanPath, $volume->name);
        }

        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $existing = $this->metadataStorage->get($canonical);
        if (
            $onlyMissing
            && $existing->alt !== null
            && $existing->title !== null
            && $existing->caption !== null
            && $existing->tags !== []
        ) {
            return new AssetEnrichmentResult();
        }

        $suggestion = $this->suggestMetadataForResolvedTarget($profile, $cleanPath, $volume, $localeOverride, $localTempPath, $resolvedVolume);
        if ($suggestion->isEmpty()) {
            return $suggestion;
        }

        if (method_exists($this->metadataStorage, 'evict')) {
            $this->metadataStorage->evict($canonical);
        } elseif ($this->metadataStorage instanceof ResetInterface) {
            $this->metadataStorage->reset();
        }
        $latest = $this->metadataStorage->get($canonical);
        $merged = FolderMetadata::fromArray([
            'color' => $latest->color,
            'icon' => $latest->icon,
            'pinned' => $latest->pinned,
            'alt' => ($onlyMissing && $latest->alt !== null) ? $latest->alt : ($suggestion->alt ?? $latest->alt),
            'title' => ($onlyMissing && $latest->title !== null) ? $latest->title : ($suggestion->title ?? $latest->title),
            'caption' => ($onlyMissing && $latest->caption !== null) ? $latest->caption : ($suggestion->caption ?? $latest->caption),
            'tags' => ($onlyMissing && $latest->tags !== []) ? $latest->tags : ($suggestion->tags !== [] ? $suggestion->tags : $latest->tags),
            'focalPoint' => $latest->focalPoint,
        ]);

        if ($merged->toArray() !== $latest->toArray()) {
            $this->metadataStorage->save($canonical, $merged);
        }

        return $suggestion;
    }

    /**
     * @return array{string, VolumeConfig}
     */
    private function resolveAndValidateEnrichmentTarget(
        ProfileConfig $profile,
        string $path,
        ?string $volumeName,
        bool $skipVoter,
        ?VolumeConfig $resolvedVolume,
    ): array {
        if (!$this->isAvailableForProfile($profile) || $this->enricher === null) {
            throw new FileManagerException('AI enrichment is disabled or no AI enricher is configured.', 'errors.ai_unavailable');
        }

        $cleanPath = $this->pathNormalizer->normalize($path);
        if ($cleanPath === '') {
            throw new FileManagerException('File not found.', 'errors.file_not_found');
        }

        $this->fileSecurityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->fileSecurityGuard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));

        $volume = $resolvedVolume ?? $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        if (!$skipVoter) {
            $this->assertEnrichGranted($profile, $cleanPath, $volume->name);
        }

        if ($volume->private && ($profile->ai['block_private_volumes'] ?? true) === true) {
            throw new AccessDeniedException('AI enrichment is blocked for private storage volumes by profile security policy.', 'errors.ai_private_blocked');
        }

        return [$cleanPath, $volume];
    }

    private function runEnricherOnFile(
        FilesystemOperator $filesystem,
        ProfileConfig $profile,
        string $cleanPath,
        ?string $localeOverride,
        ?int $knownSize = null,
        ?string $localTempPath = null,
    ): AssetEnrichmentResult {
        if ($this->enricher === null) {
            throw new FileManagerException('AI enrichment is not supported.', 'errors.ai_unsupported_type');
        }

        // Pre-check extension-mapped candidate MIMEs before streaming up to 20 MB from cloud/disk storage.
        $filename = PathNormalizer::basenameUtf8($cleanPath);
        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext !== '') {
            $candidateMimes = MimeTypes::getDefault()->getMimeTypes($ext);
            if ($candidateMimes !== []) {
                $anySupported = false;
                foreach ($candidateMimes as $candMime) {
                    if ($this->enricher->supports($candMime)) {
                        $anySupported = true;
                        break;
                    }
                }
                if (!$anySupported) {
                    throw new FileManagerException(sprintf('AI enrichment is not supported for MIME type "%s".', $candidateMimes[0]), 'errors.ai_unsupported_type');
                }
            }
        }

        $size = $knownSize ?? $filesystem->fileSize($cleanPath);
        if ($size <= 0 || $size > self::MAX_SOURCE_BYTES) {
            throw new FileManagerException('File size exceeds safe AI processing limits.', 'errors.ai_file_too_large');
        }

        $tempFile = PrivateTempDirectory::createTempFile('liveux_fm_ai_');
        if ($tempFile === false) {
            throw new FileManagerException('Unable to allocate temporary file.', 'errors.temp_file_failed');
        }

        try {
            $copiedFromLocal = $localTempPath !== null
                && is_file($localTempPath)
                && is_readable($localTempPath)
                && @copy($localTempPath, $tempFile);
            if (!$copiedFromLocal) {
                $stream = $filesystem->readStream($cleanPath);
                if (!is_resource($stream)) {
                    throw new FileManagerException('Unable to read file stream.', 'errors.upload_stream_unreadable');
                }
                $out = fopen($tempFile, 'wb');
                if ($out === false) {
                    fclose($stream);
                    throw new FileManagerException('Unable to allocate temporary file.', 'errors.temp_file_failed');
                }
                try {
                    $copied = stream_copy_to_stream($stream, $out, self::MAX_SOURCE_BYTES + 1);
                } finally {
                    fclose($stream);
                    fclose($out);
                }
                if ($copied === false) {
                    throw new FileManagerException('Unable to read file stream.', 'errors.upload_stream_unreadable');
                }
            }

            clearstatcache(true, $tempFile);
            $actualTempSize = @filesize($tempFile);
            if (!is_int($actualTempSize) || $actualTempSize <= 0 || $actualTempSize > self::MAX_SOURCE_BYTES) {
                throw new FileManagerException('File size exceeds safe AI processing limits.', 'errors.ai_file_too_large');
            }

            $mime = $this->detectMime($tempFile, $filename);

            if (!$this->enricher->supports($mime)) {
                throw new FileManagerException(sprintf('AI enrichment is not supported for MIME type "%s".', $mime), 'errors.ai_unsupported_type');
            }

            [$preparedPath, $preparedMime] = $this->downscaleTempImageIfNeeded($tempFile, $filename, $mime, $profile);
            $locale = $this->resolveLocale($profile, $localeOverride);
            $context = [
                'filename' => $filename,
                'profile' => $profile->name,
                'model' => is_string($profile->ai['model'] ?? null) ? $profile->ai['model'] : null,
                'max_tags' => max(1, min(20, (int) ($profile->ai['max_tags'] ?? 6))),
            ];

            return $this->enricher->enrich($preparedPath, $preparedMime, $locale, $context);
        } finally {
            @unlink($tempFile);
        }
    }

    /**
     * Downscales large raster images in-place on the temporary copy before sending to a Vision LLM,
     * drastically reducing bandwidth and token cost while degrading gracefully without GD/Imagick.
     *
     * @return array{0: string, 1: string}
     */
    private function downscaleTempImageIfNeeded(
        string $tempFile,
        string $filename,
        string $mime,
        ProfileConfig $profile,
    ): array {
        if (!str_starts_with($mime, 'image/') || $mime === 'image/svg+xml') {
            return [$tempFile, $mime];
        }

        $maxDim = max(256, min(2048, (int) ($profile->ai['max_image_dimension'] ?? 1024)));
        $tempProfile = $profile->withImageOptimization([
            'enabled' => true,
            'auto_orient' => true,
            'strip_exif' => true,
            'max_width' => $maxDim,
            'max_height' => $maxDim,
            'convert_to_webp' => false,
            'quality' => 80,
        ]);

        try {
            $opt = $this->imageOptimizer->optimizeIfEnabled($tempFile, $filename, $mime, $tempProfile);

            return [$opt['path'], $opt['mime']];
        } catch (Throwable) {
            return [$tempFile, $mime];
        }
    }

    private function detectMime(string $tempFile, string $filename): string
    {
        $mimeTypes = MimeTypes::getDefault();
        $guessed = $mimeTypes->guessMimeType($tempFile);
        if ($guessed !== null && $guessed !== '') {
            return strtolower($guessed);
        }

        $ext = PathNormalizer::extensionUtf8($filename);

        return strtolower($mimeTypes->getMimeTypes($ext)[0] ?? 'application/octet-stream');
    }

    private function resolveLocale(ProfileConfig $profile, ?string $localeOverride): string
    {
        foreach ([$localeOverride, $profile->ai['locale'] ?? null, $profile->locale] as $candidate) {
            if (is_string($candidate) && MessageTranslator::isValidLocaleString($candidate)) {
                return trim($candidate);
            }
        }

        return 'en';
    }

    private function assertEnrichGranted(ProfileConfig $profile, string $cleanPath, ?string $volumeName): void
    {
        if (!$profile->isMetadataEnabled()) {
            throw new AccessDeniedException('Metadata editing is disabled for this profile.', 'errors.access_denied');
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volumeName);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::AI_ENRICH, $cleanPath, $volumeName);
        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::EDIT_METADATA, $cleanPath, $volumeName);
    }
}
