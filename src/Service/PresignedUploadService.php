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
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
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

    private const int MIN_TTL_SECONDS = 60;
    private const int MAX_TTL_SECONDS = 3600;
    private const int DEFAULT_TTL_SECONDS = 900;
    private const int DEFAULT_MULTIPART_THRESHOLD = 20971520; // 20 MiB
    private const int DEFAULT_PART_SIZE = 10485760;           // 10 MiB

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

        $cleanDir = $this->resolveTargetDirectory($profile, $targetDirectory);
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

        $folderName = $cleanDir !== '' ? PathNormalizer::basenameUtf8($cleanDir) : '';
        $safeFilename = $this->prepareSafeFilename($profile, $filename, $folderName);
        $resolvedMime = $this->resolveAndValidateMime($profile, $safeFilename, $clientMime);

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        if (
            $cleanDir !== ''
            && !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::CREATE_FOLDER, $cleanDir, $volume->name)
            && !$this->directoryExistsSafe($filesystem, $cleanDir)
        ) {
            throw new AccessDeniedException('Creating new folders is not permitted.', 'errors.access_denied');
        }

        $ttl = $this->resolveTtlSeconds($profile);
        $resolvedTarget = $this->resolveUniqueTargetPath($profile, $volume, $filesystem, $cleanDir, $safeFilename, $ttl);
        $relativePath = $resolvedTarget['path'];
        $reservedPath = $profile->overwritePolicy === 'rename' ? $relativePath : null;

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

            $presigned = $this->generatePresignedPut($volume, $relativePath, $fileSize, $resolvedMime, $ttl, $profile->overwritePolicy !== 'overwrite');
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

        // Single-use completion tokens: claim the token ID atomically so replays (or concurrent duplicate
        // completions) can never re-run size rollback deletes or re-dispatch FileUploadedEvent.
        $this->claimCompletionTokenId($claims);
        $irreversible = false;
        try {
            $actualSize = $this->finalizeAndVerifyUploadedObject($profile, $volume, $relativePath, $claims, $parts, $irreversible);
        } catch (Throwable $e) {
            if (!$irreversible) {
                $this->releaseCompletionTokenId($claims);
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
        if ($claims['mode'] === 'multipart') {
            try {
                $this->finalizeMultipartUpload($volume, $relativePath, $claims['uid'], $parts ?? []);
                $irreversible = true;
            } catch (Throwable $e) {
                $this->releaseInFlightReservation($profile, $volume, $relativePath);

                throw $e;
            }
        }

        $filesystem = $this->volumeRegistry->getFilesystem($profile, $volume->name);
        $maxAllowedSize = $this->resolveMaxSizeBytes($profile, $volume);
        try {
            $actualSize = $this->verifyUploadedObject($volume, $filesystem, $relativePath, $claims, $maxAllowedSize);
            $irreversible = true;
            $this->enforcePostUploadQuota($profile, $volume, $filesystem, $relativePath, $claims['ow']);
        } finally {
            $this->releaseInFlightReservation($profile, $volume, $relativePath);
        }

        return $actualSize;
    }

    /**
     * @param array{mode: string, uid: string, p: string, v: string, u: string, path: string, size: int, mime: string, exp: int, iat: int, jti: string, ow: bool} $claims
     */
    private function verifyUploadedObject(
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $relativePath,
        array $claims,
        int $maxAllowedSize,
    ): int {
        $s3Head = $this->storageFactory->headS3Object($volume, $relativePath, $filesystem);
        if ($s3Head !== null) {
            if (!$s3Head['exists']) {
                throw new UploadValidationException('Direct upload object was not found in remote storage.', 'errors.upload_failed');
            }

            return $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $s3Head['size'], $claims['size'], $maxAllowedSize, $claims['iat'], $s3Head['lastModified']);
        }

        if (!$filesystem->fileExists($relativePath)) {
            throw new UploadValidationException('Direct upload object was not found in remote storage.', 'errors.upload_failed');
        }

        return $this->verifyUploadedObjectSize($filesystem, $relativePath, $claims['size'], $maxAllowedSize, $claims['iat']);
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
        $this->releaseInFlightReservation($profile, $volume, $relativePath);

        if ($claims['mode'] !== 'multipart' || $claims['uid'] === '') {
            return;
        }

        $ctx = $this->storageFactory->createS3PresignContext($volume);
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $relativePath : $relativePath;

        try {
            $ctx['client']->abortMultipartUpload([
                'Bucket' => $ctx['bucket'],
                'Key' => $objectKey,
                'UploadId' => $claims['uid'],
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

        if ($fileSize > 0 && (int) ceil($fileSize / $partSize) > self::MAX_MULTIPART_PARTS) {
            $partSize = (int) ceil($fileSize / self::MAX_MULTIPART_PARTS);
        }

        return $partSize;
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

        $ctx['client']->completeMultipartUpload([
            'Bucket' => $ctx['bucket'],
            'Key' => $objectKey,
            'UploadId' => $uploadId,
            'MultipartUpload' => [
                'Parts' => array_values($normalized),
            ],
        ]);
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
        if ($ext === 'svg') {
            throw new UploadValidationException('SVG files must be uploaded through the server sanitizer rather than direct S3 upload.', 'errors.direct_upload_unsupported');
        }

        return $normalized;
    }

    private function resolveAndValidateMime(ProfileConfig $profile, string $filename, ?string $clientMime): string
    {
        $ext = PathNormalizer::extensionUtf8($filename);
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
    ): void {
        if ($this->quotaChecker === null || $profile->storageQuota === null || trim($profile->storageQuota) === '') {
            return;
        }

        $this->quotaChecker->withQuotaLock($profile, $volume->name, function () use ($profile, $volume, $filesystem, $relativePath, $overwritesExisting): void {
            $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $relativePath, $profile->basePath);
            // Direct-to-S3 uploads land out-of-band concurrently, so always run a single authoritative
            // bucket quota check under the exclusive volume lock to close the parallel TOCTOU window.
            $this->quotaChecker->invalidateQuotaCache($profile, $volume->name);
            try {
                $this->quotaChecker->assertHasQuota($profile, $volume->name, 0);
                $this->quotaChecker->markQuotaAdjusted($canonical);
            } catch (UploadValidationException $e) {
                $this->rollbackOverQuotaObject($filesystem, $volume, $relativePath, $overwritesExisting);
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
    ): void {
        if ($overwritesExisting) {
            $this->logger?->warning('Direct upload overwrote an existing object and exceeded the storage quota; object kept to avoid losing both versions.', [
                'volume' => $volume->name,
                'path' => $relativePath,
            ]);

            return;
        }

        try {
            $filesystem->delete($relativePath);
        } catch (Throwable) {
            // Best-effort rollback of excess cloud object.
        }
    }

    /**
     * @return array{path: string, overwritesExisting: bool, existingSize: int}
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

        $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
        $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
        $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
        $dirExists = !$fileExists && $this->directoryExistsSafe($filesystem, $candidate);

        if (!$fileExists && !$dirExists) {
            return ['path' => $candidate, 'overwritesExisting' => false, 'existingSize' => 0];
        }

        if ($dirExists) {
            throw new UploadValidationException(sprintf('A folder named "%s" already exists.', $filename), 'errors.folder_exists', ['%name%' => $filename]);
        }

        if ($profile->overwritePolicy === 'overwrite') {
            $existingSize = $head !== null ? max(0, $head['size']) : 0;
            if ($head === null) {
                try {
                    $existingSize = max(0, $filesystem->fileSize($candidate));
                } catch (Throwable) {
                    $existingSize = 0;
                }
            }

            return ['path' => $candidate, 'overwritesExisting' => true, 'existingSize' => $existingSize];
        }

        throw new UploadValidationException(sprintf('File "%s" already exists.', $filename), 'errors.upload_file_exists', ['%name%' => $filename]);
    }

    /**
     * Resolves a collision-free target path under `overwrite_policy: rename`, guarding against
     * existing files, existing folders, 255-byte UTF-8 filename overflow, and concurrent presigned
     * initiations targeting the exact same key.
     *
     * @return array{path: string, overwritesExisting: bool, existingSize: int}
     */
    private function resolveRenameTargetPathLocked(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanDir,
        string $filename,
        int $ttlSeconds,
    ): array {
        $reservationFile = $this->resolveReservationFilePath($profile, $volume);
        $fp = $reservationFile !== null ? @fopen($reservationFile, 'c+') : false;
        $locked = is_resource($fp) && @flock($fp, LOCK_EX);

        try {
            $now = time();
            $reserved = $locked && is_resource($fp) ? $this->readReservationsFromHandle($fp, $now) : [];
            $candidate = $cleanDir !== '' ? $cleanDir . '/' . $filename : $filename;
            $candidateKey = mb_strtolower($candidate, 'UTF-8');

            $isTaken = isset($reserved[$candidateKey]);
            if (!$isTaken) {
                $head = $this->storageFactory->headS3Object($volume, $candidate, $filesystem);
                $fileExists = $head !== null ? $head['exists'] : $filesystem->fileExists($candidate);
                $isTaken = $fileExists || $this->directoryExistsSafe($filesystem, $candidate);
            }

            if (!$isTaken) {
                $chosenPath = $candidate;
            } else {
                $chosenPath = $this->pickNextAvailableRenamePath($filesystem, $cleanDir, $filename, $reserved);
            }

            if ($locked && is_resource($fp)) {
                $reserved[mb_strtolower($chosenPath, 'UTF-8')] = $now + max(30, $ttlSeconds) + 120;
                $this->writeReservationsToHandle($fp, $reserved);
            }

            return ['path' => $chosenPath, 'overwritesExisting' => false, 'existingSize' => 0];
        } finally {
            if (is_resource($fp)) {
                if ($locked) {
                    @flock($fp, LOCK_UN);
                }
                fclose($fp);
            }
        }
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
        $maxStemBytes = max(1, 255 - strlen($tail));
        $safeStem = strlen($stem) > $maxStemBytes
            ? rtrim(mb_strcut($stem, 0, $maxStemBytes, 'UTF-8'), ' .')
            : $stem;
        if ($safeStem === '') {
            $safeStem = 'file';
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

    private function resolveReservationFilePath(ProfileConfig $profile, VolumeConfig $volume): ?string
    {
        $dir = PrivateTempDirectory::resolve('liveux_fm_presign', true);
        if ($dir === null) {
            return null;
        }

        $scope = $this->pathNormalizer->buildCanonicalKey($volume, '', $profile->basePath);
        $file = $dir . DIRECTORY_SEPARATOR . 'res_' . hash('sha256', $scope) . '.json';
        if (is_link($file)) {
            return null;
        }

        return $file;
    }

    private function releaseInFlightReservation(ProfileConfig $profile, VolumeConfig $volume, string $relativePath): void
    {
        $reservationFile = $this->resolveReservationFilePath($profile, $volume);
        if ($reservationFile === null || !is_file($reservationFile)) {
            return;
        }

        $fp = @fopen($reservationFile, 'c+');
        if (!is_resource($fp)) {
            return;
        }

        $locked = @flock($fp, LOCK_EX);
        try {
            if (!$locked) {
                return;
            }
            $reserved = $this->readReservationsFromHandle($fp, time());
            $key = mb_strtolower($relativePath, 'UTF-8');
            if (isset($reserved[$key])) {
                unset($reserved[$key]);
                $this->writeReservationsToHandle($fp, $reserved);
            }
        } finally {
            if ($locked) {
                @flock($fp, LOCK_UN);
            }
            fclose($fp);
        }
    }

    /**
     * @param resource $fp
     *
     * @return array<string, int>
     */
    private function readReservationsFromHandle($fp, int $now): array
    {
        rewind($fp);
        $raw = stream_get_contents($fp);
        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $active = [];
        foreach ($decoded as $path => $exp) {
            if (is_string($path) && is_int($exp) && $exp > $now) {
                $active[$path] = $exp;
            }
        }

        return $active;
    }

    /**
     * @param resource           $fp
     * @param array<string, int> $reserved
     */
    private function writeReservationsToHandle($fp, array $reserved, int $cap = 250): void
    {
        if (count($reserved) > $cap) {
            asort($reserved);
            $reserved = array_slice($reserved, -$cap, null, true);
        }

        rewind($fp);
        ftruncate($fp, 0);
        $encoded = json_encode($reserved);
        if (is_string($encoded)) {
            fwrite($fp, $encoded);
            fflush($fp);
        }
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
    ): int {
        try {
            $actualSize = $filesystem->fileSize($relativePath);
        } catch (Throwable) {
            throw new UploadValidationException('Unable to verify uploaded object size.', 'errors.upload_failed');
        }

        return $this->assertUploadedObjectSizeMatches($filesystem, $relativePath, $actualSize, $expectedSize, $maxAllowedSize, $issuedAt, null);
    }

    /**
     * Rejects size mismatches, but only deletes the object when it was provably written after the
     * completion token was issued (`lastModified >= iat`) so a forged/early completion can never
     * delete a pre-existing object this upload did not write.
     */
    private function assertUploadedObjectSizeMatches(
        FilesystemOperator $filesystem,
        string $relativePath,
        int $actualSize,
        int $expectedSize,
        int $maxAllowedSize,
        int $issuedAt,
        ?int $knownLastModified,
    ): int {
        if ($actualSize > 0 && $actualSize <= $maxAllowedSize && $actualSize === $expectedSize) {
            return $actualSize;
        }

        $lastModified = $knownLastModified ?? $this->readLastModifiedSafe($filesystem, $relativePath);
        if ($lastModified > 0 && $lastModified >= $issuedAt) {
            try {
                $filesystem->delete($relativePath);
            } catch (Throwable) {
                // Best-effort rollback of the mismatched object written by this upload.
            }
        }

        throw new UploadValidationException('Uploaded object size does not match authorized presigned upload.', 'errors.upload_failed');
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
     *
     * @param array{exp: int, jti: string} $claims
     */
    private function claimCompletionTokenId(array $claims): void
    {
        $ttl = max(60, $claims['exp'] - time() + 60);
        if ($this->replayCache !== null) {
            $this->claimCompletionTokenIdInCache($this->replayCache, $claims['jti'], $ttl);

            return;
        }

        $this->mutateConsumedTokenFile($claims['jti'], static function (array $consumed, string $jti, int $now) use ($ttl): array {
            if (isset($consumed[$jti])) {
                throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
            }
            $consumed[$jti] = $now + $ttl;

            return $consumed;
        });
    }

    private function claimCompletionTokenIdInCache(CacheItemPoolInterface $cache, string $jti, int $ttl): void
    {
        $this->withReplayCacheLock($jti, static function () use ($cache, $jti, $ttl): void {
            $item = $cache->getItem('liveux_fm_presign_jti_' . $jti);
            if ($item->isHit()) {
                throw new FileManagerException('Direct upload completion token was already used.', 'errors.upload_failed');
            }
            $item->set(time() + $ttl);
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
     * Releases a claimed completion token ID after a failed completion so the client may retry.
     *
     * @param array{jti: string} $claims
     */
    private function releaseCompletionTokenId(array $claims): void
    {
        try {
            if ($this->replayCache !== null) {
                $this->replayCache->deleteItem('liveux_fm_presign_jti_' . $claims['jti']);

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
            $consumed = $mutator($this->readReservationsFromHandle($fp, $now), $jti, $now);
            $this->writeReservationsToHandle($fp, $consumed, self::MAX_CONSUMED_IDS_PER_SHARD);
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
        if ($bytes >= 1073741824) {
            return sprintf('%.2f GB', $bytes / 1073741824);
        }
        if ($bytes >= 1048576) {
            return sprintf('%.2f MB', $bytes / 1048576);
        }
        if ($bytes >= 1024) {
            return sprintf('%.1f KB', $bytes / 1024);
        }

        return $bytes . ' B';
    }
}
