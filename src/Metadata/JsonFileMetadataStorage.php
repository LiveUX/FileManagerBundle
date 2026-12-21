<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Metadata;

use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Normalizer;
use RuntimeException;
use Symfony\Contracts\Service\ResetInterface;

final class JsonFileMetadataStorage implements FolderMetadataStorageInterface, ResetInterface
{
    /**
     * Raw decoded JSON entries kept unhydrated until individual keys are requested.
     *
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $rawCache = null;

    /**
     * Lazily hydrated FolderMetadata instances keyed by NFC canonical key.
     *
     * @var array<string, FolderMetadata>
     */
    private array $hydratedCache = [];

    private bool $allHydrated = false;

    private bool $rawHasNonAsciiKeys = false;

    public function __construct(
        private readonly string $filePath,
    ) {
    }

    public function evict(string $canonicalKey): void
    {
        $nfc = UnicodeHelper::toNfc($canonicalKey);
        unset($this->hydratedCache[$canonicalKey], $this->hydratedCache[$nfc]);
        $this->rawCache = null;
        $this->allHydrated = false;
        $this->rawHasNonAsciiKeys = false;
    }

    public function reset(): void
    {
        $this->rawCache = null;
        $this->hydratedCache = [];
        $this->allHydrated = false;
        $this->rawHasNonAsciiKeys = false;
    }

    public function get(string $canonicalKey): FolderMetadata
    {
        $raw = $this->loadRawCache();
        if ($raw === []) {
            return FolderMetadata::empty();
        }
        if (isset($raw[$canonicalKey])) {
            return $this->hydratedCache[$canonicalKey] ??= FolderMetadata::fromArray($raw[$canonicalKey]);
        }
        if (!$this->rawHasNonAsciiKeys || UnicodeHelper::isPrintableAscii($canonicalKey)) {
            return FolderMetadata::empty();
        }

        $nfcKey = UnicodeHelper::toNfc($canonicalKey);
        if ($nfcKey === $canonicalKey || !isset($raw[$nfcKey])) {
            return FolderMetadata::empty();
        }

        return $this->hydratedCache[$nfcKey] ??= FolderMetadata::fromArray($raw[$nfcKey]);
    }

    /**
     * @return array<string, FolderMetadata>
     */
    public function getByPrefix(string $canonicalPrefix): array
    {
        $canonicalPrefix = UnicodeHelper::toNfc($canonicalPrefix);
        $childPrefix = self::buildChildPrefix($canonicalPrefix);
        $raw = $this->loadRawCache();
        $result = [];
        foreach ($raw as $key => $entry) {
            $keyStr = (string) $key;
            if ($keyStr === $canonicalPrefix || str_starts_with($keyStr, $childPrefix)) {
                $result[$keyStr] = $this->hydratedCache[$keyStr] ??= FolderMetadata::fromArray($entry);
            }
        }

        return $result;
    }

    public function all(): array
    {
        $raw = $this->loadRawCache();
        if (!$this->allHydrated) {
            foreach ($raw as $key => $entry) {
                if (!isset($this->hydratedCache[$key])) {
                    $this->hydratedCache[$key] = FolderMetadata::fromArray($entry);
                }
            }
            $this->allHydrated = true;
        }

        return $this->hydratedCache;
    }

    public function save(string $canonicalKey, FolderMetadata $metadata): void
    {
        if ($metadata->isEmpty() && $this->hasNoPersistedMetadataFiles()) {
            return;
        }
        $canonicalKey = UnicodeHelper::toNfc($canonicalKey);
        $this->mutateLocked(static function (array $all) use ($canonicalKey, $metadata): ?array {
            if ($metadata->isEmpty()) {
                if (!isset($all[$canonicalKey])) {
                    return null;
                }
                unset($all[$canonicalKey]);

                return $all;
            }

            $all[$canonicalKey] = $metadata->toArray();

            return $all;
        });
    }

    /**
     * Atomically applies a batch of metadata writes under a single file lock and rewrite,
     * preventing O(N²) disk I/O during filtered folder copies and clones.
     *
     * @param array<string, FolderMetadata> $entries
     */
    public function saveMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $normalized = [];
        $allEmpty = true;
        foreach ($entries as $rawKey => $meta) {
            $normalized[UnicodeHelper::toNfc((string) $rawKey)] = $meta;
            if (!$meta->isEmpty()) {
                $allEmpty = false;
            }
        }

