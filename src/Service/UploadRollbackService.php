<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Service;

use DateTimeImmutable;
use DateTimeZone;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Event\FileDeletedEvent;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/**
 * Issues and verifies short-lived, single-use, user+profile+path+fingerprint-bound HMAC rollback tokens
 * for uncommitted uploads (allowing `ROLE_USER` without global delete permission to roll back
 * only files they just uploaded), and provides driver-agnostic PHP physical deletion by profile & path.
 */
final readonly class UploadRollbackService
{
    private const int MIN_TTL_SECONDS = 60;
    private const int MAX_TTL_SECONDS = 3600;
    private const int DEFAULT_TTL_SECONDS = 900;
    private const int MAX_CONSUMED_IDS_PER_SHARD = 5000;

    public function __construct(
        private ConfigProviderInterface $configProvider,
        private VolumeRegistry $volumeRegistry,
        private PathNormalizer $pathNormalizer,
        private EventDispatcherInterface $eventDispatcher,
        private FileSecurityGuard $securityGuard = new FileSecurityGuard(),
        private FileManagerAuthorizer $authorizer = new FileManagerAuthorizer(),
        private DynamicPathResolver $pathResolver = new DynamicPathResolver(),
        private ?StorageQuotaChecker $quotaChecker = null,
        private ?TrashManager $trashManager = null,
        private string $signingSecret = '',
        private ?CacheItemPoolInterface $replayCache = null,
        private ?AssetUsageGuardService $usageGuard = null,
        private ?FlysystemStorageFactory $storageFactory = null,
    ) {
    }

    public function issueToken(
        ProfileConfig $profile,
        VolumeConfig $volume,
        string $relativePath,
        ?int $ttlSeconds = null,
        ?DateTimeImmutable $issuedAtDate = null,
    ): string {
        $cleanPath = $this->pathNormalizer->normalize($relativePath);
        if ($cleanPath === '') {
            throw new FileManagerException('Cannot issue rollback token for root directory.', 'errors.action_failed');
        }
        $this->securityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->securityGuard->assertNotTrashAncestor($cleanPath, $profile);

        $ttl = $ttlSeconds !== null
            ? max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, $ttlSeconds))
            : self::DEFAULT_TTL_SECONDS;
        $now = time();
        $effectiveIat = $issuedAtDate !== null ? $issuedAtDate->getTimestamp() : $now;

        $claims = [
            'p' => $profile->name,
            'v' => $volume->name,
            'path' => $cleanPath,
            'c' => $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath),
            'u' => $this->resolveCurrentUserScope($profile),
            'iat' => $effectiveIat,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
        ];

        $fingerprint = $this->probeObjectFingerprint($volume, $cleanPath);
        if (
            $fingerprint['size'] === null
            && ($fingerprint['etag'] === null || $fingerprint['etag'] === '')
            && $fingerprint['lastModified'] === null
        ) {
            throw new FileManagerException('Unable to fingerprint uploaded object for rollback token.', 'errors.upload_failed');
        }
        if ($fingerprint['size'] !== null) {
            $claims['sz'] = $fingerprint['size'];
        }
        if ($fingerprint['etag'] !== null && $fingerprint['etag'] !== '') {
            $claims['et'] = $fingerprint['etag'];
        }
        if ($fingerprint['lastModified'] !== null) {
            $claims['lm'] = $fingerprint['lastModified'];
        }

        return $this->signClaims($claims);
    }

    /**
     * Verifies a single-use HMAC rollback token and permanently deletes the uploaded file.
     *
     * @return array{deleted: bool, path: string, volume: string, profile: string}
     */
    public function rollbackByToken(string $token, ?string $expectedProfile = null): array
    {
        $claims = $this->verifyToken($token, $expectedProfile);
        $profile = $this->configProvider->getProfile($claims['p']);
        $issuedAtDate = (new DateTimeImmutable('@' . $claims['iat']))
            ->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $claims['v'], $issuedAtDate);
        $cleanPath = $this->pathNormalizer->normalize($claims['path']);
        if ($cleanPath === '') {
            throw new AccessDeniedException('Invalid rollback file path.', 'errors.access_denied');
        }

        $this->securityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->securityGuard->assertNotTrashAncestor($cleanPath, $profile);

        $currentCanonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        if (!hash_equals($claims['c'], $currentCanonical)) {
            throw new AccessDeniedException('Rollback target scope mismatch.', 'errors.access_denied');
        }

        $this->assertRollbackAuthorized($profile, $volume, $cleanPath);
        $this->usageGuard?->assertDeletable($profile, $volume, $cleanPath, false);

        $expectedFingerprint = [
            'size' => $claims['sz'] ?? null,
            'etag' => $claims['et'] ?? null,
            'lastModified' => $claims['lm'] ?? null,
        ];

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $claims['v'], $issuedAtDate);
        $claimNonce = $this->claimTokenId($claims);
        $irreversible = false;
        try {
            $deleted = $this->executePhysicalDelete(
                $profile,
                $volume,
                $filesystem,
                $cleanPath,
                true,
                $expectedFingerprint,
                $irreversible,
            );
        } catch (Throwable $e) {
            if (!$irreversible) {
                $this->releaseTokenId($claims, $claimNonce);
            }

            throw $e;
        }

        return [
            'deleted' => $deleted,
            'path' => $cleanPath,
            'volume' => $volume->name,
            'profile' => $profile->name,
        ];
    }

    /**
     * Driver-agnostic (Local / AwsS3 / R2 / MinIO / B2) physical deletion by profile name and
     * volume-relative path, honoring the profile's `user_scope` and dynamic `{user_id}` resolution.
     * Returns `true` when deleted or `false` if the file does not exist (idempotent).
     */
    public function deleteByProfilePath(
        string $profileName,
        string $relativePath,
        ?string $volumeName = null,
        bool $forcePermanent = true,
    ): bool {
        $snapshotDate = new DateTimeImmutable();
        $profile = $this->configProvider->getProfile($profileName);
        $volume = $this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $snapshotDate);
        $cleanPath = $this->pathNormalizer->normalize($relativePath);
        if ($cleanPath === '') {
            throw new FileManagerException('Cannot delete root directory.', 'errors.cannot_delete_root');
        }

        $this->securityGuard->assertAccessiblePath($cleanPath, $profile);
        $this->securityGuard->assertNotTrashAncestor($cleanPath, $profile);

        $filesystem = $this->volumeRegistry->getFilesystemWithContext($profile, $volume->name, $snapshotDate);
        $irreversible = false;

        return $this->executePhysicalDelete($profile, $volume, $filesystem, $cleanPath, $forcePermanent, null, $irreversible);
    }

    /**
     * @param array{size: ?int, etag: ?string, lastModified: ?int}|null $expectedFingerprint
     */
    private function executePhysicalDelete(
        ProfileConfig $profile,
        VolumeConfig $volume,
        FilesystemOperator $filesystem,
        string $cleanPath,
        bool $forcePermanent,
        ?array $expectedFingerprint,
        bool &$irreversible,
    ): bool {
        $canonical = $this->pathNormalizer->buildCanonicalKey($volume, $cleanPath, $profile->basePath);
        $useTrash = !$forcePermanent && $this->trashManager !== null && $this->trashManager->isEnabled($profile);

        // Run TrashManager::moveToTrash() OUTSIDE withQuotaLock() to avoid AB-BA flock() deadlocks with TrashManager::restore().
        if ($useTrash && $this->trashManager !== null) {
            $probe = $this->probeLiveObject($volume, $filesystem, $cleanPath);
            if (!$probe['exists']) {
                return false;
            }
            $this->assertFingerprintMatches($expectedFingerprint, $probe);
            $trashEntry = $this->trashManager->moveToTrash($profile, $cleanPath, $volume->name, null, $probe['size'], false, null, $volume, $filesystem);
            $irreversible = true;
            $trashCanonical = $this->pathNormalizer->buildCanonicalKey($volume, '__trash_meta__/' . $trashEntry->id, $profile->basePath);
            $this->quotaChecker?->markQuotaAdjusted($canonical, $profile);
            $this->eventDispatcher->dispatch(new FileDeletedEvent($profile, $volume, $cleanPath, $canonical, true, $trashCanonical));

            return true;
        }

        $parentDir = PathNormalizer::dirnameUtf8($cleanPath);
        $deleted = false;
        $performDelete = function () use (
            $filesystem,
            $profile,
            $volume,
            $cleanPath,
            $canonical,
            $expectedFingerprint,
            &$deleted,
            &$irreversible,
        ): void {
            $probe = $this->probeLiveObject($volume, $filesystem, $cleanPath);
            if (!$probe['exists']) {
                return;
            }
            $this->assertFingerprintMatches($expectedFingerprint, $probe);

            $filesystem->delete($cleanPath);
            $irreversible = true;
            if ($probe['size'] !== null) {
                $this->quotaChecker?->adjustCachedUsedBytes($profile, $volume->name, -$probe['size'], $canonical, $volume);
            } else {
                $this->quotaChecker?->invalidateQuotaCache($profile, $volume->name, $volume);
            }
            $deleted = true;
        };

        if ($this->quotaChecker !== null) {
            $this->quotaChecker->withQuotaLock($profile, $volume->name, $performDelete, true, $parentDir, $volume);
        } else {
            $performDelete();
        }

        if ($deleted) {
            $this->eventDispatcher->dispatch(new FileDeletedEvent($profile, $volume, $cleanPath, $canonical, false, null));
        }

        return $deleted;
    }

    /**
     * Probes existence, size, etag, and lastModified in 1 S3 HeadObject call when possible,
     * falling back to Flysystem primitives on local/custom drivers.
     *
     * @return array{exists: bool, size: ?int, etag: ?string, lastModified: ?int}
     */
    private function probeLiveObject(VolumeConfig $volume, FilesystemOperator $filesystem, string $cleanPath): array
    {
        if (strtolower($volume->driver) === 'awss3' && $this->storageFactory !== null) {
            $head = $this->storageFactory->headS3Object($volume, $cleanPath, $filesystem);
            if ($head !== null) {
                return [
                    'exists' => $head['exists'],
                    'size' => $head['exists'] ? $head['size'] : null,
                    'etag' => $head['exists'] && $head['etag'] !== '' ? $head['etag'] : null,
                    'lastModified' => $head['exists'] && $head['lastModified'] > 0 ? $head['lastModified'] : null,
                ];
            }
        }

        if (!$filesystem->fileExists($cleanPath)) {
            return ['exists' => false, 'size' => null, 'etag' => null, 'lastModified' => null];
        }

        $size = null;
        try {
            $size = $filesystem->fileSize($cleanPath);
        } catch (Throwable) {
            $size = null;
        }

        $lastModified = null;
        try {
            $lastModified = $filesystem->lastModified($cleanPath);
        } catch (Throwable) {
            $lastModified = null;
        }

        return ['exists' => true, 'size' => $size, 'etag' => null, 'lastModified' => $lastModified];
    }

    /**
     * @return array{size: ?int, etag: ?string, lastModified: ?int}
     */
    private function probeObjectFingerprint(
        VolumeConfig $volume,
        string $cleanPath,
    ): array {
        try {
            $filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);
            $probe = $this->probeLiveObject($volume, $filesystem, $cleanPath);
            if ($probe['exists']) {
                return [
                    'size' => $probe['size'],
                    'etag' => $probe['etag'],
                    'lastModified' => $probe['lastModified'],
                ];
            }
        } catch (Throwable) {
            // Best-effort fingerprint probe on issuance.
        }

        return ['size' => null, 'etag' => null, 'lastModified' => null];
    }

    /**
     * @param array{size: ?int, etag: ?string, lastModified: ?int}|null          $expected
     * @param array{exists: bool, size: ?int, etag: ?string, lastModified: ?int} $actual
     */
    private function assertFingerprintMatches(?array $expected, array $actual): void
    {
        if ($expected === null) {
            return;
        }
        if ($expected['size'] !== null && ($actual['size'] === null || $expected['size'] !== $actual['size'])) {
            throw new AccessDeniedException('Rollback target file has been modified since upload.', 'errors.access_denied');
        }
        if ($expected['etag'] !== null && $expected['etag'] !== '' && ($actual['etag'] === null || $actual['etag'] === '' || !hash_equals($expected['etag'], $actual['etag']))) {
            throw new AccessDeniedException('Rollback target file has been replaced since upload.', 'errors.access_denied');
        }
        if ($expected['lastModified'] !== null && ($actual['lastModified'] === null || $expected['lastModified'] !== $actual['lastModified'])) {
            throw new AccessDeniedException('Rollback target file timestamp changed since upload.', 'errors.access_denied');
        }
    }

    private function assertRollbackAuthorized(ProfileConfig $profile, VolumeConfig $volume, string $cleanPath): void
    {
        if ($profile->getPermissionRule('upload') === false) {
            throw new AccessDeniedException('Upload rollback is not permitted on this profile.', 'errors.access_denied');
        }

        $parentDir = PathNormalizer::dirnameUtf8($cleanPath);
        if (
            !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, $cleanPath, $volume->name)
            || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, $cleanPath, $volume->name)
            || ($parentDir === '' && (
                !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::VIEW, '', $volume->name)
                || !$this->authorizer->isPathAndAncestorsGranted($profile, FileManagerPermissions::UPLOAD, '', $volume->name)
            ))
        ) {
            throw new AccessDeniedException('Access denied.', 'errors.access_denied');
        }
    }

    /**
     * @param array{p: string, v: string, path: string, c: string, u: string, iat: int, exp: int, jti: string, sz?: int, et?: string, lm?: int} $claims
     */
    private function signClaims(array $claims): string
    {
        $payload = rtrim(strtr(base64_encode((string) json_encode($claims, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payload, $this->resolveSigningKey());

        return $payload . '.' . $sig;
    }

    /**
     * @return array{p: string, v: string, path: string, c: string, u: string, iat: int, exp: int, jti: string, sz?: int, et?: string, lm?: int}
     */
    private function verifyToken(string $token, ?string $expectedProfile): array
    {
        $claims = $this->decodeSignedToken($token);
        if (!$this->hasValidClaimShape($claims)) {
            throw new AccessDeniedException('Malformed upload rollback token.', 'errors.access_denied');
        }

        /** @var array{p: string, v: string, path: string, c: string, u: string, iat: int, exp: int, jti: string, sz?: int, et?: string, lm?: int} $claims */
        if ($expectedProfile !== null && $claims['p'] !== $expectedProfile) {
            throw new AccessDeniedException('Upload rollback profile mismatch.', 'errors.access_denied');
        }

        $profile = $this->configProvider->getProfile($claims['p']);
        if (!hash_equals($this->resolveCurrentUserScope($profile), $claims['u'])) {
            throw new AccessDeniedException('Upload rollback user context mismatch.', 'errors.access_denied');
        }

        if ($claims['exp'] < time()) {
            throw new FileManagerException('Upload rollback token has expired.', 'errors.rollback_token_expired');
        }

        return $claims;
    }

    private function decodeSignedToken(string $token): mixed
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '' || preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) !== 1) {
            throw new AccessDeniedException('Invalid upload rollback token.', 'errors.access_denied');
        }

        $expectedSig = hash_hmac('sha256', $parts[0], $this->resolveSigningKey());
        if (!hash_equals($expectedSig, $parts[1])) {
            throw new AccessDeniedException('Invalid upload rollback token signature.', 'errors.access_denied');
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if (!is_string($decoded)) {
            throw new AccessDeniedException('Malformed upload rollback token.', 'errors.access_denied');
        }

        return json_decode($decoded, true);
    }

    private function hasValidClaimShape(mixed $claims): bool
    {
        return is_array($claims)
            && is_string($claims['p'] ?? null)
            && $claims['p'] !== ''
            && is_string($claims['v'] ?? null)
            && $claims['v'] !== ''
            && is_string($claims['path'] ?? null)
            && $claims['path'] !== ''
            && is_string($claims['c'] ?? null)
            && $claims['c'] !== ''
            && is_string($claims['u'] ?? null)
            && is_int($claims['iat'] ?? null)
            && is_int($claims['exp'] ?? null)
            && $claims['iat'] > 0
            && $claims['iat'] <= $claims['exp']
            && ($claims['exp'] - $claims['iat']) <= (self::MAX_TTL_SECONDS + 3720)
            && is_string($claims['jti'] ?? null)
            && preg_match('/^[a-f0-9]{32}$/', $claims['jti']) === 1
            && (!array_key_exists('sz', $claims) || (is_int($claims['sz']) && $claims['sz'] >= 0))
            && (!array_key_exists('et', $claims) || is_string($claims['et']))
            && (!array_key_exists('lm', $claims) || is_int($claims['lm']));
    }

    /**
     * @param array{exp: int, jti: string} $claims
     */
    private function claimTokenId(array $claims): string
    {
        $jti = $claims['jti'];
        $ttl = max(60, ($claims['exp'] - time()) + 60);
        $nonce = bin2hex(random_bytes(8));

        if ($this->replayCache !== null) {
            $cacheKey = 'liveux_fm_rb_jti_' . $jti;
            $this->withReplayCacheLock($jti, function () use ($cacheKey, $ttl, $nonce): void {
                $item = $this->replayCache->getItem($cacheKey);
                if ($item->isHit()) {
                    throw new AccessDeniedException('Upload rollback token has already been used.', 'errors.access_denied');
                }
                $item->set($nonce);
                $item->expiresAfter($ttl);
                if (!$this->replayCache->save($item)) {
                    throw new FileManagerException('Unable to persist upload rollback token state.', 'errors.action_failed');
                }
            });

            return $nonce;
        }

        $scopedKey = $jti . ':' . $nonce;
        $this->mutateConsumedTokenFile($jti, static function (array $consumed, string $tokenId, int $now) use ($ttl, $scopedKey): array {
            $prefix = $tokenId . ':';
            foreach ($consumed as $existingKey => $_exp) {
                if (str_starts_with($existingKey, $prefix)) {
                    throw new AccessDeniedException('Upload rollback token has already been used.', 'errors.access_denied');
                }
            }
            $consumed[$scopedKey] = $now + $ttl;

            return $consumed;
        }, [$scopedKey]);

        return $nonce;
    }

    /**
     * @param array{exp: int, jti: string} $claims
     */
    private function releaseTokenId(array $claims, string $claimNonce): void
    {
        $jti = $claims['jti'];
        if ($this->replayCache !== null) {
            $cacheKey = 'liveux_fm_rb_jti_' . $jti;
            try {
                $this->withReplayCacheLock($jti, function () use ($cacheKey, $claimNonce): void {
                    $item = $this->replayCache->getItem($cacheKey);
                    if ($item->isHit() && $item->get() === $claimNonce) {
                        $this->replayCache->deleteItem($cacheKey);
                    }
                });
            } catch (Throwable) {
                // Best-effort rollback of replay marker on transient failure.
            }

            return;
        }

        $scopedKey = $jti . ':' . $claimNonce;
        try {
            $this->mutateConsumedTokenFile($jti, static function (array $consumed) use ($scopedKey): array {
                unset($consumed[$scopedKey]);

                return $consumed;
            });
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    private function withReplayCacheLock(string $jti, callable $callback): void
    {
        $dir = PrivateTempDirectory::resolve('liveux_fm_rollback', true);
        $lockFile = $dir !== null ? $dir . DIRECTORY_SEPARATOR . 'cache_' . substr($jti, 0, 2) . '.lock' : null;
        $fp = $lockFile !== null && !is_link($lockFile) ? @fopen($lockFile, 'c+') : false;
        if (!is_resource($fp)) {
            throw new FileManagerException('Unable to open upload rollback lock store.', 'errors.action_failed');
        }

        try {
            if (!@flock($fp, LOCK_EX)) {
                throw new FileManagerException('Unable to acquire upload rollback lock.', 'errors.action_failed');
            }
            try {
                $callback();
            } finally {
                @flock($fp, LOCK_UN);
            }
        } finally {
            fclose($fp);
        }
    }

    /**
     * @param callable(array<string, int>, string, int): array<string, int> $mutator
     * @param list<string>                                                  $protectedKeys
     */
    private function mutateConsumedTokenFile(string $jti, callable $mutator, array $protectedKeys = []): void
    {
        $dir = PrivateTempDirectory::resolve('liveux_fm_rollback', true);
        $file = $dir !== null ? $dir . DIRECTORY_SEPARATOR . 'jti_' . substr($jti, 0, 2) . '.json' : null;
        $fp = $file !== null && !is_link($file) ? @fopen($file, 'c+') : false;
        if (!is_resource($fp)) {
            throw new FileManagerException('Unable to open upload rollback token store.', 'errors.action_failed');
        }

        try {
            if (!@flock($fp, LOCK_EX)) {
                throw new FileManagerException('Unable to lock upload rollback token store.', 'errors.action_failed');
            }
            $now = time();
            $consumed = $mutator(CloudPathReservationStore::readFromHandle($fp, $now), $jti, $now);
            CloudPathReservationStore::writeToHandle($fp, $consumed, self::MAX_CONSUMED_IDS_PER_SHARD, $protectedKeys);
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    private function resolveCurrentUserScope(ProfileConfig $profile): string
    {
        $userId = $this->pathResolver->getCurrentUserId();
        if (!$profile->isUserScopeEnabled()) {
            return 'u:' . $userId;
        }

        $scopeKey = $this->pathResolver->getCurrentUserKeyForProfile($profile) ?? '__bypass__';

        return 'u:' . $userId . '|s:' . $scopeKey;
    }

    private function resolveSigningKey(): string
    {
        if ($this->signingSecret !== '') {
            return 'liveux_fm_rollback::' . $this->signingSecret;
        }

        throw new RuntimeException('UploadRollbackService requires a non-empty signing secret.');
    }
}
