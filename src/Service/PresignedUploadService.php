<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use DateTimeZone;
use finfo;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\ByteSizeParser;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Generates short-lived AWS SigV4 presigned PutObject (single-shot) and Multipart UploadPart URLs
 * for direct browser-to-S3/R2/B2/MinIO uploads, and cryptographically verifies completion/abort
 * via user-bound HMAC-SHA256 tokens.
 */
final readonly class PresignedUploadService
{
    /** AWS S3 / Cloudflare R2 / Backblaze B2 single-PUT hard ceiling (5 GiB). */
    public const int MAX_SINGLE_PUT_BYTES = 5368709120;

    /** AWS S3 / Cloudflare R2 / Backblaze B2 minimum multipart part size (5 MiB). */
    public const int MIN_MULTIPART_PART_BYTES = 5242880;

    /** AWS S3 / Cloudflare R2 / Backblaze B2 maximum multipart part count. */
    public const int MAX_MULTIPART_PARTS = 10000;

    /** Single-request presigned URL batch cap to keep PHP signing & JSON payloads fast and bounded. */
    private const int MAX_PRESIGNED_PARTS = 1000;

    /** Maximum total file size representable within MAX_PRESIGNED_PARTS x 5 GiB parts (5 TiB). */
    private const int MAX_PRESIGNED_MULTIPART_BYTES = self::MAX_SINGLE_PUT_BYTES * self::MAX_PRESIGNED_PARTS;

    private const int MIN_TTL_SECONDS = 60;
    private const int MAX_TTL_SECONDS = 3600;
    private const int DEFAULT_TTL_SECONDS = 900;
    private const int DEFAULT_MULTIPART_THRESHOLD = 20971520; // 20 MiB
    private const int DEFAULT_PART_SIZE = 10485760;           // 10 MiB

    /** Clock-skew tolerance (seconds) between app server and S3 object LastModified timestamps. */
    private const int CLOCK_SKEW_LEEWAY_SECONDS = 5;

    /** Per-shard cap of consumed completion-token IDs kept in the local file fallback store. */
    private const int MAX_CONSUMED_IDS_PER_SHARD = 5000;

    /**
     * @param callable(VolumeConfig, string, int, string): array{url: string, headers: array<string, string>}|null $presigner
     * @param CacheItemPoolInterface|null                                                                          $replayCache Shared PSR-6 pool recording consumed completion-token IDs (falls back to a flock-guarded private temp file)
     */
    public function __construct(
        private VolumeRegistry $volumeRegistry,
        private FlysystemStorageFactory $storageFactory,
        private PathNormalizer $pathNormalizer,
        private FilenameNormalizer $filenameNormalizer,
        private EventDispatcherInterface $eventDispatcher,
        private FileSecurityGuard $securityGuard = new FileSecurityGuard(),
        private FileManagerAuthorizer $authorizer = new FileManagerAuthorizer(),
        private ?StorageQuotaChecker $quotaChecker = null,
        private DynamicPathResolver $pathResolver = new DynamicPathResolver(),
        private string $signingSecret = '',
        private mixed $presigner = null,
        private ?AssetUsageGuardService $usageGuard = null,
        private ?CacheItemPoolInterface $replayCache = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Validates permissions, filename, MIME, size, quota, and overwrite policy, then returns either
     * a single-shot presigned PUT URL or an S3 Multipart upload plan (CreateMultipartUpload + per-part URLs).
     *
     * @return array{
     *     mode: string,
     *     uploadUrl?: string,
     *     method: string,
     *     headers: array<string, string>,
     *     uploadId?: string,
     *     partSize?: int,
     *     totalParts?: int,
     *     parts?: list<array{partNumber: int, uploadUrl: string, size: int}>,
     *     path: string,
     *     name: string,
     *     volume: string,
     *     size: int,
     *     mime: string,
     *     expiresAt: int,
     *     completionToken: string
     * }
     */
    public function initiate(
        ProfileConfig $profile,
        string $targetDirectory,
        string $filename,
        int $fileSize,
        ?string $clientMime = null,
        ?string $volumeName = null,
    ): array {
        $this->assertDirectUploadEnabled($profile);

        $requestDate = new DateTimeImmutable();
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $requestDate);
        if ($volume->driver !== 'AwsS3') {
            throw new FileManagerException(sprintf('Presigned direct uploads are only supported on AwsS3 volumes (got "%s").', $volume->driver), 'errors.direct_upload_unsupported');
        }

        $baseDir = $this->pathNormalizer->normalize($targetDirectory);
        $this->securityGuard->assertSafeDirectoryPath($baseDir, $profile);
        $this->assertUploadAuthorized($profile, $baseDir, $volume->name);
        $cleanDir = $this->resolveTargetDirectory($profile, $baseDir, $requestDate);
        if ($cleanDir !== $baseDir) {
            $this->securityGuard->assertSafeDirectoryPath($cleanDir, $profile);
            $this->assertUploadAuthorized($profile, $cleanDir, $volume->name);
        }

        $maxBytes = $this->resolveMaxSizeBytes($profile, $volume);
        if ($fileSize <= 0) {
            throw new UploadValidationException('File size must be greater than zero.', 'errors.upload_failed');
        }
        $displayName = PathNormalizer::basenameUtf8(str_replace('\\', '/', $filename));
        if ($fileSize > $maxBytes) {
            $limitLabel = $this->formatBytes($maxBytes);

            throw new UploadValidationException(sprintf('File exceeds direct upload size limit (%s).', $limitLabel), 'errors.file_too_large', ['%name%' => $displayName, '%actual%' => $this->formatBytes($fileSize), '%max%' => $limitLabel]);
        }

        $multipartEnabled = $this->isMultipartEnabled($profile);
        $hasCustomPresigner = is_callable($this->presigner);
        if ((!$multipartEnabled || $hasCustomPresigner) && $fileSize > self::MAX_SINGLE_PUT_BYTES) {
            $limitLabel = $this->formatBytes(self::MAX_SINGLE_PUT_BYTES);

            throw new UploadValidationException(sprintf('Single-part direct upload cannot exceed %s.', $limitLabel), 'errors.file_too_large', ['%name%' => $displayName, '%actual%' => $this->formatBytes($fileSize), '%max%' => $limitLabel]);
        }
        if ($multipartEnabled && $fileSize > self::MAX_PRESIGNED_MULTIPART_BYTES) {
            $limitLabel = $this->formatBytes(self::MAX_PRESIGNED_MULTIPART_BYTES);

            throw new UploadValidationException(sprintf('Multipart direct upload cannot exceed %s.', $limitLabel), 'errors.file_too_large', ['%name%' => $displayName, '%actual%' => $this->formatBytes($fileSize), '%max%' => $limitLabel]);
        }

        $folderName = $cleanDir !== '' ? PathNormalizer::basenameUtf8($cleanDir) : '';
        $safeFilename = $this->prepareSafeFilename($profile, $filename, $folderName, $requestDate);
        $resolvedMime = $this->resolveAndValidateMime($profile, $safeFilename, $clientMime);
        $this->assertDirectUploadCompatibleWithProfilePolicies($profile, $resolvedMime);

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $requestDate);
        $this->assertSubfolderCreationAllowed($profile, $volume, $filesystem, $baseDir);
        $this->assertNoAncestorFileCollision($profile, $volume, $filesystem, $cleanDir);

        $ttl = $this->resolveTtlSeconds($profile);
        $resolvedTarget = $this->resolveUniqueTargetPath($profile, $volume, $filesystem, $cleanDir, $safeFilename, $ttl);
        $relativePath = $resolvedTarget['path'];
        $reservedPath = $resolvedTarget['reserved'] ? $relativePath : null;

        try {
            $relativePath = $this->pathNormalizer->normalize($relativePath);
            $this->securityGuard->assertAccessiblePath($relativePath, $profile);
            $this->assertUploadAuthorized($profile, $relativePath, $volume->name);

            if ($resolvedTarget['overwritesExisting']) {
                if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $relativePath, $volume->name)) {
                    throw new AccessDeniedException('Overwrite permission denied.', 'errors.access_denied');
                }
                $this->usageGuard?->assertAllowed($profile, $volume, $relativePath, false, 'overwrite');
            }

            if ($this->quotaChecker !== null) {
                $netDelta = max(0, $fileSize - $resolvedTarget['existingSize']);
                $this->quotaChecker->assertHasQuota($profile, $volume->name, $netDelta);
            }

            $expiresAt = $requestDate->getTimestamp() + $ttl;
            $userScope = $this->resolveCurrentUserScope($profile);

            $multipartThreshold = $this->resolveMultipartThresholdBytes($profile);
            $partSize = $this->resolveEffectivePartSize($profile, $fileSize);
            $useMultipart = $multipartEnabled && !is_callable($this->presigner) && ($fileSize >= $multipartThreshold || $fileSize > self::MAX_SINGLE_PUT_BYTES) && $fileSize > $partSize;

            if ($useMultipart) {
                return $this->initiateMultipart($profile, $volume, $relativePath, $fileSize, $resolvedMime, $partSize, $ttl, $expiresAt, $userScope, $resolvedTarget['overwritesExisting'], $baseDir, $resolvedTarget['existingEtag'], $resolvedTarget['existedBefore'], $requestDate);
            }

            $presigned = $this->generatePresignedPut($volume, $relativePath, $fileSize, $resolvedMime, $ttl, !$resolvedTarget['overwritesExisting']);
            $completionToken = $this->signCompletionToken($this->buildCompletionClaims(
                'single',
                '',
                $profile,
                $volume,
                $userScope,
                $relativePath,
                $fileSize,
                $resolvedMime,
                $expiresAt,
                $resolvedTarget['overwritesExisting'],
                0,
                $baseDir,
                $resolvedTarget['existingEtag'],
                $resolvedTarget['existedBefore'],
                $requestDate,
            ));

            return [
                'mode' => 'single',
                'uploadUrl' => $presigned['url'],
                'method' => 'PUT',
                'headers' => $presigned['headers'],
                'path' => $relativePath,
                'name' => PathNormalizer::basenameUtf8($relativePath),
                'volume' => $volume->name,
                'size' => $fileSize,
                'mime' => $resolvedMime,
                'expiresAt' => $expiresAt,
                'completionToken' => $completionToken,
            ];
        } catch (Throwable $e) {
            if ($reservedPath !== null) {
                $this->releaseInFlightReservation($profile, $volume, $reservedPath);
            }

            throw $e;
        }
    }

    /**
     * Verifies the HMAC completion token, finalizes S3 Multipart upload when applicable, confirms
     * the uploaded object exists on S3 within the authorized size, and dispatches FileUploadedEvent.
     *
     * @param list<array<string, mixed>>|null $parts
     *
     * @return array{completed: bool, path: string, name: string, size: int, mime: string, volume: string, overwritten: bool, issuedAt: int}
     */
    public function complete(
        ProfileConfig $profile,
        string $completionToken,
        ?string $volumeName = null,
        ?array $parts = null,
    ): array {
        $this->assertDirectUploadEnabled($profile);

        $claims = $this->verifyCompletionToken($completionToken, $profile);
        $claimedVolume = $claims['v'];
        if ($volumeName !== null && $volumeName !== '' && $volumeName !== $claimedVolume) {
            throw new AccessDeniedException('Direct upload volume mismatch.', 'errors.access_denied');
        }

        $issuedAtDate = (new DateTimeImmutable('@' . $claims['iat']))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $claimedVolume, $issuedAtDate);
        if ($volume->driver !== 'AwsS3') {
            throw new FileManagerException(sprintf('Presigned direct uploads are only supported on AwsS3 volumes (got "%s").', $volume->driver), 'errors.direct_upload_unsupported');
        }
        if (!hash_equals($claims['px'], $this->resolveVolumePrefix($volume))) {
            throw new AccessDeniedException('Direct upload scope mismatch.', 'errors.access_denied');
        }
        $relativePath = $this->pathNormalizer->normalize($claims['path']);
        $this->securityGuard->assertAccessiblePath($relativePath, $profile);
        $this->assertUploadAuthorized($profile, $relativePath, $volume->name);
        if ($claims['dir'] === '') {
            $this->assertUploadAuthorized($profile, '', $volume->name);
        }

        if ($claims['ow'] === true) {
            if (!$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::DELETE, $relativePath, $volume->name)) {
                throw new AccessDeniedException('Overwrite permission denied.', 'errors.access_denied');
            }
            $this->usageGuard?->assertAllowed($profile, $volume, $relativePath, false, 'overwrite');
        }

        // Single-use completion tokens: claim the token ID atomically so replays (or concurrent duplicate
        // completions) can never re-run size rollback deletes or re-dispatch FileUploadedEvent.
        $claimNonce = $this->claimCompletionTokenId($claims);
        $irreversible = false;
        try {
            $actualSize = $this->finalizeAndVerifyUploadedObject($profile, $volume, $relativePath, $claims, $parts, $irreversible, $issuedAtDate);
        } catch (Throwable $e) {
            if (!$irreversible) {
                $this->releaseCompletionTokenId($claims, $claimNonce);
            }

            throw $e;
        }
        $canonicalKey = $this->pathNormalizer->buildCanonicalKey($volume, $relativePath, $profile->basePath);

        $this->eventDispatcher->dispatch(new FileUploadedEvent(
            profile: $profile,
            volume: $volume,
            path: $relativePath,
            canonicalPath: $canonicalKey,
            size: $actualSize,
            mimeType: $claims['mime'],
        ));

        return [
            'completed' => true,
            'path' => $relativePath,
            'name' => PathNormalizer::basenameUtf8($relativePath),
            'size' => $actualSize,
            'mime' => $claims['mime'],
            'volume' => $volume->name,
            'overwritten' => $claims['existed'] || $claims['ow'],
            'issuedAt' => $claims['iat'],
        ];
    }

    /**
     * Finalizes multipart uploads, verifies the uploaded object's existence and size (only rolling back
     * objects provably written after token issuance) and enforces the post-upload quota.
     *
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag: string, existed: bool} $claims
     * @param list<array<string, mixed>>|null                                                                                                                                                                           $parts
     */
    private function finalizeAndVerifyUploadedObject(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $relativePath,
        array $claims,
        ?array $parts,
        bool &$irreversible = false,
        ?DateTimeImmutable $issuedAtDate = null,
    ): int {
        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $issuedAtDate);
        $maxAllowedSize = $this->resolveMaxSizeBytes($profile, $volume);
        $claimDir = $this->pathNormalizer->normalize($claims['dir']);
        $targetDir = PathNormalizer::dirnameUtf8($relativePath);

        try {
            if ($claims['mode'] === 'multipart') {
                try {
                    $this->assertSubfolderCreationAllowed($profile, $volume, $filesystem, $claimDir);
                    $this->assertNoAncestorFileCollision($profile, $volume, $filesystem, $targetDir);
                    if ($this->directoryExistsSafe($filesystem, $relativePath)) {
                        $basename = PathNormalizer::basenameUtf8($relativePath);

                        throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $basename), 'errors.folder_exists', ['%name%' => $basename]);
                    }
                } catch (FileManagerException $e) {
                    $irreversible = true;
                    $this->abortMultipartUploadBestEffort($volume, $relativePath, $claims['uid']);

                    throw $e;
                }

                if (!$claims['ow']) {
                    $s3Head = $this->storageFactory->headS3Object($volume, $relativePath, $filesystem);
                    $alreadyExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($relativePath);
                    if ($alreadyExists) {
                        $irreversible = true;
                        $this->abortMultipartUploadBestEffort($volume, $relativePath, $claims['uid']);

                        throw new UploadValidationException('Target file already exists and cannot be overwritten.', 'errors.file_exists');
                    }
                }

                $this->finalizeMultipartUpload($volume, $relativePath, $claims['uid'], $parts ?? [], !$claims['ow'], $claims['parts'], $irreversible);
                $irreversible = true;
            }

            $knownLastModified = 0;
            $allowOverwriteRollback = false;
            $actualSize = $this->verifyUploadedObject($profile, $volume, $filesystem, $relativePath, $claims, $maxAllowedSize, $knownLastModified, $irreversible, $allowOverwriteRollback);
            if ($claims['mode'] !== 'multipart') {
                try {
                    $this->assertSingleModeSubfolderCreationAllowed($profile, $volume, $filesystem, $claimDir, $relativePath, $claims['existed']);
                    $this->assertNoAncestorFileCollision($profile, $volume, $filesystem, $targetDir);
                    if ($this->directoryExistsSafe($filesystem, $relativePath)) {
                        $basename = PathNormalizer::basenameUtf8($relativePath);

                        throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $basename), 'errors.folder_exists', ['%name%' => $basename]);
                    }
                } catch (FileManagerException $e) {
                    $irreversible = true;
                    $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], $allowOverwriteRollback);

                    throw $e;
                }
            }
            $irreversible = true;
            $this->enforcePostUploadQuota($profile, $volume, $filesystem, $relativePath, $claims['existed'], $claims['iat'], $knownLastModified, $actualSize, $claims['mime']);
        } finally {
            // Only the token that created the in-flight reservation (`ow === false`) may release it,
            // and keep it alive on retryable failures until retry succeeds, abort() runs, or TTL expires.
            if ($irreversible && !$claims['ow']) {
                $this->releaseInFlightReservation($profile, $volume, $relativePath);
            }
        }

        return $actualSize;
    }

    /**
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag: string, existed: bool} $claims
     */
    private function verifyUploadedObject(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        array $claims,
        int $maxAllowedSize,
        int &$knownLastModified = 0,
        bool &$irreversible = false,
        bool &$allowOverwriteRollback = false,
    ): int {
        $s3Head = $this->storageFactory->headS3Object($volume, $relativePath, $filesystem);
        if ($s3Head !== null) {
            if (!$s3Head['exists']) {
                throw new UploadValidationException('Direct upload object was not found in remote storage.', 'errors.upload_failed');
            }
            $knownLastModified = $s3Head['lastModified'];
            if (!$claims['ow'] && $knownLastModified > 0 && $knownLastModified < ($claims['iat'] - self::CLOCK_SKEW_LEEWAY_SECONDS)) {
                $irreversible = true;

                throw new UploadValidationException('Target file already exists and cannot be overwritten.', 'errors.file_exists');
            }

            $allowOverwriteRollback = $this->shouldAllowOverwriteRollback($claims, $s3Head, $knownLastModified);

            $actualSize = $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $s3Head['size'], $claims['size'], $maxAllowedSize, $claims['iat'], $s3Head['lastModified'], $claims['ow'], $irreversible, $allowOverwriteRollback);
            $this->assertUploadedObjectMimeMatches($profile, $filesystem, $relativePath, $s3Head['mimeType'], $claims['mime'], $claims['iat'], $s3Head['lastModified'], $claims['ow'], true, $irreversible, $allowOverwriteRollback);
            $this->assertUploadedObjectContentSafe($profile, $volume, $filesystem, $relativePath, $claims, $s3Head['lastModified'], $irreversible, $allowOverwriteRollback);

            return $actualSize;
        }

        if (!$filesystem->fileExists($relativePath)) {
            throw new UploadValidationException('Direct upload object was not found in remote storage.', 'errors.upload_failed');
        }
        $knownLastModified = $this->readLastModifiedSafe($filesystem, $relativePath);
        if (!$claims['ow'] && $knownLastModified > 0 && $knownLastModified < ($claims['iat'] - self::CLOCK_SKEW_LEEWAY_SECONDS)) {
            $irreversible = true;

            throw new UploadValidationException('Target file already exists and cannot be overwritten.', 'errors.file_exists');
        }

        $allowOverwriteRollback = $this->shouldAllowOverwriteRollback($claims, null, $knownLastModified);

        $actualSize = $this->verifyUploadedObjectSize($filesystem, $relativePath, $claims['size'], $maxAllowedSize, $claims['iat'], $claims['ow'], $irreversible, $allowOverwriteRollback);
        $detectedMime = $this->readMimeTypeSafe($filesystem, $relativePath);
        if ($detectedMime !== '') {
            $this->assertUploadedObjectMimeMatches($profile, $filesystem, $relativePath, $detectedMime, $claims['mime'], $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], false, $irreversible, $allowOverwriteRollback);
        }
        $this->assertUploadedObjectContentSafe($profile, $volume, $filesystem, $relativePath, $claims, $knownLastModified, $irreversible, $allowOverwriteRollback);

        return $actualSize;
    }

    /**
     * Aborts an in-progress S3 Multipart upload so no orphaned parts remain billed in cloud storage.
     */
    public function abort(
        ProfileConfig $profile,
        string $completionToken,
        ?string $volumeName = null,
    ): void {
        $this->assertDirectUploadEnabled($profile);

        $claims = $this->verifyCompletionToken($completionToken, $profile);
        $claimedVolume = $claims['v'];
        if ($volumeName !== null && $volumeName !== '' && $volumeName !== $claimedVolume) {
            throw new AccessDeniedException('Direct upload volume mismatch.', 'errors.access_denied');
        }

        $issuedAtDate = (new DateTimeImmutable('@' . $claims['iat']))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $claimedVolume, $issuedAtDate);
        if ($volume->driver !== 'AwsS3') {
            throw new FileManagerException(sprintf('Presigned direct uploads are only supported on AwsS3 volumes (got "%s").', $volume->driver), 'errors.direct_upload_unsupported');
        }
        if (!hash_equals($claims['px'], $this->resolveVolumePrefix($volume))) {
            throw new AccessDeniedException('Direct upload scope mismatch.', 'errors.access_denied');
        }
        $relativePath = $this->pathNormalizer->normalize($claims['path']);
        $this->securityGuard->assertAccessiblePath($relativePath, $profile);
        $this->assertUploadAuthorized($profile, $relativePath, $volume->name);
        if ($claims['dir'] === '') {
            $this->assertUploadAuthorized($profile, '', $volume->name);
        }
        $this->claimCompletionTokenId($claims);
        if (!$claims['ow']) {
            $this->releaseInFlightReservation($profile, $volume, $relativePath);
        }

        if ($claims['mode'] !== 'multipart' || $claims['uid'] === '') {
            return;
        }

        $this->abortMultipartUploadBestEffort($volume, $relativePath, $claims['uid']);
    }

    private function abortMultipartUploadBestEffort(VolumeConfig $volume, string $relativePath, string $uploadId): void
    {
        if ($uploadId === '') {
            return;
        }

        try {
            $ctx = $this->storageFactory->createS3PresignContext($volume);
            $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $relativePath : $relativePath;
            $ctx['client']->abortMultipartUpload([
                'Bucket' => $ctx['bucket'],
                'Key' => $objectKey,
                'UploadId' => $uploadId,
            ]);
        } catch (Throwable) {
            // Best-effort abort: upload may already be aborted or expired.
        }
    }

    public function isEnabled(ProfileConfig $profile): bool
    {
        return ($profile->directUpload['enabled'] ?? false) === true;
    }

    public function isMultipartEnabled(ProfileConfig $profile): bool
    {
        return ($profile->directUpload['multipart_enabled'] ?? true) === true;
    }

    public function resolveMinSizeBytes(ProfileConfig $profile): int
    {
        $raw = $profile->directUpload['min_size'] ?? '5M';

        return max(0, ByteSizeParser::parse(is_string($raw) ? $raw : (string) $raw));
    }

    public function resolveMaxSizeBytes(ProfileConfig $profile, ?VolumeConfig $volume = null): int
    {
        if ($volume !== null && $volume->uploadMaxSize !== null && trim($volume->uploadMaxSize) !== '') {
            $volumeParsed = ByteSizeParser::parse($volume->uploadMaxSize);
            if ($volumeParsed > 0) {
                return $volumeParsed;
            }
        }

        $raw = $profile->directUpload['max_size'] ?? '5G';
        $parsed = ByteSizeParser::parse(is_string($raw) ? $raw : (string) $raw);

        return $parsed > 0 ? $parsed : self::MAX_SINGLE_PUT_BYTES;
    }

    public function resolveMultipartThresholdBytes(ProfileConfig $profile): int
    {
        $raw = $profile->directUpload['multipart_threshold'] ?? '20M';
        $parsed = ByteSizeParser::parse(is_string($raw) ? $raw : (string) $raw);

        return max(self::MIN_MULTIPART_PART_BYTES, $parsed > 0 ? $parsed : self::DEFAULT_MULTIPART_THRESHOLD);
    }

    public function resolveEffectivePartSize(ProfileConfig $profile, int $fileSize): int
    {
        $raw = $profile->directUpload['part_size'] ?? '10M';
        $parsed = ByteSizeParser::parse(is_string($raw) ? $raw : (string) $raw);
        $partSize = max(self::MIN_MULTIPART_PART_BYTES, min(self::MAX_SINGLE_PUT_BYTES, $parsed > 0 ? $parsed : self::DEFAULT_PART_SIZE));

        if ($fileSize > 0 && (int) ceil($fileSize / $partSize) > self::MAX_PRESIGNED_PARTS) {
            $partSize = min(self::MAX_SINGLE_PUT_BYTES, (int) ceil($fileSize / self::MAX_PRESIGNED_PARTS));
        }

        return min(self::MAX_SINGLE_PUT_BYTES, $partSize);
    }

    public function isFallbackToServerEnabled(ProfileConfig $profile): bool
    {
        return ($profile->directUpload['fallback_to_server'] ?? true) === true;
    }

    /**
     * @return array{
     *     mode: string,
     *     method: string,
     *     headers: array<string, string>,
     *     uploadId: string,
     *     partSize: int,
     *     totalParts: int,
     *     parts: list<array{partNumber: int, uploadUrl: string, size: int}>,
     *     path: string,
     *     name: string,
     *     volume: string,
     *     size: int,
     *     mime: string,
     *     expiresAt: int,
     *     completionToken: string
     * }
     */
    private function initiateMultipart(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $relativePath,
        int $fileSize,
        string $resolvedMime,
        int $partSize,
        int $ttlSeconds,
        int $expiresAt,
        string $userScope,
        bool $overwritesExisting = false,
        string $baseDir = '',
        string $existingEtag = '',
        bool $existedBefore = false,
        ?DateTimeImmutable $requestDate = null,
    ): array {
        $ctx = $this->storageFactory->createS3PresignContext($volume);
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $relativePath : $relativePath;

        $createParams = [
            'Bucket' => $ctx['bucket'],
            'Key' => $objectKey,
            'ContentType' => $resolvedMime,
        ];
        if ($ctx['acl'] !== null) {
            $createParams['ACL'] = $ctx['acl'];
        }

        $created = $ctx['client']->createMultipartUpload($createParams);
        $uploadId = is_string($created['UploadId'] ?? null) ? $created['UploadId'] : '';
        if ($uploadId === '') {
            throw new FileManagerException('Unable to initialize S3 multipart upload.', 'errors.upload_failed');
        }

        $totalParts = (int) ceil($fileSize / $partSize);
        $parts = [];
        try {
            for ($partNumber = 1; $partNumber <= $totalParts; ++$partNumber) {
                $offset = ($partNumber - 1) * $partSize;
                $thisPartSize = min($partSize, $fileSize - $offset);
                $cmd = $ctx['client']->getCommand('UploadPart', [
                    'Bucket' => $ctx['bucket'],
                    'Key' => $objectKey,
                    'UploadId' => $uploadId,
                    'PartNumber' => $partNumber,
                    'ContentLength' => $thisPartSize,
                ]);
                $req = $ctx['client']->createPresignedRequest($cmd, '+' . $ttlSeconds . ' seconds');
                $parts[] = [
                    'partNumber' => $partNumber,
                    'uploadUrl' => (string) $req->getUri(),
                    'size' => $thisPartSize,
                ];
            }

            $completionToken = $this->signCompletionToken($this->buildCompletionClaims(
                'multipart',
                $uploadId,
                $profile,
                $volume,
                $userScope,
                $relativePath,
                $fileSize,
                $resolvedMime,
                $expiresAt,
                $overwritesExisting,
                $totalParts,
                $baseDir,
                $existingEtag,
                $existedBefore,
                $requestDate,
            ));
        } catch (Throwable $e) {
            try {
                $ctx['client']->abortMultipartUpload([
                    'Bucket' => $ctx['bucket'],
                    'Key' => $objectKey,
                    'UploadId' => $uploadId,
                ]);
            } catch (Throwable) {
                // Best-effort S3 multipart cleanup on signing error.
            }

            throw $e;
        }

        return [
            'mode' => 'multipart',
            'method' => 'PUT',
            'headers' => [],
            'uploadId' => $uploadId,
            'partSize' => $partSize,
            'totalParts' => $totalParts,
            'parts' => $parts,
            'path' => $relativePath,
            'name' => PathNormalizer::basenameUtf8($relativePath),
            'volume' => $volume->name,
            'size' => $fileSize,
            'mime' => $resolvedMime,
            'expiresAt' => $expiresAt,
            'completionToken' => $completionToken,
        ];
    }

    /**
     * @param list<array<string, mixed>> $rawParts
     */
    private function finalizeMultipartUpload(
        VolumeConfig $volume,
        string $relativePath,
        string $uploadId,
        array $rawParts,
        bool $createOnly = false,
        int $expectedParts = 0,
        bool &$irreversible = false,
    ): void {
        if ($uploadId === '' || $rawParts === []) {
            throw new UploadValidationException('Multipart upload completion requires uploaded part ETags.', 'errors.upload_failed');
        }

        $normalized = [];
        foreach ($rawParts as $part) {
            $num = is_int($part['partNumber'] ?? null)
                ? $part['partNumber']
                : (is_int($part['PartNumber'] ?? null) ? $part['PartNumber'] : 0);
            $rawTag = $part['etag'] ?? ($part['ETag'] ?? null);
            if ($num < 1 || $num > self::MAX_MULTIPART_PARTS || !is_string($rawTag) || trim($rawTag) === '') {
                throw new UploadValidationException('Invalid multipart part number or ETag.', 'errors.upload_failed');
            }
            if (isset($normalized[$num])) {
                throw new UploadValidationException('Duplicate multipart part number.', 'errors.upload_failed');
            }
            $cleanTag = trim($rawTag, " \t\n\r\0\x0B\"");
            if (preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $cleanTag) !== 1) {
                throw new UploadValidationException('Invalid multipart part ETag format.', 'errors.upload_failed');
            }
            $normalized[$num] = [
                'PartNumber' => $num,
                'ETag' => '"' . $cleanTag . '"',
            ];
        }

        ksort($normalized);
        if ($expectedParts < 1 || count($normalized) !== $expectedParts || array_keys($normalized) !== range(1, $expectedParts)) {
            throw new UploadValidationException('Multipart upload parts do not match authorized part count.', 'errors.upload_failed');
        }
        $ctx = $this->storageFactory->createS3PresignContext($volume);
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $relativePath : $relativePath;
        $params = [
            'Bucket' => $ctx['bucket'],
            'Key' => $objectKey,
            'UploadId' => $uploadId,
            'MultipartUpload' => [
                'Parts' => array_values($normalized),
            ],
        ];
        if ($createOnly && $this->isConditionalPutEnabled($volume)) {
            $params['IfNoneMatch'] = '*';
        }

        try {
            $ctx['client']->completeMultipartUpload($params);
        } catch (Throwable $e) {
            if ($createOnly && $this->isS3PreconditionFailed($e)) {
                $irreversible = true;
                $this->abortMultipartUploadBestEffort($volume, $relativePath, $uploadId);

                throw new UploadValidationException('Target file already exists and cannot be overwritten.', 'errors.file_exists');
            }

            throw $e;
        }
    }

    private function isS3PreconditionFailed(Throwable $e): bool
    {
        if (is_callable([$e, 'getStatusCode']) && $e->getStatusCode() === 412) {
            return true;
        }

        return is_callable([$e, 'getAwsErrorCode']) && $e->getAwsErrorCode() === 'PreconditionFailed';
    }

    private function assertSubfolderCreationAllowed(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $baseDir,
    ): void {
        if ($baseDir === '') {
            return;
        }

        if (
            $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volume->name)
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $baseDir, $volume->name)
        ) {
            return;
        }

        if ($filesystem->directoryExists($baseDir)) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($baseDir);
        $existingAncestor = $immediateParent;
        while ($existingAncestor !== '' && !$filesystem->directoryExists($existingAncestor)) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volume->name);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volume->name);
        }
    }

    private function assertSingleModeSubfolderCreationAllowed(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $baseDir,
        string $uploadedRelativePath,
        bool $existedBefore,
    ): void {
        if ($baseDir === '' || $existedBefore) {
            return;
        }

        if (
            $this->authorizer->isGranted($profile, FileManagerPermissions::CREATE_FOLDER, '', $volume->name)
            && $this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $baseDir, $volume->name)
        ) {
            return;
        }

        if ($this->directoryExistsExcludingUploadedFile($volume, $filesystem, $baseDir, $uploadedRelativePath)) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($baseDir);
        $existingAncestor = $immediateParent;
        while (
            $existingAncestor !== ''
            && !$this->directoryExistsExcludingUploadedFile($volume, $filesystem, $existingAncestor, $uploadedRelativePath)
        ) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volume->name);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volume->name);
        }
    }

    private function directoryExistsExcludingUploadedFile(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $dirPath,
        string $uploadedRelativePath,
    ): bool {
        if ($dirPath === '') {
            return true;
        }

        $markerHead = $this->storageFactory->headS3Object($volume, $dirPath . '/', $filesystem);
        if ($markerHead !== null && $markerHead['exists']) {
            return true;
        }

        foreach ($filesystem->listContents($dirPath, true) as $entry) {
            $entryPath = ltrim($entry->path(), '/');
            if ($entryPath === '' || $entryPath === $uploadedRelativePath) {
                continue;
            }
            if ($entry->isDir() && str_starts_with($uploadedRelativePath, $entryPath . '/')) {
                $subMarkerHead = $this->storageFactory->headS3Object($volume, $entryPath . '/', $filesystem);
                if ($subMarkerHead !== null && $subMarkerHead['exists']) {
                    return true;
                }

                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * Prevents creating S3 object keys beneath an existing file key (e.g. uploading into "docs/report.pdf").
     */
    private function assertNoAncestorFileCollision(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $dirPath,
    ): void {
        if ($dirPath === '') {
            return;
        }

        $prefixes = [];
        $acc = '';
        foreach (explode('/', $dirPath) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : $acc . '/' . $seg;
            $prefixes[] = $acc;
        }
        if ($prefixes === []) {
            return;
        }

        $prefetchedHeads = (count($prefixes) >= 2 && $this->storageFactory->canRunS3CommandPool($volume, $filesystem))
            ? $this->storageFactory->batchHeadS3Objects($volume, $prefixes, $filesystem, 6)
            : [];

        foreach ($prefixes as $ancPrefix) {
            if (isset($prefetchedHeads[$ancPrefix])) {
                $isFile = $prefetchedHeads[$ancPrefix]['exists'];
            } elseif (count($prefixes) === 1) {
                $head = $this->storageFactory->headS3Object($volume, $ancPrefix, $filesystem);
                $isFile = $head !== null ? $head['exists'] : $this->fileExistsSafe($filesystem, $ancPrefix);
            } else {
                $isFile = $this->fileExistsSafe($filesystem, $ancPrefix);
            }

            if (
                $isFile
                || (
                    !$volume->isLocalFilesystem()
                    && CloudPathReservationStore::isFileReserved(
                        $this->pathNormalizer->buildCanonicalKey($volume, PathNormalizer::dirnameUtf8($ancPrefix), $profile->basePath),
                        $ancPrefix,
                    )
                )
            ) {
                $basename = PathNormalizer::basenameUtf8($ancPrefix);

                throw new FileManagerException(sprintf('Target "%s" already exists.', $basename), 'errors.target_exists', ['%name%' => $basename]);
            }
        }
    }

    private function fileExistsSafe(FilesystemOperator $filesystem, string $path): bool
    {
        try {
            return $filesystem->fileExists($path);
        } catch (Throwable) {
            return false;
        }
    }

    private function assertDirectUploadEnabled(ProfileConfig $profile): void
    {
        if (!$this->isEnabled($profile)) {
            throw new FileManagerException('Direct-to-S3 uploads are disabled for this profile.', 'errors.direct_upload_disabled');
        }
    }

    private function assertUploadAuthorized(ProfileConfig $profile, string $path, string $volumeName): void
    {
        if (
            !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $path, $volumeName)
            || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $path, $volumeName)
        ) {
            throw new AccessDeniedException('Upload permission denied.', 'errors.access_denied');
        }
    }

    private function resolveTargetDirectory(ProfileConfig $profile, string $targetDirectory, ?DateTimeImmutable $requestDate = null): string
    {
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        if ($profile->uploadSubfolder !== null && trim($profile->uploadSubfolder) !== '') {
            $sub = $this->pathNormalizer->normalize($this->pathResolver->resolve($profile->uploadSubfolder, $requestDate));
            if ($sub !== '') {
                $cleanDir = $this->pathNormalizer->join($cleanDir, $sub);
            }
        }

        return $cleanDir;
    }

    private function prepareSafeFilename(ProfileConfig $profile, string $filename, string $folderName = '', ?DateTimeImmutable $requestDate = null): string
    {
        $rawBase = PathNormalizer::basenameUtf8(str_replace('\\', '/', $filename));
        $this->securityGuard->assertSafeFilename($rawBase, strictOsChars: false);

        $normalized = $this->filenameNormalizer->normalizeForUpload($rawBase, $profile, $folderName, $requestDate);
        $this->securityGuard->assertSafeFilename($normalized);

        $ext = PathNormalizer::extensionUtf8($normalized);
        if ($ext === 'svg' || FileSecurityGuard::isSvgFilename($normalized)) {
            throw new UploadValidationException('SVG files must be uploaded through the server sanitizer rather than direct S3 upload.', 'errors.direct_upload_unsupported');
        }

        return $normalized;
    }

    private function resolveAndValidateMime(ProfileConfig $profile, string $filename, ?string $clientMime): string
    {
        $ext = PathNormalizer::extensionUtf8($filename);
        if ($ext === '') {
            $ext = FileSecurityGuard::isSvgFilename($filename)
                ? 'svg'
                : FileSecurityGuard::resolveLeadingDotExtension($filename);
        }
        $guessed = $ext !== '' ? MimeTypes::getDefault()->getMimeTypes($ext) : [];
        $fallback = $this->pickDefaultMimeForExtension($guessed, $profile);
        $candidate = is_string($clientMime) && trim($clientMime) !== ''
            ? strtolower(trim(explode(';', $clientMime)[0]))
            : $fallback;

        if (!preg_match('/^[a-z0-9][a-z0-9!#$&^_.+-]{0,63}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,63}$/', $candidate)) {
            $candidate = $fallback;
        }

        if ($candidate === 'image/svg+xml' || $candidate === 'image/svg') {
            throw new UploadValidationException('SVG files require server-side sanitization.', 'errors.direct_upload_unsupported');
        }

        $this->securityGuard->assertMimeMatchesExtension($filename, $candidate);

        if ($this->securityGuard->matchesMimeList($candidate, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('File type "%s" is denied.', $candidate), 'errors.upload_mime_denied', ['%mime%' => $candidate]);
        }
        $this->securityGuard->assertNotDeniedByExtensionFallback($filename, $candidate, $profile);
        if ($profile->uploadAllow !== [] && !$this->securityGuard->matchesMimeList($candidate, $profile->uploadAllow)) {
            throw new UploadValidationException(sprintf('File type "%s" is not allowed.', $candidate), 'errors.upload_mime_not_allowed', ['%mime%' => $candidate]);
        }

        return $candidate;
    }

    private function assertDirectUploadCompatibleWithProfilePolicies(ProfileConfig $profile, string $mime): void
    {
        if ($this->requiresServerSideDeduplication($profile)) {
            throw new UploadValidationException('Strict duplicate detection requires server-side upload processing.', 'errors.direct_upload_unsupported');
        }
        if (str_starts_with($mime, 'image/') && $this->requiresServerSideImagePipeline($profile)) {
            throw new UploadValidationException('Image optimization and dimension constraints require server-side upload processing.', 'errors.direct_upload_unsupported');
        }
    }

    private function requiresServerSideDeduplication(ProfileConfig $profile): bool
    {
        if (($profile->duplicateDetection['enabled'] ?? false) !== true) {
            return false;
        }
        $policy = (string) ($profile->duplicateDetection['policy'] ?? 'warn');

        return $policy === 'reject' || $policy === 'reuse';
    }

    private function requiresServerSideImagePipeline(ProfileConfig $profile): bool
    {
        if (($profile->imageOptimization['enabled'] ?? false) === true) {
            return true;
        }
        $constraints = $profile->imageConstraints;
        if ($constraints === []) {
            return false;
        }
        foreach (['min_width', 'min_height', 'max_width', 'max_height'] as $dimKey) {
            $val = $constraints[$dimKey] ?? null;
            if ((is_int($val) && $val > 0) || (is_numeric($val) && (int) $val > 0)) {
                return true;
            }
        }
        $ratio = $constraints['aspect_ratio'] ?? null;

        return is_string($ratio) && trim($ratio) !== '';
    }

    /**
     * @param array<int|string, string> $guessed
     */
    private function pickDefaultMimeForExtension(array $guessed, ProfileConfig $profile): string
    {
        if ($guessed === []) {
            return 'application/octet-stream';
        }

        if ($profile->uploadAllow !== []) {
            foreach ($guessed as $raw) {
                $clean = strtolower(trim(explode(';', $raw, 2)[0]));
                if ($clean === '' || $this->isBlockedActiveMime($clean) || $this->securityGuard->matchesMimeList($clean, $profile->uploadDeny)) {
                    continue;
                }
                if ($this->securityGuard->matchesMimeList($clean, $profile->uploadAllow)) {
                    return $clean;
                }
            }
        }

        return strtolower(trim(explode(';', $guessed[0], 2)[0]));
    }

    private function isBlockedActiveMime(string $cleanMime): bool
    {
        return $cleanMime === 'image/svg+xml'
            || $cleanMime === 'image/svg'
            || str_ends_with($cleanMime, '+xml')
            || in_array($cleanMime, FileSecurityGuard::BLOCKED_ACTIVE_MIMES, true);
    }

    /**
     * Closes the parallel direct-upload quota TOCTOU gap: if concurrent presigned PUTs push
     * the volume over `storage_quota`, the offending object is removed and the upload is rejected.
     * Runs a single authoritative quota check under the exclusive volume lock so out-of-band
     * concurrent direct-to-S3 uploads can never bypass the configured quota ceiling.
     * When the upload overwrote an existing object, deleting it would destroy both the previous
     * and the new version, so the object is kept and the completion is rejected (and logged) instead.
     */
    private function enforcePostUploadQuota(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        bool $existedBefore = false,
        int $issuedAt = 0,
        int $knownLastModified = 0,
        int $actualSize = 0,
        string $mimeType = 'application/octet-stream',
    ): void {
        if ($this->quotaChecker === null || ByteSizeParser::parse($profile->storageQuota) <= 0) {
            return;
        }

        $quotaException = null;
        $keptCanonical = null;
        $this->quotaChecker->withQuotaLock($profile, $volume->name, function () use ($profile, $volume, $filesystem, $relativePath, $existedBefore, $issuedAt, $knownLastModified, &$quotaException, &$keptCanonical): void {
            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $relativePath, $profile->basePath);
            // Direct-to-S3 uploads land out-of-band concurrently, so always run a single authoritative
            // bucket quota check under the exclusive volume lock to close the parallel TOCTOU window.
            $this->quotaChecker->invalidateQuotaCache($profile, $volume->name, $volume);
            try {
                $this->quotaChecker->assertHasQuota($profile, $volume->name, 0, $volume);
                $this->quotaChecker->markQuotaAdjusted($canonical);
            } catch (UploadValidationException $e) {
                $this->rollbackOverQuotaObject($filesystem, $volume, $relativePath, $existedBefore, $issuedAt, $knownLastModified);
                $this->quotaChecker->invalidateQuotaCache($profile, $volume->name, $volume);
                if ($existedBefore) {
                    $quotaException = $e;
                    $keptCanonical = $canonical;

                    return;
                }

                throw $e;
            }
        }, true, null, $volume);

        if ($quotaException !== null && $keptCanonical !== null) {
            try {
                $this->eventDispatcher->dispatch(new FileUploadedEvent(
                    profile: $profile,
                    volume: $volume,
                    path: $relativePath,
                    canonicalPath: $keptCanonical,
                    size: $actualSize,
                    mimeType: $mimeType,
                ));
            } catch (Throwable) {
                // Best-effort cache/thumbnail invalidation for kept overwritten object.
            }

            throw $quotaException;
        }
    }

    private function rollbackOverQuotaObject(
        FilesystemOperator $filesystem,
        VolumeConfig $volume,
        string $relativePath,
        bool $overwritesExisting,
        int $issuedAt = 0,
        int $knownLastModified = 0,
    ): void {
        if ($overwritesExisting) {
            $this->logger?->warning('Direct upload overwrote an existing object and exceeded the storage quota; object kept to avoid losing both versions.', [
                'volume' => $volume->name,
                'path' => $relativePath,
            ]);

            return;
        }

        $lastModified = $knownLastModified > 0 ? $knownLastModified : $this->readLastModifiedSafe($filesystem, $relativePath);
        if ($issuedAt > 0 && ($lastModified <= 0 || $lastModified < ($issuedAt - self::CLOCK_SKEW_LEEWAY_SECONDS))) {
            return;
        }

        try {
            $filesystem->delete($relativePath);
        } catch (Throwable) {
            // Best-effort rollback of excess cloud object.
        }
    }

    /**
     * @return array{path: string, overwritesExisting: bool, existingSize: int, existingEtag: string, reserved: bool, existedBefore: bool}
     */
    private function resolveUniqueTargetPath(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ): array {
        if ($profile->overwritePolicy === 'rename') {
            return $this->resolveRenameTargetPathLocked($profile, $volume, $filesystem, $cleanDir, $filename, $ttlSeconds);
        }

        if ($profile->overwritePolicy === 'reject') {
            return $this->resolveRejectTargetPathLocked($profile, $volume, $filesystem, $cleanDir, $filename, $ttlSeconds);
        }

        return $this->resolveOverwriteTargetPathLocked($profile, $volume, $filesystem, $cleanDir, $filename, $ttlSeconds);
    }

    /**
     * Resolves an `overwrite_policy: overwrite` target atomically under the directory reservation lock.
     * Reserves brand-new targets so two concurrent `initiate()` calls cannot both mint `ow: false` tokens
     * (bypassing `DELETE` authorization), while treating an already-reserved key as an overwrite candidate
     * so callers WITH `DELETE` permission can still overwrite/retry cleanly.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int, existingEtag: string, reserved: bool, existedBefore: bool}
     */
    private function resolveOverwriteTargetPathLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        int $ttlSeconds,
    ): array {
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now, array $dirLeases = []) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = CloudPathReservationStore::normalizeEntryKey($candidate);
            if (isset($dirLeases[$candidateKey])) {
                throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $filename), 'errors.folder_exists', ['%name%' => $filename]);
            }

            $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
            $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
            $dirExists = !$fileExists && $this->directoryExistsSafe($filesystem, $candidate);

            if ($dirExists) {
                throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $filename), 'errors.folder_exists', ['%name%' => $filename]);
            }

            if ($fileExists) {
                $existingSize = $head !== null ? max(0, $head['size']) : 0;
                if ($head === null) {
                    try {
                        $existingSize = max(0, $filesystem->fileSize($candidate));
                    } catch (Throwable) {
                        $existingSize = 0;
                    }
                }
                $existingEtag = $head !== null ? trim((string) ($head['etag'] ?? '')) : '';

                return ['path' => $candidate, 'overwritesExisting' => true, 'existingSize' => $existingSize, 'existingEtag' => $existingEtag, 'reserved' => false, 'existedBefore' => true];
            }

            if (isset($reserved[$candidateKey])) {
                return ['path' => $candidate, 'overwritesExisting' => true, 'existingSize' => 0, 'existingEtag' => '', 'reserved' => false, 'existedBefore' => false];
            }

            $reserved[$candidateKey] = $now + max(30, $ttlSeconds) + 120;

            return ['path' => $candidate, 'overwritesExisting' => false, 'existingSize' => 0, 'existingEtag' => '', 'reserved' => true, 'existedBefore' => false];
        });
    }

    /**
     * Atomically reserves `$candidate` under `overwrite_policy: reject` so concurrent presigned
     * or server-side uploads cannot both pass existence checks for the same key.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int, existingEtag: string, reserved: bool, existedBefore: bool}
     */
    private function resolveRejectTargetPathLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        int $ttlSeconds,
    ): array {
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now, array $dirLeases = []) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = CloudPathReservationStore::normalizeEntryKey($candidate);
            if (isset($dirLeases[$candidateKey])) {
                throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $filename), 'errors.folder_exists', ['%name%' => $filename]);
            }
            if (isset($reserved[$candidateKey])) {
                throw new UploadValidationException(sprintf('File "%s" already exists.', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }

            $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
            $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
            $dirExists = !$fileExists && $this->directoryExistsSafe($filesystem, $candidate);

            if ($dirExists) {
                throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $filename), 'errors.folder_exists', ['%name%' => $filename]);
            }
            if ($fileExists) {
                throw new UploadValidationException(sprintf('File "%s" already exists.', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
            }

            $reserved[$candidateKey] = $now + max(30, $ttlSeconds) + 120;

            return ['path' => $candidate, 'overwritesExisting' => false, 'existingSize' => 0, 'existingEtag' => '', 'reserved' => true, 'existedBefore' => false];
        });
    }

    /**
     * Resolves a collision-free target path under `overwrite_policy: rename`, guarding against
     * existing files, existing folders, 255-byte UTF-8 filename overflow, and concurrent presigned
     * or server-side uploads targeting the exact same key.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int, existingEtag: string, reserved: bool, existedBefore: bool}
     */
    private function resolveRenameTargetPathLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        int $ttlSeconds,
    ): array {
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now, array $dirLeases = []) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = CloudPathReservationStore::normalizeEntryKey($candidate);

            $isTaken = isset($reserved[$candidateKey]) || isset($dirLeases[$candidateKey]);
            if (!$isTaken) {
                $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
                $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
                $isTaken = $fileExists || $this->directoryExistsSafe($filesystem, $candidate);
            }

            $chosenPath = !$isTaken
                ? $candidate
                : $this->pickNextAvailableRenamePath($filesystem, $cleanDir, $filename, $reserved, $dirLeases);

            $reserved[CloudPathReservationStore::normalizeEntryKey($chosenPath)] = $now + max(30, $ttlSeconds) + 120;

            return ['path' => $chosenPath, 'overwritesExisting' => false, 'existingSize' => 0, 'existingEtag' => '', 'reserved' => true, 'existedBefore' => false];
        });
    }

    /**
     * @param array<string, int>   $reserved  Lowercase relative path => unix expiry
     * @param array<string, mixed> $dirLeases Lowercase relative path => active directory lease
     */
    private function pickNextAvailableRenamePath(
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        array $reserved,
        array $dirLeases = [],
    ): string {
        $dotPos = strrpos($filename, '.');
        $hasExt = $dotPos !== false && $dotPos > 0 && $dotPos < strlen($filename) - 1;
        $ext = $hasExt ? substr($filename, $dotPos + 1) : '';
        $stem = $hasExt ? substr($filename, 0, $dotPos) : $filename;
        $prefix = $cleanDir !== '' ? $cleanDir . '/' : '';

        $skipSequentialFallback = false;
        // Resolve collision-free name in a single S3 ListObjectsV2 call instead of up to 500 sequential HeadObject calls.
        try {
            $existing = [];
            $scanned = 0;
            $listingComplete = true;
            foreach ($filesystem->listContents($cleanDir, false) as $attr) {
                $existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc(PathNormalizer::basenameUtf8($attr->path())))] = true;
                if (++$scanned >= 5000) {
                    $listingComplete = false;
                    break;
                }
            }
            if ($listingComplete) {
                for ($i = 1; $i <= 500; ++$i) {
                    $nextName = $this->buildSuffixedFilename($stem, $ext, (string) $i);
                    $nextPath = $prefix . $nextName;
                    $nextKey = CloudPathReservationStore::normalizeEntryKey($nextPath);
                    if (
                        !isset($existing[PathNormalizer::foldCaseInsensitivePath(UnicodeHelper::toNfc($nextName))])
                        && !isset($reserved[$nextKey])
                        && !isset($dirLeases[$nextKey])
                    ) {
                        return $nextPath;
                    }
                }
                $skipSequentialFallback = true;
            }
        } catch (Throwable) {
            // Fall through to bounded existence checks when directory listing is unavailable.
        }

        if (!$skipSequentialFallback) {
            for ($i = 1; $i <= 16; ++$i) {
                $nextName = $this->buildSuffixedFilename($stem, $ext, (string) $i);
                $nextPath = $prefix . $nextName;
                $nextKey = CloudPathReservationStore::normalizeEntryKey($nextPath);
                if (
                    !isset($reserved[$nextKey])
                    && !isset($dirLeases[$nextKey])
                    && !$filesystem->fileExists($nextPath)
                    && !$this->directoryExistsSafe($filesystem, $nextPath)
                ) {
                    return $nextPath;
                }
            }
        }

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $suffix = bin2hex(random_bytes(4));
            $fallbackPath = $prefix . $this->buildSuffixedFilename($stem, $ext, $suffix);
            $fallbackKey = CloudPathReservationStore::normalizeEntryKey($fallbackPath);
            if (
                !isset($reserved[$fallbackKey])
                && !isset($dirLeases[$fallbackKey])
                && !$filesystem->fileExists($fallbackPath)
                && !$this->directoryExistsSafe($filesystem, $fallbackPath)
            ) {
                return $fallbackPath;
            }
        }

        throw new UploadValidationException('Unable to reserve a unique destination filename. Please retry.', 'errors.upload_failed');
    }

    private function buildSuffixedFilename(string $stem, string $ext, string $suffix): string
    {
        $tail = $ext !== '' ? sprintf('-%s.%s', $suffix, $ext) : sprintf('-%s', $suffix);
        if (strlen($tail) >= 255) {
            throw new UploadValidationException('Filename is too long to rename safely.', 'errors.upload_failed');
        }
        $maxStemBytes = 255 - strlen($tail);
        $safeStem = strlen($stem) > $maxStemBytes
            ? UnicodeHelper::truncateStemBytes($stem, $maxStemBytes)
            : $stem;
        if ($safeStem === '') {
            $safeStem = substr('file', 0, $maxStemBytes);
        }

        return $safeStem . $tail;
    }

    private function directoryExistsSafe(FilesystemOperator $filesystem, string $path): bool
    {
        try {
            return $filesystem->directoryExists($path);
        } catch (Throwable) {
            return false;
        }
    }

    private function releaseInFlightReservation(ProfileConfig $profile, VolumeConfig $volume, string $relativePath): void
    {
        $cleanDir = PathNormalizer::dirnameUtf8($relativePath);
        $canonicalDirKey = $this->pathNormalizer->buildCanonicalKey($volume, $cleanDir, $profile->basePath);
        CloudPathReservationStore::release($canonicalDirKey, $relativePath);
    }

    /**
     * @return array{url: string, headers: array<string, string>}
     */
    private function generatePresignedPut(
        VolumeConfig $volume,
        string $relativePath,
        int $fileSize,
        string $mimeType,
        int $ttlSeconds,
        bool $createOnly = false,
    ): array {
        if (is_callable($this->presigner)) {
            /** @var array{url: string, headers: array<string, string>} $custom */
            $custom = ($this->presigner)($volume, $relativePath, $fileSize, $mimeType);

            return $custom;
        }

        $ctx = $this->storageFactory->createS3PresignContext($volume);
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $relativePath : $relativePath;

        $params = [
            'Bucket' => $ctx['bucket'],
            'Key' => $objectKey,
            'ContentType' => $mimeType,
            'ContentLength' => $fileSize,
        ];
        if ($ctx['acl'] !== null) {
            $params['ACL'] = $ctx['acl'];
        }
        $headers = [
            'Content-Type' => $mimeType,
        ];
        if ($createOnly && $this->isConditionalPutEnabled($volume)) {
            // S3 conditional write: the PUT fails with 412 if another object already exists at this key.
            $params['IfNoneMatch'] = '*';
            $headers['If-None-Match'] = '*';
        }

        $command = $ctx['client']->getCommand('PutObject', $params);
        $request = $ctx['client']->createPresignedRequest($command, '+' . $ttlSeconds . ' seconds');
        $existingLower = array_change_key_case($headers, CASE_LOWER);
        foreach ($request->getHeaders() as $headerName => $headerValues) {
            $lowerName = strtolower($headerName);
            if ($lowerName === 'host' || $lowerName === 'content-length' || isset($existingLower[$lowerName]) || $headerValues === []) {
                continue;
            }
            $headers[$headerName] = implode(', ', $headerValues);
            $existingLower[$lowerName] = true;
        }

        return [
            'url' => (string) $request->getUri(),
            'headers' => $headers,
        ];
    }

    /**
     * Conditional `If-None-Match: *` PutObject is opt-in per volume (`driver_options.conditional_put: true`)
     * because it requires provider support (AWS S3, Cloudflare R2, MinIO) and a bucket CORS policy
     * allowing the `If-None-Match` request header; Backblaze B2 and older gateways may reject it.
     */
    private function isConditionalPutEnabled(VolumeConfig $volume): bool
    {
        return ($volume->driverOptions['conditional_put'] ?? false) === true;
    }

    private function resolveTtlSeconds(ProfileConfig $profile): int
    {
        $raw = $profile->directUpload['expires'] ?? self::DEFAULT_TTL_SECONDS;
        $ttl = is_int($raw) ? $raw : self::DEFAULT_TTL_SECONDS;

        return max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, $ttl));
    }

    private function verifyUploadedObjectSize(
        FilesystemOperator $filesystem,
        string $relativePath,
        int $expectedSize,
        int $maxAllowedSize,
        int $issuedAt,
        bool $overwritesExisting,
        bool &$irreversible = false,
        bool $allowOverwriteRollback = false,
    ): int {
        try {
            $actualSize = $filesystem->fileSize($relativePath);
        } catch (Throwable) {
            throw new UploadValidationException('Unable to verify uploaded object size.', 'errors.upload_failed');
        }

        return $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $actualSize, $expectedSize, $maxAllowedSize, $issuedAt, null, $overwritesExisting, $irreversible, $allowOverwriteRollback);
    }

    /**
     * Rejects size mismatches, rolling back newly created objects (when provably written after
     * token issuance) or newly overwritten objects when proven by multipart commit or changed ETag.
     */
    private function assertUploadedObjectSizeMatches(
        FilesystemOperator $filesystem,
        string $relativePath,
        int $actualSize,
        int $expectedSize,
        int $maxAllowedSize,
        int $issuedAt,
        ?int $knownLastModified,
        bool $overwritesExisting,
        bool &$irreversible = false,
        bool $allowOverwriteRollback = false,
    ): int {
        if ($actualSize > 0 && $actualSize <= $maxAllowedSize && $actualSize === $expectedSize) {
            return $actualSize;
        }

        $irreversible = true;
        $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $issuedAt, $knownLastModified, $overwritesExisting, $allowOverwriteRollback);

        throw new UploadValidationException('Uploaded object size does not match authorized presigned upload.', 'errors.upload_failed');
    }

    private function assertUploadedObjectMimeMatches(
        ProfileConfig $profile,
        FilesystemOperator $filesystem,
        string $relativePath,
        string $rawStoredMime,
        string $expectedMime,
        int $issuedAt,
        ?int $knownLastModified,
        bool $overwritesExisting,
        bool $strictMatch,
        bool &$irreversible = false,
        bool $allowOverwriteRollback = false,
    ): void {
        $storedMime = strtolower(trim(explode(';', $rawStoredMime, 2)[0]));
        $claimedMime = strtolower(trim(explode(';', $expectedMime, 2)[0]));

        if ($storedMime === '') {
            if (!$strictMatch) {
                return;
            }
            $storedMime = 'application/octet-stream';
        }

        $isActiveMime = str_ends_with($storedMime, '+xml')
            || $storedMime === 'image/svg+xml'
            || in_array($storedMime, FileSecurityGuard::BLOCKED_ACTIVE_MIMES, true);

        $isDenied = $isActiveMime
            || ($profile->uploadDeny !== [] && $this->securityGuard->matchesMimeList($storedMime, $profile->uploadDeny));

        $matchesClaim = $storedMime === $claimedMime
            || ($claimedMime === 'application/octet-stream' && $storedMime === 'binary/octet-stream');

        if (!$isDenied && (!$strictMatch || $matchesClaim)) {
            return;
        }

        $irreversible = true;
        $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $issuedAt, $knownLastModified, $overwritesExisting, $allowOverwriteRollback);

        throw new UploadValidationException(sprintf('Uploaded object Content-Type "%s" does not match authorized MIME type.', $storedMime), 'errors.upload_mime_denied', ['%mime%' => $storedMime]);
    }

    /**
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag: string, existed: bool} $claims
     */
    private function assertUploadedObjectContentSafe(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        array $claims,
        int $knownLastModified,
        bool &$irreversible,
        bool $allowOverwriteRollback = false,
    ): void {
        $prefix = $this->readUploadedObjectPrefix($volume, $filesystem, $relativePath);
        if ($prefix === null) {
            $irreversible = true;
            $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], $allowOverwriteRollback);

            throw new UploadValidationException('Unable to inspect uploaded object content.', 'errors.upload_failed');
        }

        $sniffedMime = $this->sniffBufferMime($prefix);
        if (strlen($prefix) === 262_144 && $claims['size'] > 262_144) {
            $refinedMime = $this->refineTruncatedPrefixMime($volume, $filesystem, $relativePath, $claims, $prefix, $sniffedMime);
            if ($refinedMime === null) {
                $irreversible = true;
                $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], $allowOverwriteRollback);

                throw new UploadValidationException('Unable to inspect uploaded object content.', 'errors.upload_failed');
            }
            $sniffedMime = $refinedMime;
        }
        try {
            $this->validateSniffedContentPolicy($profile, $relativePath, $sniffedMime);
        } catch (UploadValidationException $e) {
            $irreversible = true;
            $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], $allowOverwriteRollback);

            throw $e;
        }
    }

    /**
     * Handles legitimate >256 KiB uploads whose magic/structural bytes appear past the 256 KiB prefix window
     * (large ID3v2 cover art in MP3s and >256 KiB JSON files) using strictly bounded follow-up checks.
     *
     * @param array{size: int} $claims
     */
    private function refineTruncatedPrefixMime(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        array $claims,
        string $prefix,
        string $sniffedMime,
    ): ?string {
        $ext = PathNormalizer::extensionUtf8($relativePath);

        if (
            $ext === 'mp3'
            && $sniffedMime === 'application/octet-stream'
            && strlen($prefix) >= 10
            && str_starts_with($prefix, 'ID3')
        ) {
            $version = ord($prefix[3]);
            $synchsafeValid = ((ord($prefix[6]) | ord($prefix[7]) | ord($prefix[8]) | ord($prefix[9])) & 0x80) === 0;
            if ($version >= 2 && $version <= 4 && $synchsafeValid) {
                $id3Size = 10 + (
                    ((ord($prefix[6]) & 0x7F) << 21)
                    | ((ord($prefix[7]) & 0x7F) << 14)
                    | ((ord($prefix[8]) & 0x7F) << 7)
                    | (ord($prefix[9]) & 0x7F)
                );
                if ($version === 4 && (ord($prefix[5]) & 0x10) !== 0) {
                    $id3Size += 10;
                }
                if ($id3Size >= 262_140 && $id3Size <= 16_777_216 && $id3Size < $claims['size']) {
                    $audioSlice = $this->readUploadedObjectPrefix($volume, $filesystem, $relativePath, 4096, $id3Size);
                    if ($audioSlice === null) {
                        return null;
                    }
                    if ($audioSlice !== '') {
                        $refined = $this->sniffBufferMime($audioSlice);
                        if ($refined !== '') {
                            return $refined;
                        }
                    }
                }
            }
        }

        if ($ext === 'json' && $sniffedMime === 'text/plain' && $claims['size'] <= 4_194_304) {
            $head = str_starts_with($prefix, "\xEF\xBB\xBF") ? substr($prefix, 3) : $prefix;
            $firstChar = ltrim($head)[0] ?? '';
            if ($firstChar === '{' || $firstChar === '[') {
                $prefixLen = strlen($prefix);
                $tailLen = max(1, $claims['size'] - $prefixLen);
                $tail = $this->readUploadedObjectPrefix($volume, $filesystem, $relativePath, $tailLen, $prefixLen);
                if ($tail === null) {
                    return null;
                }
                $fullJson = $prefix . $tail;
                if ($fullJson !== '') {
                    $cleanJson = str_starts_with($fullJson, "\xEF\xBB\xBF") ? substr($fullJson, 3) : $fullJson;
                    if (json_validate($cleanJson)) {
                        return 'application/json';
                    }
                }
            }
        }

        return $sniffedMime;
    }

    private function readUploadedObjectPrefix(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        int $maxBytes = 262_144,
        int $offset = 0,
    ): ?string {
        $safeMax = max(1, $maxBytes);
        $safeOffset = max(0, $offset);
        $range = $this->storageFactory->readS3ObjectRange($volume, $relativePath, $safeMax, $filesystem, $safeOffset);
        if ($range !== null) {
            return $range['exists'] ? $range['content'] : null;
        }

        try {
            $stream = $filesystem->readStream($relativePath);
        } catch (UnableToReadFile $e) {
            if (!$filesystem->fileExists($relativePath)) {
                return null;
            }

            throw $e;
        }
        if (!is_resource($stream)) {
            return null;
        }

        try {
            if ($safeOffset > 0) {
                $seeked = @fseek($stream, $safeOffset) === 0;
                if (!$seeked) {
                    $remainingSkip = $safeOffset;
                    while ($remainingSkip > 0 && !feof($stream)) {
                        $discardLen = max(1, min(65536, $remainingSkip));
                        $discarded = fread($stream, $discardLen);
                        if ($discarded === false) {
                            throw new FileManagerException('Failed to seek uploaded object stream.', 'errors.action_failed');
                        }
                        if ($discarded === '') {
                            break;
                        }
                        $remainingSkip -= strlen($discarded);
                    }
                }
            }

            $buffer = '';
            while (!feof($stream) && ($remaining = $safeMax - strlen($buffer)) > 0) {
                $chunk = fread($stream, $remaining);
                if ($chunk === false) {
                    throw new FileManagerException('Failed to read uploaded object stream.', 'errors.action_failed');
                }
                if ($chunk === '') {
                    break;
                }
                $buffer .= $chunk;
            }

            return $buffer;
        } finally {
            fclose($stream);
        }
    }

    private function sniffBufferMime(string $prefix): string
    {
        $raw = (new finfo(FILEINFO_MIME_TYPE))->buffer($prefix);
        $sniffed = is_string($raw) ? strtolower(trim(explode(';', $raw, 2)[0])) : '';
        if ($sniffed === 'image/svg') {
            return 'image/svg+xml';
        }
        if (
            in_array($sniffed, ['', 'text/plain', 'text/xml', 'application/xml', 'application/octet-stream'], true)
            && FileSecurityGuard::looksLikeSvgBuffer($prefix)
        ) {
            return 'image/svg+xml';
        }

        return $sniffed;
    }

    private function validateSniffedContentPolicy(ProfileConfig $profile, string $relativePath, string $sniffedMime): void
    {
        if (
            $sniffedMime === 'image/svg+xml'
            || $sniffedMime === 'image/svg'
            || str_ends_with($sniffedMime, '+xml')
            || in_array($sniffedMime, FileSecurityGuard::BLOCKED_ACTIVE_MIMES, true)
        ) {
            throw new UploadValidationException(sprintf('Uploaded object content type "%s" is denied by security policy.', $sniffedMime), 'errors.upload_mime_denied', ['%mime%' => $sniffedMime]);
        }

        $this->assertDirectUploadCompatibleWithProfilePolicies($profile, $sniffedMime);

        $this->securityGuard->assertMimeMatchesExtension($relativePath, $sniffedMime);

        if ($sniffedMime !== '' && $profile->uploadDeny !== [] && $this->securityGuard->matchesMimeList($sniffedMime, $profile->uploadDeny)) {
            throw new UploadValidationException(sprintf('Uploaded object content type "%s" is denied by upload_deny policy.', $sniffedMime), 'errors.upload_mime_denied', ['%mime%' => $sniffedMime]);
        }
        $this->securityGuard->assertNotDeniedByExtensionFallback($relativePath, $sniffedMime, $profile);

        if (
            $profile->uploadAllow !== []
            && (
                $sniffedMime === ''
                || (
                    !$this->securityGuard->matchesMimeList($sniffedMime, $profile->uploadAllow)
                    && !$this->securityGuard->isZipContainerFallbackAllowed($relativePath, $sniffedMime, $profile)
                )
            )
        ) {
            $reportedMime = $sniffedMime !== '' ? $sniffedMime : 'application/octet-stream';

            throw new UploadValidationException(sprintf('Uploaded object content type "%s" is not in upload_allow list.', $reportedMime), 'errors.upload_mime_not_allowed', ['%mime%' => $reportedMime]);
        }
    }

    /**
     * @param array{mode: string, ow: bool, etag: string, existed: bool, iat: int}                   $claims
     * @param array{exists: bool, size: int, mimeType: string, lastModified: int, etag: string}|null $s3Head
     */
    private function shouldAllowOverwriteRollback(array $claims, ?array $s3Head, int $knownLastModified): bool
    {
        if ($claims['mode'] === 'multipart') {
            return true;
        }

        if (!$claims['ow']) {
            return false;
        }

        if (!$claims['existed']) {
            return $knownLastModified > 0 && $knownLastModified >= ($claims['iat'] - self::CLOCK_SKEW_LEEWAY_SECONDS);
        }

        if ($s3Head !== null && $claims['etag'] !== '') {
            $currentEtag = trim($s3Head['etag']);

            return $currentEtag !== '' && $currentEtag !== $claims['etag'];
        }

        return false;
    }

    private function rollbackNewlyCreatedObject(
        FilesystemOperator $filesystem,
        string $relativePath,
        int $issuedAt,
        ?int $knownLastModified,
        bool $overwritesExisting,
        bool $allowOverwriteRollback = false,
    ): void {
        if ($overwritesExisting) {
            if (!$allowOverwriteRollback) {
                return;
            }

            try {
                $filesystem->delete($relativePath);
            } catch (Throwable) {
                // Best-effort rollback of the invalid overwritten object written by this upload.
            }

            return;
        }

        $lastModified = $knownLastModified ?? $this->readLastModifiedSafe($filesystem, $relativePath);
        if ($lastModified > 0 && $lastModified >= ($issuedAt - self::CLOCK_SKEW_LEEWAY_SECONDS)) {
            try {
                $filesystem->delete($relativePath);
            } catch (Throwable) {
                // Best-effort rollback of the invalid object written by this upload.
            }
        }
    }

    private function readMimeTypeSafe(FilesystemOperator $filesystem, string $relativePath): string
    {
        try {
            return $filesystem->mimeType($relativePath);
        } catch (Throwable) {
            return '';
        }
    }

    private function readLastModifiedSafe(FilesystemOperator $filesystem, string $relativePath): int
    {
        try {
            return $filesystem->lastModified($relativePath);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return array{mode: string, uid: string, p: string, v: string, px: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag: string, existed: bool}
     */
    private function buildCompletionClaims(
        string $mode,
        string $uploadId,
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $userScope,
        string $relativePath,
        int $fileSize,
        string $mime,
        int $expiresAt,
        bool $overwritesExisting,
        int $totalParts = 0,
        string $baseDir = '',
        string $existingEtag = '',
        bool $existedBefore = false,
        ?DateTimeImmutable $requestDate = null,
    ): array {
        return [
            'mode' => $mode,
            'uid' => $uploadId,
            'p' => $profile->name,
            'v' => $volume->name,
            'px' => $this->resolveVolumePrefix($volume),
            'u' => $userScope,
            'path' => $relativePath,
            'dir' => $baseDir,
            'size' => $fileSize,
            'mime' => $mime,
            'exp' => $expiresAt + 120,
            'iat' => $requestDate?->getTimestamp() ?? time(),
            'jti' => bin2hex(random_bytes(16)),
            'ow' => $overwritesExisting,
            'parts' => $totalParts,
            'etag' => $existingEtag,
            'existed' => $existedBefore,
        ];
    }

    /**
     * Atomically records the completion token ID as consumed, rejecting replays.
     * Returns an attempt-specific claim nonce so a failed retry cannot release another attempt's claim.
     *
     * @param array{exp: int, jti: string} $claims
     */
    private function claimCompletionTokenId(array $claims): string
    {
        $ttl = max(60, $claims['exp'] - time() + 60);
        $nonce = bin2hex(random_bytes(8));
        if ($this->replayCache !== null) {
            $this->claimCompletionTokenIdInCache($this->replayCache, $claims['jti'], $ttl, $nonce);

            return $nonce;
        }

        $this->mutateConsumedTokenFile($claims['jti'], static function (array $consumed, string $jti, int $now) use ($ttl, $nonce): array {
            $prefix = $jti . ':';
            if (isset($consumed[$jti])) {
                throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
            }
            foreach ($consumed as $existingKey => $_exp) {
                if (str_starts_with((string) $existingKey, $prefix)) {
                    throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
                }
            }
            $consumed[$prefix . $nonce] = $now + $ttl;

            return $consumed;
        }, [$claims['jti'] . ':' . $nonce]);

        return $nonce;
    }

    private function claimCompletionTokenIdInCache(CacheItemPoolInterface $cache, string $jti, int $ttl, string $nonce): void
    {
        $this->withReplayCacheLock($jti, static function () use ($cache, $jti, $ttl, $nonce): void {
            $item = $cache->getItem('liveux_fm_presign_jti_' . $jti);
            if ($item->isHit()) {
                throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
            }
            $item->set($nonce);
            $item->expiresAfter($ttl);
            if (!$cache->save($item)) {
                throw new FileManagerException('Unable to record direct upload completion token.', 'errors.upload_failed');
            }
        });
    }

    /**
     * Serializes PSR-6 check-and-set replay claims across local PHP workers using a bounded 64-stripe lock pool.
     *
     * @param callable(): void $callback
     */
    private function withReplayCacheLock(string $jti, callable $callback): void
    {
        $lockDir = PrivateTempDirectory::resolve('liveux_fm_presign', true);
        if ($lockDir === null) {
            throw new FileManagerException('Unable to resolve direct upload replay lock directory.', 'errors.upload_failed');
        }

        $stripe = sprintf('%02x', ord(hash('sha256', $jti, true)[0]) & 0x3F);
        $lockFile = $lockDir . DIRECTORY_SEPARATOR . 'jti_' . $stripe . '.lock';
        $fp = !is_link($lockFile) ? @fopen($lockFile, 'c') : false;
        if (!is_resource($fp)) {
            throw new FileManagerException('Unable to open direct upload replay lock.', 'errors.upload_failed');
        }

        try {
            if (!@flock($fp, LOCK_EX)) {
                throw new FileManagerException('Unable to acquire direct upload replay lock.', 'errors.upload_failed');
            }
            $callback();
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Releases a claimed completion token ID after a failed completion so the client may retry,
     * checking ownership under the replay lock so a late failure cannot release a newer concurrent attempt.
     *
     * @param array{jti: string} $claims
     */
    private function releaseCompletionTokenId(array $claims, string $claimNonce = ''): void
    {
        try {
            if ($this->replayCache !== null) {
                $cache = $this->replayCache;
                $jti = $claims['jti'];
                $this->withReplayCacheLock($jti, static function () use ($cache, $jti, $claimNonce): void {
                    $key = 'liveux_fm_presign_jti_' . $jti;
                    if ($claimNonce !== '') {
                        $item = $cache->getItem($key);
                        if (!$item->isHit() || $item->get() !== $claimNonce) {
                            return;
                        }
                    }
                    $cache->deleteItem($key);
                });

                return;
            }

            $this->mutateConsumedTokenFile($claims['jti'], static function (array $consumed, string $jti) use ($claimNonce): array {
                if ($claimNonce !== '') {
                    unset($consumed[$jti . ':' . $claimNonce]);

                    return $consumed;
                }
                unset($consumed[$jti]);
                $prefix = $jti . ':';
                foreach (array_keys($consumed) as $existingKey) {
                    $keyStr = (string) $existingKey;
                    if (str_starts_with($keyStr, $prefix)) {
                        unset($consumed[$keyStr]);
                    }
                }

                return $consumed;
            });
        } catch (Throwable) {
            // Best-effort release: a stuck claim only blocks retrying an already-failed completion.
        }
    }

    /**
     * @param callable(array<string, int>, string, int): array<string, int> $mutator
     * @param list<string>                                                  $protectedKeys
     */
    private function mutateConsumedTokenFile(string $jti, callable $mutator, array $protectedKeys = []): void
    {
        $dir = PrivateTempDirectory::resolve('liveux_fm_presign', true);
        $file = $dir !== null ? $dir . DIRECTORY_SEPARATOR . 'jti_' . substr($jti, 0, 2) . '.json' : null;
        $fp = $file !== null && !is_link($file) ? @fopen($file, 'c+') : false;
        if (!is_resource($fp)) {
            throw new FileManagerException('Unable to open direct upload token store.', 'errors.upload_failed');
        }

        try {
            if (!@flock($fp, LOCK_EX)) {
                throw new FileManagerException('Unable to lock direct upload token store.', 'errors.upload_failed');
            }
            $now = time();
            $consumed = $mutator(CloudPathReservationStore::readFromHandle($fp, $now), $jti, $now);
            CloudPathReservationStore::writeToHandle($fp, $consumed, self::MAX_CONSUMED_IDS_PER_SHARD, $protectedKeys);
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * @param array{mode: string, uid: string, p: string, v: string, px: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag?: string, existed?: bool} $claims
     */
    private function signCompletionToken(array $claims): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, $this->resolveSigningKey());

        return $payload . '.' . $sig;
    }

    /**
     * @return array{mode: string, uid: string, p: string, v: string, px: string, u: string, path: string, dir: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts: int, etag: string, existed: bool}
     */
    private function verifyCompletionToken(string $token, ProfileConfig $profile): array
    {
        $claims = $this->decodeSignedCompletionToken($token);
        if (!$this->hasValidClaimShape($claims)) {
            throw new AccessDeniedException('Malformed direct upload completion claims.', 'errors.access_denied');
        }

        /** @var array{mode: string, uid: string, p: string, v: string, px?: string, u: string, path: string, dir?: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool, parts?: int, etag?: string, existed?: bool} $claims */
        if ($claims['p'] !== $profile->name) {
            throw new AccessDeniedException('Direct upload profile mismatch.', 'errors.access_denied');
        }

        if (!hash_equals($this->resolveCurrentUserScope($profile), $claims['u'])) {
            throw new AccessDeniedException('Direct upload user context mismatch.', 'errors.access_denied');
        }

        if ($claims['exp'] < time()) {
            throw new FileManagerException('Direct upload session has expired.', 'errors.upload_failed');
        }

        return [
            'mode' => $claims['mode'],
            'uid' => $claims['uid'],
            'p' => $claims['p'],
            'v' => $claims['v'],
            'px' => $claims['px'] ?? '',
            'u' => $claims['u'],
            'path' => $claims['path'],
            'dir' => $claims['dir'] ?? PathNormalizer::dirnameUtf8($claims['path']),
            'size' => $claims['size'],
            'mime' => $claims['mime'],
            'exp' => $claims['exp'],
            'iat' => $claims['iat'],
            'jti' => $claims['jti'],
            'ow' => $claims['ow'],
            'parts' => $claims['parts'] ?? 0,
            'etag' => $claims['etag'] ?? '',
            'existed' => $claims['existed'] ?? $claims['ow'],
        ];
    }

    private function decodeSignedCompletionToken(string $token): mixed
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1) {
            throw new AccessDeniedException('Invalid direct upload completion token.', 'errors.access_denied');
        }

        $expectedSig = hash_hmac('sha256', $parts[0], $this->resolveSigningKey());
        if (!hash_equals($expectedSig, $parts[1])) {
            throw new AccessDeniedException('Invalid direct upload completion token signature.', 'errors.access_denied');
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if (!is_string($decoded)) {
            throw new AccessDeniedException('Malformed direct upload completion token.', 'errors.access_denied');
        }

        return json_decode($decoded, true);
    }

    private function hasValidClaimShape(mixed $claims): bool
    {
        return is_array($claims)
            && is_string($claims['mode'] ?? null)
            && in_array($claims['mode'], ['single', 'multipart'], true)
            && is_string($claims['uid'] ?? null)
            && is_string($claims['p'] ?? null)
            && $claims['p'] !== ''
            && is_string($claims['v'] ?? null)
            && $claims['v'] !== ''
            && (!array_key_exists('px', $claims) || is_string($claims['px']))
            && is_string($claims['u'] ?? null)
            && is_string($claims['path'] ?? null)
            && $claims['path'] !== ''
            && (!array_key_exists('dir', $claims) || is_string($claims['dir']))
            && is_int($claims['size'] ?? null)
            && $claims['size'] > 0
            && is_string($claims['mime'] ?? null)
            && $claims['mime'] !== ''
            && is_int($claims['exp'] ?? null)
            && is_int($claims['iat'] ?? null)
            && $claims['iat'] > 0
            && $claims['iat'] <= $claims['exp']
            && ($claims['exp'] - $claims['iat']) <= (self::MAX_TTL_SECONDS + 120)
            && is_string($claims['jti'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/', $claims['jti']) === 1
            && is_bool($claims['ow'] ?? null)
            && (!array_key_exists('parts', $claims) || (is_int($claims['parts']) && $claims['parts'] >= 0 && $claims['parts'] <= self::MAX_MULTIPART_PARTS))
            && (!array_key_exists('etag', $claims) || is_string($claims['etag']))
            && (!array_key_exists('existed', $claims) || is_bool($claims['existed']));
    }

    private function resolveVolumePrefix(VolumeConfig $volume): string
    {
        $raw = $volume->driverOptions['prefix'] ?? '';

        return is_string($raw) ? trim(str_replace('\\', '/', $raw), '/') : '';
    }

    private function resolveCurrentUserScope(ProfileConfig $profile): string
    {
        $userId = $this->pathResolver->getCurrentUserId();
        if (!$profile->isUserScopeEnabled()) {
            return $userId;
        }

        $scopeKey = $this->pathResolver->getCurrentUserKeyForProfile($profile) ?? '__bypass__';

        return 'u:' . $userId . '|s:' . $scopeKey;
    }

    private function resolveSigningKey(): string
    {
        if ($this->signingSecret !== '') {
            return 'liveux_fm_presign::' . $this->signingSecret;
        }

        throw new RuntimeException('PresignedUploadService requires a non-empty signing secret.');
    }

    private function formatBytes(int $bytes): string
    {
        return ByteSizeParser::format($bytes);
    }
}
