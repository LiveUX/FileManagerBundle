<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use League\Flysystem\FilesystemOperator;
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

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName);
        if ($volume->driver !== 'AwsS3') {
            throw new FileManagerException(sprintf('Presigned direct uploads are only supported on AwsS3 volumes (got "%s").', $volume->driver), 'errors.direct_upload_unsupported');
        }

        $baseDir = $this->pathNormalizer->normalize($targetDirectory);
        $cleanDir = $this->resolveTargetDirectory($profile, $baseDir);
        if ($baseDir !== '') {
            $this->securityGuard->assertAccessiblePath($baseDir, $profile);
            $this->assertUploadAuthorized($profile, $baseDir, $volume->name);
        }
        $this->securityGuard->assertAccessiblePath($cleanDir, $profile);
        $this->assertUploadAuthorized($profile, $cleanDir, $volume->name);

        $maxBytes = $this->resolveMaxSizeBytes($profile, $volume);
        if ($fileSize <= 0) {
            throw new UploadValidationException('File size must be greater than zero.', 'errors.upload_failed');
        }
        if ($fileSize > $maxBytes) {
            $limitLabel = $this->formatBytes($maxBytes);

            throw new UploadValidationException(sprintf('File exceeds direct upload size limit (%s).', $limitLabel), 'errors.file_too_large', ['%limit%' => $limitLabel]);
        }

        $multipartEnabled = $this->isMultipartEnabled($profile);
        if (!$multipartEnabled && $fileSize > self::MAX_SINGLE_PUT_BYTES) {
            $limitLabel = $this->formatBytes(self::MAX_SINGLE_PUT_BYTES);

            throw new UploadValidationException(sprintf('Single-part direct upload cannot exceed %s when multipart is disabled.', $limitLabel), 'errors.file_too_large', ['%limit%' => $limitLabel]);
        }
        if ($multipartEnabled && $fileSize > self::MAX_PRESIGNED_MULTIPART_BYTES) {
            $limitLabel = $this->formatBytes(self::MAX_PRESIGNED_MULTIPART_BYTES);

            throw new UploadValidationException(sprintf('Multipart direct upload cannot exceed %s.', $limitLabel), 'errors.file_too_large', ['%limit%' => $limitLabel]);
        }

        $folderName = $cleanDir !== '' ? PathNormalizer::basenameUtf8($cleanDir) : '';
        $safeFilename = $this->prepareSafeFilename($profile, $filename, $folderName);
        $resolvedMime = $this->resolveAndValidateMime($profile, $safeFilename, $clientMime);

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $this->assertSubfolderCreationAllowed($profile, $volume, $filesystem, $baseDir);
        $this->assertNoAncestorFileCollision($volume, $filesystem, $cleanDir);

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

            $expiresAt = time() + $ttl;
            $userScope = $this->resolveCurrentUserScope();

            $multipartThreshold = $this->resolveMultipartThresholdBytes($profile);
            $partSize = $this->resolveEffectivePartSize($profile, $fileSize);
            $useMultipart = $multipartEnabled && !is_callable($this->presigner) && ($fileSize >= $multipartThreshold || $fileSize > self::MAX_SINGLE_PUT_BYTES) && $fileSize > $partSize;

            if ($useMultipart) {
                return $this->initiateMultipart($profile, $volume, $relativePath, $fileSize, $resolvedMime, $partSize, $ttl, $expiresAt, $userScope, $resolvedTarget['overwritesExisting']);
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
     * @return array{completed: bool, path: string, name: string, size: int, mime: string, volume: string}
     */
    public function complete(
        ProfileConfig $profile,
        string $completionToken,
        ?string $volumeName = null,
        ?array $parts = null,
    ): array {
        $this->assertDirectUploadEnabled($profile);

        $claims = $this->verifyCompletionToken($completionToken, $profile->name);
        $claimedVolume = $claims['v'];
        if ($volumeName !== null && $volumeName !== '' && $volumeName !== $claimedVolume) {
            throw new AccessDeniedException('Direct upload volume mismatch.', 'errors.access_denied');
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $claimedVolume);
        $relativePath = $this->pathNormalizer->normalize($claims['path']);
        $this->securityGuard->assertAccessiblePath($relativePath, $profile);
        $this->assertUploadAuthorized($profile, $relativePath, $volume->name);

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
            $actualSize = $this->finalizeAndVerifyUploadedObject($profile, $volume, $relativePath, $claims, $parts, $irreversible);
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
        ];
    }

    /**
     * Finalizes multipart uploads, verifies the uploaded object's existence and size (only rolling back
     * objects provably written after token issuance) and enforces the post-upload quota.
     *
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool} $claims
     * @param list<array<string, mixed>>|null                                                                                                                     $parts
     */
    private function finalizeAndVerifyUploadedObject(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $relativePath,
        array $claims,
        ?array $parts,
        bool &$irreversible = false,
    ): int {
        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $maxAllowedSize = $this->resolveMaxSizeBytes($profile, $volume);

        try {
            if ($claims['mode'] === 'multipart') {
                if (!$claims['ow']) {
                    $s3Head = $this->storageFactory->headS3Object($volume, $relativePath, $filesystem);
                    $alreadyExists = $s3Head !== null ? $s3Head['exists'] : $filesystem->fileExists($relativePath);
                    if ($alreadyExists) {
                        $irreversible = true;
                        $this->abortMultipartUploadBestEffort($volume, $relativePath, $claims['uid']);

                        throw new UploadValidationException('Target file already exists and cannot be overwritten.', 'errors.file_exists');
                    }
                }

                $this->finalizeMultipartUpload($volume, $relativePath, $claims['uid'], $parts ?? [], !$claims['ow'], $irreversible);
                $irreversible = true;
            }

            $knownLastModified = 0;
            $actualSize = $this->verifyUploadedObject($profile, $volume, $filesystem, $relativePath, $claims, $maxAllowedSize, $knownLastModified, $irreversible);
            $irreversible = true;
            $this->enforcePostUploadQuota($profile, $volume, $filesystem, $relativePath, $claims['ow'], $claims['iat'], $knownLastModified);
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
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool} $claims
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

            $actualSize = $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $s3Head['size'], $claims['size'], $maxAllowedSize, $claims['iat'], $s3Head['lastModified'], $claims['ow'], $irreversible);
            $this->assertUploadedObjectMimeMatches($profile, $filesystem, $relativePath, $s3Head['mimeType'], $claims['mime'], $claims['iat'], $s3Head['lastModified'], $claims['ow'], true, $irreversible);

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

        $actualSize = $this->verifyUploadedObjectSize($filesystem, $relativePath, $claims['size'], $maxAllowedSize, $claims['iat'], $claims['ow'], $irreversible);
        $detectedMime = $this->readMimeTypeSafe($filesystem, $relativePath);
        if ($detectedMime !== '') {
            $this->assertUploadedObjectMimeMatches($profile, $filesystem, $relativePath, $detectedMime, $claims['mime'], $claims['iat'], $knownLastModified > 0 ? $knownLastModified : null, $claims['ow'], false, $irreversible);
        }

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

        $claims = $this->verifyCompletionToken($completionToken, $profile->name);
        $claimedVolume = $claims['v'];
        if ($volumeName !== null && $volumeName !== '' && $volumeName !== $claimedVolume) {
            throw new AccessDeniedException('Direct upload volume mismatch.', 'errors.access_denied');
        }

        $volume = $this->volumeRegistry->getVolumeForProfile($profile, $claimedVolume);
        $relativePath = $this->pathNormalizer->normalize($claims['path']);
        $this->securityGuard->assertAccessiblePath($relativePath, $profile);
        $this->assertUploadAuthorized($profile, $relativePath, $volume->name);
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

        if ($this->directoryExistsSafe($filesystem, $baseDir)) {
            return;
        }

        $immediateParent = PathNormalizer::dirnameUtf8($baseDir);
        $existingAncestor = $immediateParent;
        while ($existingAncestor !== '' && !$this->directoryExistsSafe($filesystem, $existingAncestor)) {
            $existingAncestor = PathNormalizer::dirnameUtf8($existingAncestor);
        }

        $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $existingAncestor, $volume->name);
        if ($immediateParent !== $existingAncestor) {
            $this->authorizer->assertPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $immediateParent, $volume->name);
        }
    }

    /**
     * Prevents creating S3 object keys beneath an existing file key (e.g. uploading into "docs/report.pdf").
     */
    private function assertNoAncestorFileCollision(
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

            if ($isFile) {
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

    private function resolveTargetDirectory(ProfileConfig $profile, string $targetDirectory): string
    {
        $cleanDir = $this->pathNormalizer->normalize($targetDirectory);
        if ($profile->uploadSubfolder !== null && trim($profile->uploadSubfolder) !== '') {
            $sub = $this->pathNormalizer->normalize($this->pathResolver->resolve($profile->uploadSubfolder));
            if ($sub !== '') {
                $cleanDir = $this->pathNormalizer->join($cleanDir, $sub);
            }
        }

        return $cleanDir;
    }

    private function prepareSafeFilename(ProfileConfig $profile, string $filename, string $folderName = ''): string
    {
        $rawBase = PathNormalizer::basenameUtf8(str_replace('\\', '/', $filename));
        $this->securityGuard->assertSafeFilename($rawBase);

        $normalized = $this->filenameNormalizer->normalizeForUpload($rawBase, $profile, $folderName);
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
        if ($ext === '' && FileSecurityGuard::isSvgFilename($filename)) {
            $ext = 'svg';
        }
        $guessed = $ext !== '' ? MimeTypes::getDefault()->getMimeTypes($ext) : [];
        $candidate = is_string($clientMime) && trim($clientMime) !== ''
            ? strtolower(trim(explode(';', $clientMime)[0]))
            : ($guessed[0] ?? 'application/octet-stream');

        if (!preg_match('/^[a-z0-9][a-z0-9!#$&^_.+-]{0,63}\/[a-z0-9][a-z0-9!#$&^_.+-]{0,63}$/', $candidate)) {
            $candidate = $guessed[0] ?? 'application/octet-stream';
        }

        if ($candidate === 'image/svg+xml' || $candidate === 'image/svg') {
            throw new UploadValidationException('SVG files require server-side sanitization.', 'errors.direct_upload_unsupported');
        }

        $this->securityGuard->assertMimeMatchesExtension($filename, $candidate);

        $mimesToCheck = array_values(array_unique(array_filter([$candidate, $guessed[0] ?? null])));
        foreach ($mimesToCheck as $mime) {
            if ($this->securityGuard->matchesMimeList($mime, $profile->uploadDeny)) {
                throw new UploadValidationException(sprintf('File type "%s" is denied.', $mime), 'errors.upload_mime_denied', ['%mime%' => $mime]);
            }
            if ($profile->uploadAllow !== [] && !$this->securityGuard->matchesMimeList($mime, $profile->uploadAllow)) {
                throw new UploadValidationException(sprintf('File type "%s" is not allowed.', $mime), 'errors.upload_mime_not_allowed', ['%mime%' => $mime]);
            }
        }

        return $candidate;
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
        bool $overwritesExisting = false,
        int $issuedAt = 0,
        int $knownLastModified = 0,
    ): void {
        if ($this->quotaChecker === null || $profile->storageQuota === null || trim($profile->storageQuota) === '') {
            return;
        }

        $this->quotaChecker->withQuotaLock($profile, $volume->name, function () use ($profile, $volume, $filesystem, $relativePath, $overwritesExisting, $issuedAt, $knownLastModified): void {
            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $relativePath, $profile->basePath);
            // Direct-to-S3 uploads land out-of-band concurrently, so always run a single authoritative
            // bucket quota check under the exclusive volume lock to close the parallel TOCTOU window.
            $this->quotaChecker->invalidateQuotaCache($profile, $volume->name);
            try {
                $this->quotaChecker->assertHasQuota($profile, $volume->name, 0);
                $this->quotaChecker->markQuotaAdjusted($canonical);
            } catch (UploadValidationException $e) {
                $this->rollbackOverQuotaObject($filesystem, $volume, $relativePath, $overwritesExisting, $issuedAt, $knownLastModified);
                $this->quotaChecker->invalidateQuotaCache($profile, $volume->name);

                throw $e;
            }
        });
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
     * @return array{path: string, overwritesExisting: bool, existingSize: int, reserved: bool}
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
     * @return array{path: string, overwritesExisting: bool, existingSize: int, reserved: bool}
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

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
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

                return ['path' => $candidate, 'overwritesExisting' => true, 'existingSize' => $existingSize, 'reserved' => false];
            }

            $candidateKey = mb_strtolower($candidate, 'UTF-8');
            if (isset($reserved[$candidateKey])) {
                return ['path' => $candidate, 'overwritesExisting' => true, 'existingSize' => 0, 'reserved' => false];
            }

            $reserved[$candidateKey] = $now + max(30, $ttlSeconds) + 120;

            return ['path' => $candidate, 'overwritesExisting' => false, 'existingSize' => 0, 'reserved' => true];
        });
    }

    /**
     * Atomically reserves `$candidate` under `overwrite_policy: reject` so concurrent presigned
     * or server-side uploads cannot both pass existence checks for the same key.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int, reserved: bool}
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

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = mb_strtolower($candidate, 'UTF-8');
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

            return ['path' => $candidate, 'overwritesExisting' => false, 'existingSize' => 0, 'reserved' => true];
        });
    }

    /**
     * Resolves a collision-free target path under `overwrite_policy: rename`, guarding against
     * existing files, existing folders, 255-byte UTF-8 filename overflow, and concurrent presigned
     * or server-side uploads targeting the exact same key.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int, reserved: bool}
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

        return CloudPathReservationStore::withLockedReservations($canonicalDirKey, function (array &$reserved, int $now) use ($volume, $filesystem, $cleanDir, $filename, $ttlSeconds): array {
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = mb_strtolower($candidate, 'UTF-8');

            $isTaken = isset($reserved[$candidateKey]);
            if (!$isTaken) {
                $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
                $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
                $isTaken = $fileExists || $this->directoryExistsSafe($filesystem, $candidate);
            }

            $chosenPath = !$isTaken
                ? $candidate
                : $this->pickNextAvailableRenamePath($filesystem, $cleanDir, $filename, $reserved);

            $reserved[mb_strtolower($chosenPath, 'UTF-8')] = $now + max(30, $ttlSeconds) + 120;

            return ['path' => $chosenPath, 'overwritesExisting' => false, 'existingSize' => 0, 'reserved' => true];
        });
    }

    /**
     * @param array<string, int> $reserved Lowercase relative path => unix expiry
     */
    private function pickNextAvailableRenamePath(
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        array $reserved,
    ): string {
        $dotPos = strrpos($filename, '.');
        $hasExt = $dotPos !== false && $dotPos > 0 && $dotPos < strlen($filename) - 1;
        $ext = $hasExt ? substr($filename, $dotPos + 1) : '';
        $stem = $hasExt ? substr($filename, 0, $dotPos) : $filename;
        $prefix = $cleanDir !== '' ? $cleanDir . '/' : '';

        // Resolve collision-free name in a single S3 ListObjectsV2 call instead of up to 500 sequential HeadObject calls.
        try {
            $existing = [];
            $scanned = 0;
            $listingComplete = true;
            foreach ($filesystem->listContents($cleanDir, false) as $attr) {
                $existing[mb_strtolower(PathNormalizer::basenameUtf8($attr->path()), 'UTF-8')] = true;
                if (++$scanned >= 5000) {
                    $listingComplete = false;
                    break;
                }
            }
            if ($listingComplete) {
                for ($i = 1; $i <= 500; ++$i) {
                    $nextName = $this->buildSuffixedFilename($stem, $ext, (string) $i);
                    $nextPath = $prefix . $nextName;
                    if (
                        !isset($existing[mb_strtolower($nextName, 'UTF-8')])
                        && !isset($reserved[mb_strtolower($nextPath, 'UTF-8')])
                    ) {
                        return $nextPath;
                    }
                }
            }
        } catch (Throwable) {
            // Fall through to per-candidate existence checks when directory listing is unavailable.
        }

        for ($i = 1; $i <= 500; ++$i) {
            $nextName = $this->buildSuffixedFilename($stem, $ext, (string) $i);
            $nextPath = $prefix . $nextName;
            if (
                !isset($reserved[mb_strtolower($nextPath, 'UTF-8')])
                && !$filesystem->fileExists($nextPath)
                && !$this->directoryExistsSafe($filesystem, $nextPath)
            ) {
                return $nextPath;
            }
        }

        $suffix = bin2hex(random_bytes(4));

        return $prefix . $this->buildSuffixedFilename($stem, $ext, $suffix);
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
    ): int {
        try {
            $actualSize = $filesystem->fileSize($relativePath);
        } catch (Throwable) {
            throw new UploadValidationException('Unable to verify uploaded object size.', 'errors.upload_failed');
        }

        return $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $actualSize, $expectedSize, $maxAllowedSize, $issuedAt, null, $overwritesExisting, $irreversible);
    }

    /**
     * Rejects size mismatches, but only deletes the object when it was provably written after the
     * completion token was issued (`lastModified >= iat`) and is not an overwrite target, so a
     * forged/early completion or same-second timestamp tie can never delete a pre-existing object.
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
    ): int {
        if ($actualSize > 0 && $actualSize <= $maxAllowedSize && $actualSize === $expectedSize) {
            return $actualSize;
        }

        $irreversible = true;

        if (!$overwritesExisting) {
            $lastModified = $knownLastModified ?? $this->readLastModifiedSafe($filesystem, $relativePath);
            if ($lastModified > 0 && $lastModified >= ($issuedAt - self::CLOCK_SKEW_LEEWAY_SECONDS)) {
                try {
                    $filesystem->delete($relativePath);
                } catch (Throwable) {
                    // Best-effort rollback of the mismatched object written by this upload.
                }
            }
        }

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
        $this->rollbackNewlyCreatedObject($filesystem, $relativePath, $issuedAt, $knownLastModified, $overwritesExisting);

        throw new UploadValidationException(sprintf('Uploaded object Content-Type "%s" does not match authorized MIME type.', $storedMime), 'errors.upload_mime_denied', ['%mime%' => $storedMime]);
    }

    private function rollbackNewlyCreatedObject(
        FilesystemOperator $filesystem,
        string $relativePath,
        int $issuedAt,
        ?int $knownLastModified,
        bool $overwritesExisting,
    ): void {
        if ($overwritesExisting) {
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
     * @return array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool}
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
    ): array {
        return [
            'mode' => $mode,
            'uid' => $uploadId,
            'p' => $profile->name,
            'v' => $volume->name,
            'u' => $userScope,
            'path' => $relativePath,
            'size' => $fileSize,
            'mime' => $mime,
            'exp' => $expiresAt + 120,
            'iat' => time(),
            'jti' => bin2hex(random_bytes(16)),
            'ow' => $overwritesExisting,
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

        $this->mutateConsumedTokenFile($claims['jti'], static function (array $consumed, string $jti, int $now) use ($ttl): array {
            if (isset($consumed[$jti])) {
                throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
            }
            $consumed[$jti] = $now + $ttl;

            return $consumed;
        });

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
            $callback();

            return;
        }

        $stripe = sprintf('%02x', ord(hash('sha256', $jti, true)[0]) & 0x3F);
        $lockFile = $lockDir . DIRECTORY_SEPARATOR . 'jti_' . $stripe . '.lock';
        $fp = !is_link($lockFile) ? @fopen($lockFile, 'c') : false;
        if (!is_resource($fp)) {
            $callback();

            return;
        }

        try {
            @flock($fp, LOCK_EX);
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

            $this->mutateConsumedTokenFile($claims['jti'], static function (array $consumed, string $jti): array {
                unset($consumed[$jti]);

                return $consumed;
            });
        } catch (Throwable) {
            // Best-effort release: a stuck claim only blocks retrying an already-failed completion.
        }
    }

    /**
     * @param callable(array<string, int>, string, int): array<string, int> $mutator
     */
    private function mutateConsumedTokenFile(string $jti, callable $mutator): void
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
            CloudPathReservationStore::writeToHandle($fp, $consumed, self::MAX_CONSUMED_IDS_PER_SHARD);
            @flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool} $claims
     */
    private function signCompletionToken(array $claims): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, $this->resolveSigningKey());

        return $payload . '.' . $sig;
    }

    /**
     * @return array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool}
     */
    private function verifyCompletionToken(string $token, string $expectedProfile): array
    {
        $claims = $this->decodeSignedCompletionToken($token);
        if (!$this->hasValidClaimShape($claims)) {
            throw new AccessDeniedException('Malformed direct upload completion claims.', 'errors.access_denied');
        }

        /** @var array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool} $claims */
        if ($claims['p'] !== $expectedProfile) {
            throw new AccessDeniedException('Direct upload profile mismatch.', 'errors.access_denied');
        }

        if (!hash_equals($this->resolveCurrentUserScope(), $claims['u'])) {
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
            'u' => $claims['u'],
            'path' => $claims['path'],
            'size' => $claims['size'],
            'mime' => $claims['mime'],
            'exp' => $claims['exp'],
            'iat' => $claims['iat'],
            'jti' => $claims['jti'],
            'ow' => $claims['ow'],
        ];
    }

    private function decodeSignedCompletionToken(string $token): mixed
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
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
            && is_string($claims['uid'] ?? null)
            && is_string($claims['p'] ?? null)
            && is_string($claims['v'] ?? null)
            && is_string($claims['u'] ?? null)
            && is_string($claims['path'] ?? null)
            && is_int($claims['size'] ?? null)
            && is_string($claims['mime'] ?? null)
            && is_int($claims['exp'] ?? null)
            && is_int($claims['iat'] ?? null)
            && is_string($claims['jti'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/', $claims['jti']) === 1
            && is_bool($claims['ow'] ?? null);
    }

    private function resolveCurrentUserScope(): string
    {
        return $this->pathResolver->getCurrentUserId();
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