        if ($allEmpty && $this->hasNoPersistedMetadataFiles()) {
            return;
        }

        $this->mutateLocked(static function (array $all) use ($normalized): ?array {
            $changed = false;
            foreach ($normalized as $canonicalKey => $metadata) {
                if ($metadata->isEmpty()) {
                    if (isset($all[$canonicalKey])) {
                        unset($all[$canonicalKey]);
                        $changed = true;
                    }
                    continue;
                }
                $all[$canonicalKey] = $metadata->toArray();
                $changed = true;
            }

            return $changed ? $all : null;
        });
    }

    public function delete(string $canonicalKey): void
    {
        $this->deleteMany([$canonicalKey]);
    }

    /**
     * Atomically deletes one or more canonical keys (and their descendant prefixes)
     * under a single file lock and rewrite.
     *
     * @param list<string> $canonicalKeys
     * @param list<string> $exactCanonicalKeys
     */
    public function deleteMany(array $canonicalKeys, array $exactCanonicalKeys = []): void
    {
        $targets = [];
        foreach ($canonicalKeys as $rawKey) {
            $nfc = UnicodeHelper::toNfc($rawKey);
            if ($nfc !== '') {
                $targets[$nfc] = self::buildChildPrefix($nfc);
            }
        }
        $exactTargets = [];
        foreach ($exactCanonicalKeys as $rawKey) {
            $nfc = UnicodeHelper::toNfc($rawKey);
            if ($nfc !== '' && !isset($targets[$nfc])) {
                $exactTargets[$nfc] = true;
            }
        }
        if ($targets === [] && $exactTargets === []) {
            return;
        }
        if ($this->hasNoPersistedMetadataFiles()) {
            return;
        }

        $this->mutateLocked(static function (array $all) use ($targets, $exactTargets): ?array {
            $changed = false;

            foreach (array_keys($exactTargets) as $exactKey) {
                $exactKeyStr = (string) $exactKey;
                if (array_key_exists($exactKeyStr, $all)) {
                    unset($all[$exactKeyStr]);
                    $changed = true;
                }
            }

            if ($targets === [] || $all === []) {
                return $changed ? $all : null;
            }

            $slashTargets = [];
            $specialTargets = [];
            foreach ($targets as $targetKey => $prefix) {
                $targetKeyStr = (string) $targetKey;
                if (!str_ends_with($targetKeyStr, '/') && !str_ends_with($targetKeyStr, '::')) {
                    $slashTargets[$targetKeyStr] = true;
                } else {
                    $specialTargets[$targetKeyStr] = $prefix;
                }
            }

            foreach (array_keys($all) as $key) {
                $keyStr = (string) $key;
                $matched = false;
                if ($slashTargets !== []) {
                    $cursor = $keyStr;
                    while (true) {
                        if (isset($slashTargets[$cursor])) {
                            $matched = true;
                            break;
                        }
                        $pos = strrpos($cursor, '/');
                        if ($pos === false) {
                            break;
                        }
                        $cursor = substr($cursor, 0, $pos);
                    }
                }
                if (!$matched && $specialTargets !== []) {
                    foreach ($specialTargets as $targetKey => $prefix) {
                        if ($keyStr === (string) $targetKey || str_starts_with($keyStr, $prefix)) {
                            $matched = true;
                            break;
                        }
                    }
                }
                if ($matched) {
                    unset($all[$keyStr]);
                    $changed = true;
                }
            }

            return $changed ? $all : null;
        });
    }

    public function relocatePrefix(string $oldCanonicalPrefix, string $newCanonicalPrefix): void
    {
        $oldCanonicalPrefix = UnicodeHelper::toNfc($oldCanonicalPrefix);
        $newCanonicalPrefix = UnicodeHelper::toNfc($newCanonicalPrefix);
        if ($oldCanonicalPrefix === $newCanonicalPrefix || $this->hasNoPersistedMetadataFiles()) {
            return;
        }

        $this->mutateLocked(static function (array $all) use ($oldCanonicalPrefix, $newCanonicalPrefix): ?array {
            $oldChildPrefix = self::buildChildPrefix($oldCanonicalPrefix);
            $newChildPrefix = self::buildChildPrefix($newCanonicalPrefix);
            $updated = [];
            $changed = false;

            foreach ($all as $key => $meta) {
                $keyStr = (string) $key;
                if ($keyStr === $oldCanonicalPrefix) {
                    $updated[$newCanonicalPrefix] = $meta;
                    $changed = true;
                } elseif (str_starts_with($keyStr, $oldChildPrefix)) {
                    $relSuffix = substr($keyStr, strlen($oldChildPrefix));
                    $updated[$newChildPrefix . $relSuffix] = $meta;
                    $changed = true;
                } elseif ($keyStr === $newCanonicalPrefix || str_starts_with($keyStr, $newChildPrefix)) {
                    $changed = true;
                } else {
                    $updated[$keyStr] = $meta;
                }
            }

            return $changed ? $updated : null;
        });
    }

    /**
     * Relocates multiple canonical prefixes in a single locked read-modify-write cycle
     * (prevents O(N) full JSON lock/parse/encode/rename storms during bulk moves & soft-deletes).
     *
     * @param list<array{0: string, 1: string}|array{old: string, new: string}> $oldToNewPrefixes
     */
    public function relocatePrefixes(array $oldToNewPrefixes): void
    {
        $normalized = [];
        foreach ($oldToNewPrefixes as $pair) {
            $rawOld = (string) ($pair['old'] ?? $pair[0] ?? '');
            $rawNew = (string) ($pair['new'] ?? $pair[1] ?? '');
            $old = UnicodeHelper::toNfc($rawOld);
            $new = UnicodeHelper::toNfc($rawNew);
            if ($old !== '' && $new !== '' && $old !== $new) {
                $normalized[] = [
                    'old' => $old,
                    'oldChild' => self::buildChildPrefix($old),
                    'new' => $new,
                    'newChild' => self::buildChildPrefix($new),
                    'exact' => ($pair['exact'] ?? false) === true,
                ];
            }
        }
        if ($normalized === [] || $this->hasNoPersistedMetadataFiles()) {
            return;
        }

        $this->mutateLocked(function (array $all) use ($normalized): ?array {
            $state = $all;
            $changed = $this->applyRelocationRules($state, $normalized);

            return $changed ? $state : null;
        });
    }

    /**
     * @param array<string, array<string, mixed>>                                                    $state
     * @param list<array{old: string, oldChild: string, new: string, newChild: string, exact: bool}> $normalized
     */
    private function applyRelocationRules(array &$state, array $normalized): bool
    {
        $changed = false;
        /** @var array<string, array{old: string, oldChild: string, new: string, newChild: string}> $batchOldMap */
        $batchOldMap = [];
        /** @var array<string, true> $batchNewSet */
        $batchNewSet = [];
        /** @var array<string, true> $batchPrefixes */
        $batchPrefixes = [];
        /** @var array<string, true> $batchAncestors */
        $batchAncestors = [];

        $flushPrefixBatch = function () use (&$state, &$changed, &$batchOldMap, &$batchNewSet, &$batchPrefixes, &$batchAncestors): void {
            if ($batchOldMap === []) {
                return;
            }
            if ($this->applyDisjointPrefixBatch($state, $batchOldMap, $batchNewSet)) {
                $changed = true;
            }
            $batchOldMap = [];
            $batchNewSet = [];
            $batchPrefixes = [];
            $batchAncestors = [];
        };

        foreach ($normalized as $rule) {
            if ($rule['exact']) {
                $flushPrefixBatch();
                if (array_key_exists($rule['old'], $state)) {
                    $state[$rule['new']] = $state[$rule['old']];
                    unset($state[$rule['old']]);
                    $changed = true;
                } elseif (array_key_exists($rule['new'], $state)) {
                    unset($state[$rule['new']]);
                    $changed = true;
                }
                continue;
            }

            $oldPrefix = $rule['old'];
            $newPrefix = $rule['new'];
            $isSlashPrefix = !str_ends_with($oldPrefix, '/') && !str_ends_with($oldPrefix, '::')
                && !str_ends_with($newPrefix, '/') && !str_ends_with($newPrefix, '::');
            if (!$isSlashPrefix) {
                $flushPrefixBatch();
                if ($this->applySinglePrefixRule($state, $rule)) {
                    $changed = true;
                }
                continue;
            }

            if (
                $this->prefixOverlapsBatch($oldPrefix, $batchPrefixes, $batchAncestors)
                || $this->prefixOverlapsBatch($newPrefix, $batchPrefixes, $batchAncestors)
                || str_starts_with($newPrefix, $rule['oldChild'])
                || str_starts_with($oldPrefix, $rule['newChild'])
            ) {
                $flushPrefixBatch();
            }

            if (str_starts_with($newPrefix, $rule['oldChild']) || str_starts_with($oldPrefix, $rule['newChild'])) {
                if ($this->applySinglePrefixRule($state, $rule)) {
                    $changed = true;
                }
                continue;
            }

            $batchOldMap[$oldPrefix] = [
                'old' => $oldPrefix,
                'oldChild' => $rule['oldChild'],
                'new' => $newPrefix,
                'newChild' => $rule['newChild'],
            ];
            $batchNewSet[$newPrefix] = true;
            $this->registerPrefixInBatch($oldPrefix, $batchPrefixes, $batchAncestors);
            $this->registerPrefixInBatch($newPrefix, $batchPrefixes, $batchAncestors);
        }

        $flushPrefixBatch();

        return $changed;
    }

    /**
     * @param array<string, array<string, mixed>>                                                $state
     * @param array<string, array{old: string, oldChild: string, new: string, newChild: string}> $batchOldMap
     * @param array<string, true>                                                                $batchNewSet
     */
    private function applyDisjointPrefixBatch(array &$state, array $batchOldMap, array $batchNewSet): bool
    {
        $next = [];
        $batchChanged = false;

        foreach ($state as $key => $meta) {
            $keyStr = (string) $key;
            $matchedOld = null;
            $matchedNew = false;
            $cursor = $keyStr;
            while (true) {
                if (isset($batchOldMap[$cursor])) {
                    $matchedOld = $batchOldMap[$cursor];
                    break;
                }
                if (isset($batchNewSet[$cursor])) {
                    $matchedNew = true;
                    break;
                }
                $pos = strrpos($cursor, '/');
                if ($pos === false) {
                    break;
                }
                $cursor = substr($cursor, 0, $pos);
            }

            if ($matchedOld !== null) {
                $newKey = $keyStr === $matchedOld['old']
                    ? $matchedOld['new']
                    : $matchedOld['newChild'] . substr($keyStr, strlen($matchedOld['oldChild']));
                $next[$newKey] = $meta;
                $batchChanged = true;
            } elseif ($matchedNew) {
                $batchChanged = true;
            } else {
                $next[$keyStr] = $meta;
            }
        }

        if ($batchChanged) {
            $state = $next;
        }

        return $batchChanged;
    }

    /**
     * @param array<string, array<string, mixed>>                                              $state
     * @param array{old: string, oldChild: string, new: string, newChild: string, exact: bool} $rule
     */
    private function applySinglePrefixRule(array &$state, array $rule): bool
    {
        $next = [];
        $ruleChanged = false;
        foreach ($state as $key => $meta) {
            $keyStr = (string) $key;
            if ($keyStr === $rule['old']) {
                $next[$rule['new']] = $meta;
                $ruleChanged = true;
            } elseif (str_starts_with($keyStr, $rule['oldChild'])) {
                $relSuffix = substr($keyStr, strlen($rule['oldChild']));
                $next[$rule['newChild'] . $relSuffix] = $meta;
                $ruleChanged = true;
            } elseif ($keyStr === $rule['new'] || str_starts_with($keyStr, $rule['newChild'])) {
                $ruleChanged = true;
            } else {
                $next[$keyStr] = $meta;
            }
        }
        if ($ruleChanged) {
            $state = $next;
        }

        return $ruleChanged;
    }

    /**
     * @param array<string, true> $batchPrefixes
     * @param array<string, true> $batchAncestors
     */
    private function prefixOverlapsBatch(string $prefix, array $batchPrefixes, array $batchAncestors): bool
    {
        if (isset($batchAncestors[$prefix])) {
            return true;
        }
        $cursor = $prefix;
        while (true) {
            if (isset($batchPrefixes[$cursor])) {
                return true;
            }
            $pos = strrpos($cursor, '/');
            if ($pos === false) {
                break;
            }
            $cursor = substr($cursor, 0, $pos);
        }

        return false;
    }

    /**
     * @param array<string, true> $batchPrefixes
     * @param array<string, true> $batchAncestors
     */
    private function registerPrefixInBatch(string $prefix, array &$batchPrefixes, array &$batchAncestors): void
    {
        $batchPrefixes[$prefix] = true;
        $cursor = $prefix;
        while (($pos = strrpos($cursor, '/')) !== false) {
            $cursor = substr($cursor, 0, $pos);
            if ($cursor !== '') {
                $batchAncestors[$cursor] = true;
            }
        }
    }

    public function copyPrefix(string $sourceCanonicalPrefix, string $targetCanonicalPrefix): void
    {
        $sourceCanonicalPrefix = UnicodeHelper::toNfc($sourceCanonicalPrefix);
        $targetCanonicalPrefix = UnicodeHelper::toNfc($targetCanonicalPrefix);
        if ($sourceCanonicalPrefix === $targetCanonicalPrefix || $this->hasNoPersistedMetadataFiles()) {
            return;
        }

        $this->mutateLocked(static function (array $all) use ($sourceCanonicalPrefix, $targetCanonicalPrefix): ?array {
            $sourceChildPrefix = self::buildChildPrefix($sourceCanonicalPrefix);
            $targetChildPrefix = self::buildChildPrefix($targetCanonicalPrefix);
            $updated = [];
            $copied = [];
            $changed = false;

            foreach ($all as $key => $meta) {
                $keyStr = (string) $key;
                if ($keyStr === $targetCanonicalPrefix || str_starts_with($keyStr, $targetChildPrefix)) {
                    $changed = true;
                } else {
                    $updated[$keyStr] = $meta;
                }

                if ($keyStr === $sourceCanonicalPrefix) {
                    $copied[$targetCanonicalPrefix] = $meta;
                    $changed = true;
                } elseif (str_starts_with($keyStr, $sourceChildPrefix)) {
                    $relSuffix = substr($keyStr, strlen($sourceChildPrefix));
                    $copied[$targetChildPrefix . $relSuffix] = $meta;
                    $changed = true;
                }
            }

            if (!$changed) {
                return null;
            }

            foreach ($copied as $dstKey => $meta) {
                $updated[(string) $dstKey] = $meta;
            }

            return $updated;
        });
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadRawCache(): array
    {
        if ($this->rawCache !== null) {
            return $this->rawCache;
        }

        $this->rawHasNonAsciiKeys = false;
        $this->rawCache = $this->readRawFromDisk();
        $this->hydratedCache = [];
        $this->allHydrated = false;

        return $this->rawCache;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function readRawFromDisk(): array
    {
        if (!is_file($this->filePath)) {
            return [];
        }

        $lockPath = $this->filePath . '.lock';
        $lockFp = is_file($lockPath) ? @fopen($lockPath, 'rb') : @fopen($lockPath, 'c+b');
        if ($lockFp !== false) {
            @flock($lockFp, LOCK_SH);
        }

        try {
            $raw = @file_get_contents($this->filePath);
        } finally {
            if ($lockFp !== false) {
                @flock($lockFp, LOCK_UN);
                fclose($lockFp);
            }
        }

        if (!is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return $this->normalizeDecodedKeys($decoded);
    }

    /**
     * @param array<mixed, mixed> $decoded
     *
     * @return array<string, array<string, mixed>>
     */
    private function normalizeDecodedKeys(array $decoded): array
    {
        $canCheckNfc = class_exists(Normalizer::class);
        $result = [];
        foreach ($decoded as $key => $entry) {
            if (is_array($entry)) {
                /** @var array<string, mixed> $entry */
                $result[$this->normalizeStoredKey((string) $key, $canCheckNfc)] = $entry;
            }
        }

        return $result;
    }

    /**
     * Keys are persisted already NFC-normalized, so the ICU quick-check (`isNormalized`) avoids a full
     * `Normalizer::normalize()` allocation per key on every metadata.json read.
     */
    private function normalizeStoredKey(string $key, bool $canCheckNfc): string
    {
        if (UnicodeHelper::isPrintableAscii($key)) {
            return $key;
        }
        $this->rawHasNonAsciiKeys = true;
        if ($canCheckNfc && Normalizer::isNormalized($key, Normalizer::FORM_C)) {
            return $key;
        }

        return UnicodeHelper::toNfc($key);
    }

    /**
     * Holds an exclusive file lock across the full read-modify-write cycle to avoid lost updates.
     *
     * @param callable(array<string, array<string, mixed>>): (array<string, array<string, mixed>>|null) $mutator
     */
    private function mutateLocked(callable $mutator): void
    {
        $dir = \dirname($this->filePath);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException(sprintf('Unable to create metadata directory "%s".', $dir));
        }

        $lockFp = @fopen($this->filePath . '.lock', 'c+b');
        if ($lockFp === false) {
            throw new RuntimeException(sprintf('Unable to open metadata lock file "%s.lock".', $this->filePath));
        }

        try {
            if (!flock($lockFp, LOCK_EX)) {
                throw new RuntimeException(sprintf('Unable to acquire exclusive lock on "%s.lock".', $this->filePath));
            }

            $current = $this->readCurrentRawUnderLock();
            $next = $mutator($current);
            if ($next === null) {
                if ($this->rawCache !== $current) {
                    $this->rawHasNonAsciiKeys = self::hasNonAsciiKeys($current);
                    $this->rawCache = $current;
                    $this->hydratedCache = [];
                    $this->allHydrated = false;
                }

                return;
            }

            // Compact JSON (no pretty-print) shrinks metadata.json writes/reads; legacy pretty files still decode.
            $json = json_encode($next, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json)) {
                throw new RuntimeException('Failed to encode metadata JSON payload.');
            }
            $this->writeAtomically($json);

            $this->rawHasNonAsciiKeys = self::hasNonAsciiKeys($next);
            $this->rawCache = $next;
            $this->hydratedCache = [];
            $this->allHydrated = false;
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * @param array<string, mixed> $entries
     */
    private static function hasNonAsciiKeys(array $entries): bool
    {
        foreach (array_keys($entries) as $key) {
            if (!UnicodeHelper::isPrintableAscii((string) $key)) {
                return true;
            }
        }

        return false;
    }

    private function hasNoPersistedMetadataFiles(): bool
    {
        if (!is_file($this->filePath) && !is_file($this->filePath . '.lock')) {
            $this->rawHasNonAsciiKeys = false;
            $this->rawCache = [];
            $this->hydratedCache = [];
            $this->allHydrated = false;

            return true;
        }

        return false;
    }

    /**
     * Fails closed instead of wiping existing metadata if the file exists but cannot be read or decoded.
     *
     * @return array<string, array<string, mixed>>
     */
    private function readCurrentRawUnderLock(): array
    {
        if (!is_file($this->filePath)) {
            return [];
        }

        $raw = @file_get_contents($this->filePath);
        if ($raw === false) {
            throw new RuntimeException(sprintf('Unable to read existing metadata file "%s".', $this->filePath));
        }
        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new RuntimeException(sprintf('Refusing to overwrite unreadable or corrupt metadata JSON file "%s".', $this->filePath));
        }

        return $this->normalizeDecodedKeys($decoded);
    }

    private function writeAtomically(string $json): void
    {
        $tmpPath = $this->filePath . '.tmp.' . bin2hex(random_bytes(4));
        $written = @file_put_contents($tmpPath, $json, LOCK_EX);
        if ($written === false || $written !== strlen($json)) {
            @unlink($tmpPath);

            throw new RuntimeException(sprintf('Unable to write metadata temporary file "%s".', $tmpPath));
        }
        @chmod($tmpPath, 0600);

        if (!@rename($tmpPath, $this->filePath)) {
            // Windows fallback when target is transiently read-locked by another process.
            $copied = @copy($tmpPath, $this->filePath);
            @unlink($tmpPath);
            if (!$copied) {
                throw new RuntimeException(sprintf('Unable to persist metadata file "%s".', $this->filePath));
            }
        }
    }

    private static function buildChildPrefix(string $canonicalPrefix): string
    {
        return PathNormalizer::buildCanonicalChildPrefix($canonicalPrefix);
    }
}
