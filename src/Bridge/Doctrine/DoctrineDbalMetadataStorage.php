<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Bridge\Doctrine;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableExistsException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Table;
use Doctrine\Persistence\ManagerRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadata;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

/**
 * Zero-ORM-mapping Doctrine DBAL metadata storage for multi-server / Docker / Kubernetes deployments.
 *
 * Activated automatically when `liveux_file_manager.defaults.metadata.driver: 'doctrine'` is configured.
 * Stores folder appearance (color, icon, pinned) and file editorial metadata (alt, title, caption, tags, focalPoint)
 * in a portable DBAL table (`liveux_fm_metadata` by default) compatible with MySQL, MariaDB, PostgreSQL, and SQLite.
 */
final class DoctrineDbalMetadataStorage implements FolderMetadataStorageInterface, ResetInterface
{
    private const int MAX_ITEM_CACHE_ENTRIES = 16384;
    private const int ITEM_CACHE_TRIM_KEEP = 8192;

    /**
     * @var array<string, FolderMetadata>|null
     */
    private ?array $memoryCache = null;

    /**
     * Bounded per-key lookup cache so single `get()` calls execute indexed `key_hash = :hash` queries
     * without scanning and decoding the entire table into memory.
     *
     * @var array<string, FolderMetadata>
     */
    private array $itemCache = [];

    private bool $tableVerified = false;
    private readonly string $tableName;

    /**
     * @var WeakMap<Connection, bool>|null
     */
    private ?WeakMap $legacyMysqlSyntaxCache = null;

    public function __construct(
        private readonly ?object $doctrineOrConnection,
        private readonly string $connectionName = 'default',
        string $tableName = 'liveux_fm_metadata',
        private readonly bool $autoCreateTable = true,
        private readonly ?Connection $fallbackConnection = null,
        private readonly ?Connection $defaultConnection = null,
        private readonly bool $resolveViaEntityManager = false,
        private readonly ?ContainerInterface $fallbackLocator = null,
    ) {
        $cleanTable = trim($tableName);
        if (preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $cleanTable) !== 1) {
            throw new RuntimeException(sprintf('Invalid metadata table name "%s".', $tableName));
        }

        $this->tableName = $cleanTable;
    }

    public function get(string $canonicalKey): FolderMetadata
    {
        if ($this->memoryCache !== null) {
            if ($this->memoryCache === []) {
                return FolderMetadata::empty();
            }
            if (isset($this->memoryCache[$canonicalKey])) {
                return $this->memoryCache[$canonicalKey];
            }
            $nfcKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($canonicalKey);

            return $nfcKey !== $canonicalKey ? ($this->memoryCache[$nfcKey] ?? FolderMetadata::empty()) : FolderMetadata::empty();
        }

        if (array_key_exists($canonicalKey, $this->itemCache)) {
            return $this->itemCache[$canonicalKey];
        }

        $canonicalKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($canonicalKey);
        if (array_key_exists($canonicalKey, $this->itemCache)) {
            return $this->itemCache[$canonicalKey];
        }

        $conn = $this->getConnection();
        $this->ensureTableBeforeActiveTransaction($conn);

        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        try {
            $rawPayload = $conn->fetchOne(
                sprintf('SELECT payload FROM %s WHERE key_hash = :hash', $quotedTable),
                ['hash' => self::hashKey($canonicalKey)],
            );
            $this->tableVerified = true;
        } catch (TableNotFoundException $e) {
            if (!$this->autoCreateTable || $conn->isTransactionActive()) {
                throw $e;
            }
            $this->ensureTable($conn);
            $rawPayload = false;
        }

        $resolved = FolderMetadata::empty();
        if (is_string($rawPayload) && $rawPayload !== '') {
            $decoded = json_decode($rawPayload, true);
            if (is_array($decoded)) {
                $resolved = FolderMetadata::fromArray($decoded);
            }
        }

        if (count($this->itemCache) >= self::MAX_ITEM_CACHE_ENTRIES) {
            $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
        }
        $this->itemCache[$canonicalKey] = $resolved;

        return $resolved;
    }

    /**
     * Batch-loads multiple canonical keys into the bounded in-memory item cache in a single SQL query
     * so directory listings and tree loads execute 1 SELECT instead of N+1 queries.
     *
     * @param list<string> $canonicalKeys
     */
    public function preload(array $canonicalKeys): void
    {
        if ($canonicalKeys === [] || $this->memoryCache !== null) {
            return;
        }

        $missingByHash = [];
        foreach ($canonicalKeys as $rawKey) {
            $key = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
            if ($key === '' || array_key_exists($key, $this->itemCache)) {
                continue;
            }
            $missingByHash[self::hashKey($key)] = $key;
        }

        if ($missingByHash === []) {
            return;
        }

        $conn = $this->getConnection();
        $this->ensureTableBeforeActiveTransaction($conn);
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);

        foreach (array_chunk($missingByHash, 400, true) as $chunk) {
            $hashes = array_keys($chunk);
            $placeholders = implode(', ', array_fill(0, count($hashes), '?'));
            try {
                $rows = $conn->fetchAllAssociative(
                    sprintf('SELECT key_hash, payload FROM %s WHERE key_hash IN (%s)', $quotedTable, $placeholders),
                    $hashes,
                );
                $this->tableVerified = true;
            } catch (TableNotFoundException $e) {
                if (!$this->autoCreateTable || $conn->isTransactionActive()) {
                    throw $e;
                }
                $this->ensureTable($conn);
                foreach ($missingByHash as $canonicalKey) {
                    $this->itemCache[$canonicalKey] = FolderMetadata::empty();
                }
                if (count($this->itemCache) > self::MAX_ITEM_CACHE_ENTRIES) {
                    $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
                }

                return;
            }

            $foundHashes = [];
            foreach ($rows as $row) {
                $rowHash = (string) ($row['key_hash'] ?? '');
                $rawPayload = $row['payload'] ?? null;
                if ($rowHash === '' || !isset($chunk[$rowHash])) {
                    continue;
                }
                $canonicalKey = $chunk[$rowHash];
                $resolved = FolderMetadata::empty();
                if (is_string($rawPayload) && $rawPayload !== '') {
                    $decoded = json_decode($rawPayload, true);
                    if (is_array($decoded)) {
                        $resolved = FolderMetadata::fromArray($decoded);
                    }
                }
                $this->itemCache[$canonicalKey] = $resolved;
                $foundHashes[$rowHash] = true;
            }

            foreach ($chunk as $hash => $canonicalKey) {
                if (!isset($foundHashes[$hash])) {
                    $this->itemCache[$canonicalKey] = FolderMetadata::empty();
                }
            }

            if (count($this->itemCache) > self::MAX_ITEM_CACHE_ENTRIES) {
                $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
            }
        }
    }

    /**
     * @return array<string, FolderMetadata>
     */
    public function getByPrefix(string $canonicalPrefix): array
    {
        $canonicalPrefix = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($canonicalPrefix);
        $childPrefix = self::buildChildPrefix($canonicalPrefix);
        if ($this->memoryCache !== null) {
            $filtered = [];
            foreach ($this->memoryCache as $k => $v) {
                $kStr = (string) $k;
                if ($kStr === $canonicalPrefix || str_starts_with($kStr, $childPrefix)) {
                    $filtered[$kStr] = $v;
                }
            }

            return $filtered;
        }

        $conn = $this->getConnection();
        $this->ensureTableBeforeActiveTransaction($conn);
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        [$prefixClause, $prefixParams] = $this->buildPrefixWhere($conn, $canonicalPrefix);
        try {
            $rows = $conn->fetchAllAssociative(
                sprintf('SELECT canonical_key, payload FROM %s WHERE %s', $quotedTable, $prefixClause),
                $prefixParams,
            );
            $this->tableVerified = true;
        } catch (TableNotFoundException $e) {
            if (!$this->autoCreateTable || $conn->isTransactionActive()) {
                throw $e;
            }
            $this->ensureTable($conn);

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $rawKey = $row['canonical_key'] ?? null;
            $rawPayload = $row['payload'] ?? null;
            if (!is_string($rawKey) || $rawKey === '' || !is_string($rawPayload)) {
                continue;
            }
            $key = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
            if ($key !== $canonicalPrefix && !str_starts_with($key, $childPrefix)) {
                continue;
            }
            $decoded = json_decode($rawPayload, true);
            if (is_array($decoded)) {
                $result[$key] = FolderMetadata::fromArray($decoded);
            }
        }

        return $result;
    }

    public function all(): array
    {
        if ($this->memoryCache !== null) {
            return $this->memoryCache;
        }

        $conn = $this->getConnection();
        $this->ensureTableBeforeActiveTransaction($conn);

        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        try {
            $rows = $conn->fetchAllAssociative(sprintf('SELECT canonical_key, payload FROM %s', $quotedTable));
            $this->tableVerified = true;
        } catch (TableNotFoundException $e) {
            if (!$this->autoCreateTable || $conn->isTransactionActive()) {
                throw $e;
            }
            $this->ensureTable($conn);
            $this->memoryCache = [];

            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $key = $row['canonical_key'] ?? null;
            $rawPayload = $row['payload'] ?? null;
            if (!is_string($key) || $key === '' || !is_string($rawPayload)) {
                continue;
            }
            $nfcKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($key);
            $decoded = json_decode($rawPayload, true);
            if (is_array($decoded)) {
                $result[$nfcKey] = FolderMetadata::fromArray($decoded);
            }
        }

        $this->memoryCache = $result;

        return $result;
    }

    public function save(string $canonicalKey, FolderMetadata $metadata): void
    {
        $canonicalKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($canonicalKey);
        $conn = $this->getConnection();
        $keyHash = self::hashKey($canonicalKey);

        if ($metadata->isEmpty()) {
            $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($keyHash): void {
                $c->delete($this->quoteIdentifier($c, $this->tableName), ['key_hash' => $keyHash]);
            });
            if (count($this->itemCache) >= self::MAX_ITEM_CACHE_ENTRIES) {
                $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
            }
            $this->itemCache[$canonicalKey] = new FolderMetadata();
            if ($this->memoryCache !== null) {
                unset($this->memoryCache[$canonicalKey]);
            }

            return;
        }

        $json = json_encode($metadata->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            throw new RuntimeException('Failed to encode metadata JSON payload.');
        }

        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($quotedTable, $keyHash, $canonicalKey, $json, $now): void {
            $this->upsertRow($c, $quotedTable, $keyHash, $canonicalKey, $json, $now);
        });

        if (count($this->itemCache) >= self::MAX_ITEM_CACHE_ENTRIES) {
            $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
        }
        $this->itemCache[$canonicalKey] = $metadata;
        if ($this->memoryCache !== null) {
            $this->memoryCache[$canonicalKey] = $metadata;
        }
    }

    /**
     * Atomically persists a batch of metadata entries inside a single DBAL transaction,
     * eliminating N+1 queries and transaction-aborting duplicate-key races.
     *
     * @param array<string, FolderMetadata> $entries
     */
    public function saveMany(array $entries): void
    {
        if ($entries === []) {
            return;
        }

        $conn = $this->getConnection();
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $normalized = [];
        foreach ($entries as $rawKey => $meta) {
            $nfcKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc((string) $rawKey);
            $normalized[$nfcKey] = $meta;
        }

        $hashesToDelete = [];
        $rowsToUpsert = [];
        foreach ($normalized as $canonicalKey => $meta) {
            $canonicalKeyStr = (string) $canonicalKey;
            $keyHash = self::hashKey($canonicalKeyStr);
            if ($meta->isEmpty()) {
                $hashesToDelete[] = $keyHash;
                continue;
            }
            $json = json_encode($meta->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                throw new RuntimeException('Failed to encode metadata JSON payload.');
            }
            $rowsToUpsert[] = [
                'key_hash' => $keyHash,
                'canonical_key' => $canonicalKeyStr,
                'payload' => $json,
                'updated_at' => $now,
            ];
        }

        $platform = $conn->getDatabasePlatform();
        $supportsMultiRowUpsert = $platform instanceof PostgreSQLPlatform
            || $platform instanceof SQLitePlatform
            || $platform instanceof AbstractMySQLPlatform;
        $singleStatement = (($rowsToUpsert !== [] ? 1 : 0) + ($hashesToDelete !== [] ? 1 : 0)) <= 1
            && (count($rowsToUpsert) <= 1 || ($supportsMultiRowUpsert && count($rowsToUpsert) <= 100))
            && count($hashesToDelete) <= 400;

        $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($rowsToUpsert, $hashesToDelete, $quotedTable, $singleStatement): void {
            $apply = function (Connection $tx) use ($rowsToUpsert, $hashesToDelete, $quotedTable): void {
                if ($rowsToUpsert !== []) {
                    $this->upsertRowsBatch($tx, $quotedTable, $rowsToUpsert);
                }
                if ($hashesToDelete !== []) {
                    $this->deleteKeyHashesBatch($tx, $hashesToDelete);
                }
            };

            if ($singleStatement) {
                $apply($c);

                return;
            }

            $c->transactional($apply);
        });

        foreach ($normalized as $canonicalKey => $meta) {
            if (count($this->itemCache) >= self::MAX_ITEM_CACHE_ENTRIES) {
                $this->itemCache = array_slice($this->itemCache, -self::ITEM_CACHE_TRIM_KEEP, null, true);
            }
            if ($meta->isEmpty()) {
                $this->itemCache[$canonicalKey] = new FolderMetadata();
                if ($this->memoryCache !== null) {
                    unset($this->memoryCache[$canonicalKey]);
                }
            } else {
                $this->itemCache[$canonicalKey] = $meta;
                if ($this->memoryCache !== null) {
                    $this->memoryCache[$canonicalKey] = $meta;
                }
            }
        }
    }

    /**
     * Batches upserts into multi-row SQL statements (chunks of 100) on PostgreSQL, SQLite, and MySQL.
     *
     * @param list<array{key_hash: string, canonical_key: string, payload: string, updated_at: string}> $rows
     */
    private function upsertRowsBatch(Connection $conn, string $quotedTable, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        if (count($rows) === 1) {
            $row = $rows[0];
            $this->upsertRow($conn, $quotedTable, $row['key_hash'], $row['canonical_key'], $row['payload'], $row['updated_at']);

            return;
        }

        $platform = $conn->getDatabasePlatform();
        $isPgOrSqlite = $platform instanceof PostgreSQLPlatform || $platform instanceof SQLitePlatform;
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if (!$isPgOrSqlite && !$isMysql) {
            foreach ($rows as $row) {
                $this->upsertRow($conn, $quotedTable, $row['key_hash'], $row['canonical_key'], $row['payload'], $row['updated_at']);
            }

            return;
        }

        $useLegacyMysqlValues = $isMysql && $this->usesLegacyMysqlValuesSyntax($conn, $platform);
        $conflictClause = $isPgOrSqlite
            ? 'ON CONFLICT (key_hash) DO UPDATE SET canonical_key = EXCLUDED.canonical_key, payload = EXCLUDED.payload, updated_at = EXCLUDED.updated_at'
            : ($useLegacyMysqlValues
                ? 'ON DUPLICATE KEY UPDATE canonical_key = VALUES(canonical_key), payload = VALUES(payload), updated_at = VALUES(updated_at)'
                : 'AS new_row ON DUPLICATE KEY UPDATE canonical_key = new_row.canonical_key, payload = new_row.payload, updated_at = new_row.updated_at');

        foreach (array_chunk($rows, 100) as $chunk) {
            $tuples = [];
            $params = [];
            foreach ($chunk as $row) {
                $tuples[] = '(?, ?, ?, ?)';
                $params[] = $row['key_hash'];
                $params[] = $row['canonical_key'];
                $params[] = $row['payload'];
                $params[] = $row['updated_at'];
            }
            $conn->executeStatement(
                sprintf(
                    'INSERT INTO %s (key_hash, canonical_key, payload, updated_at) VALUES %s %s',
                    $quotedTable,
                    implode(', ', $tuples),
                    $conflictClause,
                ),
                $params,
            );
        }
    }

    private function upsertRow(
        Connection $conn,
        string $quotedTable,
        string $keyHash,
        string $canonicalKey,
        string $json,
        string $now,
    ): void {
        $platform = $conn->getDatabasePlatform();
        if ($platform instanceof PostgreSQLPlatform || $platform instanceof SQLitePlatform) {
            $conn->executeStatement(
                sprintf(
                    'INSERT INTO %s (key_hash, canonical_key, payload, updated_at) VALUES (:hash, :canonical_key, :payload, :updated_at) ON CONFLICT (key_hash) DO UPDATE SET canonical_key = EXCLUDED.canonical_key, payload = EXCLUDED.payload, updated_at = EXCLUDED.updated_at',
                    $quotedTable,
                ),
                [
                    'hash' => $keyHash,
                    'canonical_key' => $canonicalKey,
                    'payload' => $json,
                    'updated_at' => $now,
                ],
            );

            return;
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            $useLegacyMysqlValues = $this->usesLegacyMysqlValuesSyntax($conn, $platform);
            $sql = $useLegacyMysqlValues
                ? 'INSERT INTO %s (key_hash, canonical_key, payload, updated_at) VALUES (:hash, :canonical_key, :payload, :updated_at) ON DUPLICATE KEY UPDATE canonical_key = VALUES(canonical_key), payload = VALUES(payload), updated_at = VALUES(updated_at)'
                : 'INSERT INTO %s (key_hash, canonical_key, payload, updated_at) VALUES (:hash, :canonical_key, :payload, :updated_at) AS new_row ON DUPLICATE KEY UPDATE canonical_key = new_row.canonical_key, payload = new_row.payload, updated_at = new_row.updated_at';
            $conn->executeStatement(
                sprintf($sql, $quotedTable),
                [
                    'hash' => $keyHash,
                    'canonical_key' => $canonicalKey,
                    'payload' => $json,
                    'updated_at' => $now,
                ],
            );

            return;
        }

        $exists = $conn->fetchOne(
            sprintf('SELECT 1 FROM %s WHERE key_hash = :hash', $quotedTable),
            ['hash' => $keyHash],
        );

        if ($exists !== false) {
            $conn->update(
                $quotedTable,
                [
                    'canonical_key' => $canonicalKey,
                    'payload' => $json,
                    'updated_at' => $now,
                ],
                ['key_hash' => $keyHash],
            );

            return;
        }

        try {
            $conn->insert($quotedTable, [
                'key_hash' => $keyHash,
                'canonical_key' => $canonicalKey,
                'payload' => $json,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            if ($conn->isTransactionActive()) {
                throw $e;
            }
            $conn->update(
                $quotedTable,
                [
                    'canonical_key' => $canonicalKey,
                    'payload' => $json,
                    'updated_at' => $now,
                ],
                ['key_hash' => $keyHash],
            );
        }
    }

    public function delete(string $canonicalKey): void
    {
        $this->deleteMany([$canonicalKey]);
    }

    /**
     * Atomically deletes one or more canonical keys (and their descendant prefixes)
     * inside a single DBAL transaction. Exact single-file keys use primary-key `key_hash IN (...)`
     * lookup to avoid multi-OR `LIKE` table scans on MySQL/SQLite.
     *
     * @param list<string> $canonicalKeys
     * @param list<string> $exactCanonicalKeys
     */
    public function deleteMany(array $canonicalKeys, array $exactCanonicalKeys = []): void
    {
        $targets = [];
        foreach ($canonicalKeys as $rawKey) {
            $nfc = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
            if ($nfc !== '') {
                $targets[$nfc] = self::buildChildPrefix($nfc);
            }
        }
        $exactTargets = [];
        foreach ($exactCanonicalKeys as $rawKey) {
            $nfc = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
            if ($nfc !== '' && !isset($targets[$nfc])) {
                $exactTargets[$nfc] = self::hashKey($nfc);
            }
        }
        if ($targets === [] && $exactTargets === []) {
            return;
        }

        $conn = $this->getConnection();
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);

        $singleExactDelete = $targets === [] && count($exactTargets) <= 400;

        $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($targets, $exactTargets, $quotedTable, $singleExactDelete): void {
            if ($singleExactDelete) {
                $this->deleteKeyHashesBatch($c, array_values($exactTargets));

                return;
            }

            $hashesToDelete = [];
            foreach ($exactTargets as $hash) {
                $hashesToDelete[$hash] = true;
            }

            $targetEntries = [];
            foreach ($targets as $canonicalKey => $prefix) {
                $targetEntries[] = ['canonical' => (string) $canonicalKey, 'prefix' => $prefix];
            }

            foreach (array_chunk($targetEntries, 25) as $chunk) {
                $clauses = [];
                $params = [];
                foreach ($chunk as $idx => $item) {
                    [$clause, $cParams] = $this->buildPrefixWhere($c, $item['canonical']);
                    $renamedClause = str_replace(
                        [':hash', ':prefix191', ':rangeStart', ':rangeEnd', ':prefix'],
                        [':h' . $idx, ':p191_' . $idx, ':rs_' . $idx, ':re_' . $idx, ':p' . $idx],
                        $clause,
                    );
                    $clauses[] = '(' . $renamedClause . ')';
                    foreach ($cParams as $pk => $pv) {
                        $newKey = match ($pk) {
                            'hash' => 'h' . $idx,
                            'prefix191' => 'p191_' . $idx,
                            'rangeStart' => 'rs_' . $idx,
                            'rangeEnd' => 're_' . $idx,
                            'prefix' => 'p' . $idx,
                            default => $pk . '_' . $idx,
                        };
                        $params[$newKey] = $pv;
                    }
                }

                $rows = $c->fetchAllAssociative(
                    sprintf('SELECT key_hash, canonical_key FROM %s WHERE %s', $quotedTable, implode(' OR ', $clauses)),
                    $params,
                );

                foreach ($rows as $row) {
                    $rowKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc((string) ($row['canonical_key'] ?? ''));
                    $rowHash = (string) ($row['key_hash'] ?? '');
                    if ($rowHash === '') {
                        continue;
                    }
                    foreach ($chunk as $item) {
                        if ($rowKey === $item['canonical'] || str_starts_with($rowKey, $item['prefix'])) {
                            $hashesToDelete[$rowHash] = true;
                            break;
                        }
                    }
                }
            }

            if ($hashesToDelete === []) {
                return;
            }

            $hashList = array_keys($hashesToDelete);
            if (count($hashList) <= 400) {
                $this->deleteKeyHashesBatch($c, $hashList);

                return;
            }

            $c->transactional(function (Connection $tx) use ($hashList): void {
                $this->deleteKeyHashesBatch($tx, $hashList);
            });
        });

        $this->evictDeletedKeysFromCache($this->itemCache, $exactTargets, $targets);
        if ($this->memoryCache !== null) {
            $this->evictDeletedKeysFromCache($this->memoryCache, $exactTargets, $targets);
        }
    }

    /**
     * @param array<string, FolderMetadata> $cache
     * @param array<string, string>         $exactTargets
     * @param array<string, string>         $targets
     */
    private function evictDeletedKeysFromCache(array &$cache, array $exactTargets, array $targets): void
    {
        if ($cache === []) {
            return;
        }

        foreach (array_keys($exactTargets) as $exactKey) {
            unset($cache[(string) $exactKey]);
        }

        if ($targets === [] || $cache === []) {
            return;
        }

        $slashTargets = [];
        $specialTargets = [];
        foreach ($targets as $canonicalKey => $prefix) {
            $keyStr = (string) $canonicalKey;
            if (!str_ends_with($keyStr, '/') && !str_ends_with($keyStr, '::')) {
                $slashTargets[$keyStr] = true;
            } else {
                $specialTargets[$keyStr] = $prefix;
            }
        }

        foreach (array_keys($cache) as $cachedKey) {
            $cachedKeyStr = (string) $cachedKey;
            if ($this->matchesAnyPrefixTarget($cachedKeyStr, $slashTargets, $specialTargets)) {
                unset($cache[$cachedKeyStr]);
            }
        }
    }

    /**
     * @param array<string, true>   $slashTargets
     * @param array<string, string> $specialTargets
     */
    private function matchesAnyPrefixTarget(string $keyStr, array $slashTargets, array $specialTargets): bool
    {
        if ($slashTargets !== []) {
            $cursor = $keyStr;
            while (true) {
                if (isset($slashTargets[$cursor])) {
                    return true;
                }
                $pos = strrpos($cursor, '/');
                if ($pos === false) {
                    break;
                }
                $cursor = substr($cursor, 0, $pos);
            }
        }

        foreach ($specialTargets as $canonicalKey => $prefix) {
            if ($keyStr === (string) $canonicalKey || str_starts_with($keyStr, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public function relocatePrefix(string $oldCanonicalPrefix, string $newCanonicalPrefix): void
    {
        $this->relocatePrefixes([['old' => $oldCanonicalPrefix, 'new' => $newCanonicalPrefix]]);
    }

    /**
     * Atomically relocates multiple canonical prefix pairs inside a single DBAL transaction,
     * collapsing bulk move / bulk soft-delete metadata sync from N transactions into 1.
     * Single-file pairs marked `exact: true` use PK `key_hash IN (...)` lookups instead of `LIKE` scans.
     *
     * @param list<array{old: string, new: string, exact?: bool}|array{0: string, 1: string}> $prefixPairs
     */
    public function relocatePrefixes(array $prefixPairs): void
    {
        $normalizedPairs = [];
        foreach ($prefixPairs as $pair) {
            $rawOld = (string) ($pair['old'] ?? $pair[0] ?? '');
            $rawNew = (string) ($pair['new'] ?? $pair[1] ?? '');
            $old = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawOld);
            $new = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawNew);
            if ($old !== '' && $new !== '' && $old !== $new) {
                $normalizedPairs[] = [
                    'old' => $old,
                    'oldSlash' => self::buildChildPrefix($old),
                    'new' => $new,
                    'newSlash' => self::buildChildPrefix($new),
                    'exact' => ($pair['exact'] ?? false) === true,
                ];
            }
        }
        if ($normalizedPairs === []) {
            return;
        }

        $conn = $this->getConnection();
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $prefixQueries = [];
        $exactHashQueries = [];
        foreach ($normalizedPairs as $pair) {
            if ($pair['exact']) {
                $exactHashQueries[self::hashKey($pair['old'])] = true;
                $exactHashQueries[self::hashKey($pair['new'])] = true;
            } else {
                $prefixQueries[$pair['old']] = true;
                $prefixQueries[$pair['new']] = true;
            }
        }

        $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($normalizedPairs, $prefixQueries, $exactHashQueries, $quotedTable, $now): void {
            // Fast-path existence probe (SELECT 1 LIMIT 1) avoids transferring full JSON payloads twice
            // and skips BEGIN/COMMIT completely on metadata-free moves.
            if (!$this->hasAnyRelocationRows($c, $quotedTable, $exactHashQueries, $prefixQueries)) {
                return;
            }

            $c->transactional(function (Connection $tx) use ($normalizedPairs, $exactHashQueries, $prefixQueries, $quotedTable, $now): void {
                $fetchedByHash = $this->fetchRelocationRows($tx, $quotedTable, $exactHashQueries, $prefixQueries);
                if ($fetchedByHash === []) {
                    return;
                }
                /** @var array<string, array{nfcKey: string, payload: string, isExactNfc: bool, mutated: bool, originalHashes: list<string>}> $state */
                $state = [];
                foreach ($fetchedByHash as $row) {
                    $rawKey = (string) $row['canonical_key'];
                    $nfcKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
                    $rowHash = (string) $row['key_hash'];
                    $isExactNfc = $rawKey === $nfcKey;
                    if (!isset($state[$nfcKey])) {
                        $state[$nfcKey] = [
                            'nfcKey' => $nfcKey,
                            'payload' => (string) ($row['payload'] ?? '{}'),
                            'isExactNfc' => $isExactNfc,
                            'mutated' => false,
                            'originalHashes' => [$rowHash],
                        ];
                    } else {
                        $state[$nfcKey]['originalHashes'][] = $rowHash;
                        if ($isExactNfc && !$state[$nfcKey]['isExactNfc']) {
                            $state[$nfcKey]['payload'] = (string) ($row['payload'] ?? '{}');
                            $state[$nfcKey]['isExactNfc'] = true;
                        }
                    }
                }

                $hashesToDelete = [];
                $changed = $this->applyRelocationPairsToState($state, $normalizedPairs, $hashesToDelete);

                if (!$changed) {
                    return;
                }

                $inserts = [];
                foreach ($state as $entry) {
                    if (!$entry['mutated']) {
                        continue;
                    }
                    $newHash = self::hashKey($entry['nfcKey']);
                    $hashesToDelete[] = $newHash;
                    $inserts[$newHash] = [
                        'key_hash' => $newHash,
                        'canonical_key' => $entry['nfcKey'],
                        'payload' => $entry['payload'],
                        'updated_at' => $now,
                    ];
                }

                if ($hashesToDelete === [] && $inserts === []) {
                    return;
                }

                $this->deleteKeyHashesBatch($tx, array_values(array_unique($hashesToDelete)));
                $this->upsertRowsBatch($tx, $quotedTable, array_values($inserts));
            });
        });

        $this->memoryCache = null;
        $this->itemCache = [];
    }

    public function copyPrefix(string $sourceCanonicalPrefix, string $targetCanonicalPrefix): void
    {
        $sourceCanonicalPrefix = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($sourceCanonicalPrefix);
        $targetCanonicalPrefix = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($targetCanonicalPrefix);
        if ($sourceCanonicalPrefix === $targetCanonicalPrefix) {
            return;
        }

        $conn = $this->getConnection();
        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $this->executeWriteWithAutoTable($conn, function (Connection $c) use ($sourceCanonicalPrefix, $targetCanonicalPrefix, $quotedTable, $now): void {
            // Fast-path existence probe (SELECT 1 LIMIT 1) avoids transferring full JSON payloads twice.
            if (!$this->hasAnyCopyPrefixRows($c, $quotedTable, $sourceCanonicalPrefix, $targetCanonicalPrefix)) {
                return;
            }

            $c->transactional(function (Connection $tx) use ($sourceCanonicalPrefix, $targetCanonicalPrefix, $quotedTable, $now): void {
                $rows = $this->fetchCopyPrefixRows($tx, $quotedTable, $sourceCanonicalPrefix, $targetCanonicalPrefix);
                if ($rows === []) {
                    return;
                }
                $sourceSlash = self::buildChildPrefix($sourceCanonicalPrefix);
                $targetSlash = self::buildChildPrefix($targetCanonicalPrefix);
                $matched = [];
                $hashesToDelete = [];
                foreach ($rows as $row) {
                    if (!is_string($row['canonical_key'] ?? null)) {
                        continue;
                    }
                    $rawKey = $row['canonical_key'];
                    $nfcRowKey = \LiveUX\FileManagerBundle\Util\UnicodeHelper::toNfc($rawKey);
                    if ($nfcRowKey === $sourceCanonicalPrefix || str_starts_with($nfcRowKey, $sourceSlash)) {
                        $row['canonical_key'] = $nfcRowKey;
                        $row['_isExactNfc'] = $rawKey === $nfcRowKey;
                        $matched[] = $row;
                    }
                    $rowHash = (string) ($row['key_hash'] ?? '');
                    if ($rowHash !== '' && ($nfcRowKey === $targetCanonicalPrefix || str_starts_with($nfcRowKey, $targetSlash))) {
                        $hashesToDelete[] = $rowHash;
                    }
                }

                if ($matched === [] && $hashesToDelete === []) {
                    return;
                }

                $inserts = [];
                $exactNfcSelected = [];
                foreach ($matched as $row) {
                    $srcKey = (string) $row['canonical_key'];
                    $payload = (string) ($row['payload'] ?? '{}');
                    $dstKey = $srcKey === $sourceCanonicalPrefix
                        ? $targetCanonicalPrefix
                        : $targetSlash . substr($srcKey, strlen($sourceSlash));
                    $dstHash = self::hashKey($dstKey);
                    $hashesToDelete[] = $dstHash;
                    $isExactNfc = ($row['_isExactNfc'] ?? false) === true;
                    if (!isset($inserts[$dstHash]) || $isExactNfc || !($exactNfcSelected[$dstHash] ?? false)) {
                        $inserts[$dstHash] = [
                            'key_hash' => $dstHash,
                            'canonical_key' => $dstKey,
                            'payload' => $payload,
                            'updated_at' => $now,
                        ];
                        if ($isExactNfc) {
                            $exactNfcSelected[$dstHash] = true;
                        }
                    }
                }

                $this->deleteKeyHashesBatch($tx, $hashesToDelete);
                $this->upsertRowsBatch($tx, $quotedTable, array_values($inserts));
            });
        });

        $this->memoryCache = null;
        $this->itemCache = [];
    }

    public function reset(): void
    {
        $this->memoryCache = null;
        $this->itemCache = [];
        $this->legacyMysqlSyntaxCache = null;
    }

    public function getTableName(): string
    {
        return $this->tableName;
    }

    private function getConnection(): Connection
    {
        if ($this->doctrineOrConnection instanceof Connection) {
            return $this->doctrineOrConnection;
        }

        if ($this->doctrineOrConnection instanceof ManagerRegistry) {
            $registryConn = $this->resolveConnectionFromRegistry($this->doctrineOrConnection);
            if ($registryConn instanceof Connection) {
                return $registryConn;
            }
        }

        if ($this->fallbackConnection instanceof Connection) {
            return $this->fallbackConnection;
        }

        if ($this->defaultConnection instanceof Connection) {
            return $this->defaultConnection;
        }

        if ($this->fallbackLocator !== null) {
            foreach (['fallback', 'default'] as $locatorKey) {
                if ($this->fallbackLocator->has($locatorKey)) {
                    $located = $this->fallbackLocator->get($locatorKey);
                    if ($located instanceof Connection) {
                        return $located;
                    }
                }
            }
        }

        throw new RuntimeException('Doctrine DBAL connection is unavailable. Install doctrine/doctrine-bundle or doctrine/dbal to use metadata.driver="doctrine".');
    }

    private function resolveConnectionFromRegistry(ManagerRegistry $registry): ?Connection
    {
        $isImplicitDefault = $this->resolveViaEntityManager && $this->connectionName === 'default';

        if ($this->resolveViaEntityManager) {
            $manager = null;
            try {
                $manager = $registry->getManager($this->connectionName);
            } catch (Throwable) {
                if ($isImplicitDefault) {
                    try {
                        $manager = $registry->getManager(null);
                    } catch (Throwable) {
                        $manager = null;
                    }
                }
            }
            if (is_object($manager) && method_exists($manager, 'getConnection')) {
                $emConn = $manager->getConnection();
                if ($emConn instanceof Connection) {
                    return $emConn;
                }
            }
        }

        try {
            $conn = $registry->getConnection($this->connectionName);
            if ($conn instanceof Connection) {
                return $conn;
            }
        } catch (Throwable $e) {
            if (!$isImplicitDefault) {
                throw $e;
            }
            try {
                $defaultConn = $registry->getConnection(null);
                if ($defaultConn instanceof Connection) {
                    return $defaultConn;
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Applies normalized relocation pairs in exact order using O(1) hash lookups for exact file pairs
     * and O(M × depth) single-pass batching for consecutive disjoint folder prefix pairs.
     *
     * @param array<string, array{nfcKey: string, payload: string, isExactNfc: bool, mutated: bool, originalHashes: list<string>}> $state
     * @param list<array{old: string, oldSlash: string, new: string, newSlash: string, exact: bool}>                               $normalizedPairs
     * @param list<string>                                                                                                         $hashesToDelete
     */
    private function applyRelocationPairsToState(array &$state, array $normalizedPairs, array &$hashesToDelete): bool
    {
        $changed = false;
        /** @var array<string, array{old: string, oldSlash: string, new: string, newSlash: string}> $batchOldMap */
        $batchOldMap = [];
        /** @var array<string, true> $batchNewSet */
        $batchNewSet = [];
        /** @var array<string, true> $batchPrefixes */
        $batchPrefixes = [];
        /** @var array<string, true> $batchAncestors */
        $batchAncestors = [];

        $flushPrefixBatch = function () use (&$state, &$hashesToDelete, &$changed, &$batchOldMap, &$batchNewSet, &$batchPrefixes, &$batchAncestors): void {
            if ($batchOldMap === []) {
                return;
            }
            if ($this->applyDisjointPrefixBatchToState($state, $batchOldMap, $batchNewSet, $hashesToDelete)) {
                $changed = true;
            }
            $batchOldMap = [];
            $batchNewSet = [];
            $batchPrefixes = [];
            $batchAncestors = [];
        };

        foreach ($normalizedPairs as $pair) {
            $oldPrefix = $pair['old'];
            $newPrefix = $pair['new'];

            if ($pair['exact']) {
                $flushPrefixBatch();
                if (isset($state[$newPrefix])) {
                    foreach ($state[$newPrefix]['originalHashes'] as $origHash) {
                        $hashesToDelete[] = $origHash;
                    }
                    unset($state[$newPrefix]);
                    $changed = true;
                }
                if (isset($state[$oldPrefix])) {
                    $oldEntry = $state[$oldPrefix];
                    unset($state[$oldPrefix]);
                    foreach ($oldEntry['originalHashes'] as $origHash) {
                        $hashesToDelete[] = $origHash;
                    }
                    $state[$newPrefix] = [
                        'nfcKey' => $newPrefix,
                        'payload' => $oldEntry['payload'],
                        'isExactNfc' => true,
                        'mutated' => true,
                        'originalHashes' => [],
                    ];
                    $changed = true;
                }
                continue;
            }

            $isSlashPrefix = !str_ends_with($oldPrefix, '/') && !str_ends_with($oldPrefix, '::')
                && !str_ends_with($newPrefix, '/') && !str_ends_with($newPrefix, '::');
            if (!$isSlashPrefix) {
                $flushPrefixBatch();
                if ($this->applySinglePrefixPairToState($state, $pair, $hashesToDelete)) {
                    $changed = true;
                }
                continue;
            }

            if (
                $this->prefixOverlapsBatch($oldPrefix, $batchPrefixes, $batchAncestors)
                || $this->prefixOverlapsBatch($newPrefix, $batchPrefixes, $batchAncestors)
                || str_starts_with($newPrefix, $pair['oldSlash'])
                || str_starts_with($oldPrefix, $pair['newSlash'])
            ) {
                $flushPrefixBatch();
            }

            if (str_starts_with($newPrefix, $pair['oldSlash']) || str_starts_with($oldPrefix, $pair['newSlash'])) {
                if ($this->applySinglePrefixPairToState($state, $pair, $hashesToDelete)) {
                    $changed = true;
                }
                continue;
            }

            $batchOldMap[$oldPrefix] = [
                'old' => $oldPrefix,
                'oldSlash' => $pair['oldSlash'],
                'new' => $newPrefix,
                'newSlash' => $pair['newSlash'],
            ];
            $batchNewSet[$newPrefix] = true;
            $this->registerPrefixInBatch($oldPrefix, $batchPrefixes, $batchAncestors);
            $this->registerPrefixInBatch($newPrefix, $batchPrefixes, $batchAncestors);
        }

        $flushPrefixBatch();

        return $changed;
    }

    /**
     * @param array<string, array{nfcKey: string, payload: string, isExactNfc: bool, mutated: bool, originalHashes: list<string>}> $state
     * @param array<string, array{old: string, oldSlash: string, new: string, newSlash: string}>                                   $batchOldMap
     * @param array<string, true>                                                                                                  $batchNewSet
     * @param list<string>                                                                                                         $hashesToDelete
     */
    private function applyDisjointPrefixBatchToState(array &$state, array $batchOldMap, array $batchNewSet, array &$hashesToDelete): bool
    {
        $next = [];
        $batchChanged = false;

        foreach ($state as $entry) {
            $nfcKeyStr = $entry['nfcKey'];
            $matchedOld = null;
            $matchedNew = false;
            $cursor = $nfcKeyStr;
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
                foreach ($entry['originalHashes'] as $origHash) {
                    $hashesToDelete[] = $origHash;
                }
                $newKey = $nfcKeyStr === $matchedOld['old']
                    ? $matchedOld['new']
                    : $matchedOld['newSlash'] . substr($nfcKeyStr, strlen($matchedOld['oldSlash']));
                $next[$newKey] = [
                    'nfcKey' => $newKey,
                    'payload' => $entry['payload'],
                    'isExactNfc' => true,
                    'mutated' => true,
                    'originalHashes' => [],
                ];
                $batchChanged = true;
            } elseif ($matchedNew) {
                foreach ($entry['originalHashes'] as $origHash) {
                    $hashesToDelete[] = $origHash;
                }
                $batchChanged = true;
            } elseif (!isset($next[$nfcKeyStr])) {
                $next[$nfcKeyStr] = $entry;
            }
        }

        if ($batchChanged) {
            $state = $next;
        }

        return $batchChanged;
    }

    /**
     * @param array<string, array{nfcKey: string, payload: string, isExactNfc: bool, mutated: bool, originalHashes: list<string>}> $state
     * @param array{old: string, oldSlash: string, new: string, newSlash: string, exact: bool}                                     $pair
     * @param list<string>                                                                                                         $hashesToDelete
     */
    private function applySinglePrefixPairToState(array &$state, array $pair, array &$hashesToDelete): bool
    {
        $oldPrefix = $pair['old'];
        $oldSlash = $pair['oldSlash'];
        $newPrefix = $pair['new'];
        $newSlash = $pair['newSlash'];

        $next = [];
        $pairChanged = false;
        foreach ($state as $entry) {
            $nfcKeyStr = $entry['nfcKey'];
            if ($nfcKeyStr === $oldPrefix || str_starts_with($nfcKeyStr, $oldSlash)) {
                foreach ($entry['originalHashes'] as $origHash) {
                    $hashesToDelete[] = $origHash;
                }
                $newKey = $nfcKeyStr === $oldPrefix
                    ? $newPrefix
                    : $newSlash . substr($nfcKeyStr, strlen($oldSlash));
                $next[$newKey] = [
                    'nfcKey' => $newKey,
                    'payload' => $entry['payload'],
                    'isExactNfc' => true,
                    'mutated' => true,
                    'originalHashes' => [],
                ];
                $pairChanged = true;
            } elseif ($nfcKeyStr === $newPrefix || str_starts_with($nfcKeyStr, $newSlash)) {
                foreach ($entry['originalHashes'] as $origHash) {
                    $hashesToDelete[] = $origHash;
                }
                $pairChanged = true;
            } elseif (!isset($next[$nfcKeyStr])) {
                $next[$nfcKeyStr] = $entry;
            }
        }
        if ($pairChanged) {
            $state = $next;
        }

        return $pairChanged;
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

    /**
     * @param array<string, true> $exactHashQueries
     * @param array<string, true> $prefixQueries
     */
    private function hasAnyRelocationRows(
        Connection $conn,
        string $quotedTable,
        array $exactHashQueries,
        array $prefixQueries,
    ): bool {
        $platform = $conn->getDatabasePlatform();
        if ($exactHashQueries !== []) {
            foreach (array_chunk(array_keys($exactHashQueries), 200) as $hashChunk) {
                $placeholders = implode(', ', array_fill(0, count($hashChunk), '?'));
                $sql = $platform->modifyLimitQuery(
                    sprintf('SELECT 1 FROM %s WHERE key_hash IN (%s)', $quotedTable, $placeholders),
                    1,
                );
                if ($conn->fetchOne($sql, $hashChunk) !== false) {
                    return true;
                }
            }
        }

        foreach (array_chunk(array_keys($prefixQueries), 25) as $chunk) {
            [$where, $params] = $this->buildPrefixChunkWhere($conn, $chunk);
            $sql = $platform->modifyLimitQuery(
                sprintf('SELECT 1 FROM %s WHERE %s', $quotedTable, $where),
                1,
            );
            if ($conn->fetchOne($sql, $params) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, true> $exactHashQueries
     * @param array<string, true> $prefixQueries
     *
     * @return array<string, array<string, mixed>>
     */
    private function fetchRelocationRows(
        Connection $conn,
        string $quotedTable,
        array $exactHashQueries,
        array $prefixQueries,
    ): array {
        $fetchedByHash = [];
        if ($exactHashQueries !== []) {
            foreach (array_chunk(array_keys($exactHashQueries), 200) as $hashChunk) {
                $placeholders = implode(', ', array_fill(0, count($hashChunk), '?'));
                $rows = $conn->fetchAllAssociative(
                    sprintf('SELECT key_hash, canonical_key, payload FROM %s WHERE key_hash IN (%s)', $quotedTable, $placeholders),
                    $hashChunk,
                );
                foreach ($rows as $row) {
                    $h = (string) ($row['key_hash'] ?? '');
                    if ($h !== '' && is_string($row['canonical_key'] ?? null)) {
                        $fetchedByHash[$h] = $row;
                    }
                }
            }
        }

        foreach (array_chunk(array_keys($prefixQueries), 25) as $chunk) {
            [$where, $params] = $this->buildPrefixChunkWhere($conn, $chunk);
            $rows = $conn->fetchAllAssociative(
                sprintf('SELECT key_hash, canonical_key, payload FROM %s WHERE %s', $quotedTable, $where),
                $params,
            );
            foreach ($rows as $row) {
                $h = (string) ($row['key_hash'] ?? '');
                if ($h !== '' && is_string($row['canonical_key'] ?? null)) {
                    $fetchedByHash[$h] = $row;
                }
            }
        }

        return $fetchedByHash;
    }

    /**
     * @param list<int|string> $chunk
     *
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildPrefixChunkWhere(Connection $conn, array $chunk): array
    {
        $clauses = [];
        $params = [];
        foreach ($chunk as $idx => $prefix) {
            [$clause, $cParams] = $this->buildPrefixWhere($conn, (string) $prefix);
            $renamedClause = str_replace(
                [':hash', ':prefix191', ':rangeStart', ':rangeEnd', ':prefix'],
                [':h' . $idx, ':p191_' . $idx, ':rs_' . $idx, ':re_' . $idx, ':p' . $idx],
                $clause,
            );
            $clauses[] = '(' . $renamedClause . ')';
            foreach ($cParams as $pk => $pv) {
                $newKey = match ($pk) {
                    'hash' => 'h' . $idx,
                    'prefix191' => 'p191_' . $idx,
                    'rangeStart' => 'rs_' . $idx,
                    'rangeEnd' => 're_' . $idx,
                    'prefix' => 'p' . $idx,
                    default => $pk . '_' . $idx,
                };
                $params[$newKey] = $pv;
            }
        }

        return [implode(' OR ', $clauses), $params];
    }

    private function hasAnyCopyPrefixRows(
        Connection $conn,
        string $quotedTable,
        string $sourceCanonicalPrefix,
        string $targetCanonicalPrefix,
    ): bool {
        [$where, $params] = $this->buildCopyPrefixWhere($conn, $sourceCanonicalPrefix, $targetCanonicalPrefix);
        $sql = $conn->getDatabasePlatform()->modifyLimitQuery(
            sprintf('SELECT 1 FROM %s WHERE %s', $quotedTable, $where),
            1,
        );

        return $conn->fetchOne($sql, $params) !== false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchCopyPrefixRows(
        Connection $conn,
        string $quotedTable,
        string $sourceCanonicalPrefix,
        string $targetCanonicalPrefix,
    ): array {
        [$where, $params] = $this->buildCopyPrefixWhere($conn, $sourceCanonicalPrefix, $targetCanonicalPrefix);

        return $conn->fetchAllAssociative(
            sprintf('SELECT key_hash, canonical_key, payload FROM %s WHERE %s', $quotedTable, $where),
            $params,
        );
    }

    /**
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function buildCopyPrefixWhere(
        Connection $conn,
        string $sourceCanonicalPrefix,
        string $targetCanonicalPrefix,
    ): array {
        [$srcClause, $srcParams] = $this->buildPrefixWhere($conn, $sourceCanonicalPrefix);
        [$tgtClause, $tgtParams] = $this->buildPrefixWhere($conn, $targetCanonicalPrefix);

        $renamedSrc = str_replace(
            [':hash', ':prefix191', ':rangeStart', ':rangeEnd', ':prefix'],
            [':s_h', ':s_p191', ':s_rs', ':s_re', ':s_p'],
            $srcClause,
        );
        $renamedTgt = str_replace(
            [':hash', ':prefix191', ':rangeStart', ':rangeEnd', ':prefix'],
            [':t_h', ':t_p191', ':t_rs', ':t_re', ':t_p'],
            $tgtClause,
        );

        $params = [];
        foreach ([['s_', $srcParams], ['t_', $tgtParams]] as [$prefixTag, $rawParams]) {
            foreach ($rawParams as $pk => $pv) {
                $newKey = match ($pk) {
                    'hash' => $prefixTag . 'h',
                    'prefix191' => $prefixTag . 'p191',
                    'rangeStart' => $prefixTag . 'rs',
                    'rangeEnd' => $prefixTag . 're',
                    'prefix' => $prefixTag . 'p',
                    default => $prefixTag . $pk,
                };
                $params[$newKey] = $pv;
            }
        }

        return [sprintf('(%s) OR (%s)', $renamedSrc, $renamedTgt), $params];
    }

    /**
     * Executes a write operation optimistically without `SHOW FULL TABLES` / `pg_tables` schema introspection
     * on steady-state PHP-FPM requests, lazily creating the table only on `TableNotFoundException`
     * (while preserving PostgreSQL 25P02 safety whenever an outer transaction is already active).
     *
     * @param callable(Connection): void $writeFn
     */
    private function executeWriteWithAutoTable(Connection $conn, callable $writeFn): void
    {
        if ($this->tableVerified || !$this->autoCreateTable) {
            $this->tableVerified = true;
            $writeFn($conn);

            return;
        }

        if ($conn->isTransactionActive()) {
            $this->ensureTable($conn);
            $writeFn($conn);

            return;
        }

        try {
            $writeFn($conn);
            $this->tableVerified = true;
        } catch (TableNotFoundException) {
            $this->ensureTable($conn);
            $writeFn($conn);
        }
    }

    /**
     * Avoids catching TableNotFoundException inside an active transaction (which aborts PostgreSQL
     * transactions with SQLSTATE 25P02), while keeping non-transactional reads free of schema checks.
     */
    private function ensureTableBeforeActiveTransaction(Connection $conn): void
    {
        if (!$this->tableVerified && $this->autoCreateTable && $conn->isTransactionActive()) {
            $this->ensureTable($conn);
        }
    }

    private function ensureTable(Connection $conn): void
    {
        if ($this->tableVerified || !$this->autoCreateTable) {
            $this->tableVerified = true;

            return;
        }

        $schemaManager = $conn->createSchemaManager();
        if (!$schemaManager->tablesExist([$this->tableName])) {
            if ($conn->isTransactionActive() && $conn->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
                throw new RuntimeException(sprintf('Cannot auto-create metadata table "%s" inside an active MySQL/MariaDB transaction because DDL triggers an implicit commit. Create the table beforehand or disable auto_create_table.', $this->tableName));
            }
            $table = new Table($this->quoteIdentifier($conn, $this->tableName));
            $table->addColumn('key_hash', 'string', ['length' => 64, 'fixed' => true]);
            $table->addColumn('canonical_key', 'string', ['length' => 4096]);
            $table->addColumn('payload', 'text');
            $table->addColumn('updated_at', 'datetime_immutable');
            $table->setPrimaryKey(['key_hash']);
            $safeTableSuffix = preg_replace('/[^a-zA-Z0-9_]/', '_', $this->tableName) ?? $this->tableName;
            $indexName = 'idx_' . substr($safeTableSuffix, 0, 40) . '_ckey';
            $isPostgres = $conn->getDatabasePlatform() instanceof PostgreSQLPlatform;
            if (!$isPostgres) {
                $table->addIndex(['canonical_key'], $indexName, [], ['lengths' => [191]]);
            }
            $useSavepoint = $isPostgres
                && $conn->isTransactionActive()
                && $conn->getDatabasePlatform()->supportsSavepoints();
            $created = $this->executeWithOptionalSavepoint(
                $conn,
                'liveux_fm_ensure_table',
                $useSavepoint,
                static function () use ($schemaManager, $table): void {
                    $schemaManager->createTable($table);
                },
            );
            if ($created && $isPostgres) {
                $this->executeWithOptionalSavepoint(
                    $conn,
                    'liveux_fm_ensure_idx',
                    $useSavepoint,
                    function () use ($conn, $indexName): void {
                        $conn->executeStatement(sprintf(
                            'CREATE INDEX IF NOT EXISTS %s ON %s (LEFT(canonical_key, 191) text_pattern_ops)',
                            $this->quoteIdentifier($conn, $indexName),
                            $this->quoteIdentifier($conn, $this->tableName),
                        ));
                    },
                    ignoreAllErrors: true,
                );
            }
        }

        $this->tableVerified = true;
    }

    /**
     * Wraps PostgreSQL DDL statements in a DBAL savepoint when an outer transaction is active
     * so concurrent TableExistsException or index errors never abort the transaction (SQLSTATE 25P02).
     *
     * @param callable(): void $operation
     */
    private function executeWithOptionalSavepoint(
        Connection $conn,
        string $savepoint,
        bool $useSavepoint,
        callable $operation,
        bool $ignoreAllErrors = false,
    ): bool {
        if (!$useSavepoint) {
            try {
                $operation();

                return true;
            } catch (TableExistsException) {
                return false;
            } catch (Throwable $e) {
                if ($ignoreAllErrors) {
                    return false;
                }

                throw $e;
            }
        }

        $conn->createSavepoint($savepoint);

        try {
            $operation();
            $conn->releaseSavepoint($savepoint);

            return true;
        } catch (TableExistsException) {
            $conn->rollbackSavepoint($savepoint);

            return false;
        } catch (Throwable $e) {
            $conn->rollbackSavepoint($savepoint);
            if ($ignoreAllErrors) {
                return false;
            }

            throw $e;
        }
    }

    /**
     * @param list<string> $hashes
     */
    private function deleteKeyHashesBatch(Connection $conn, array $hashes): void
    {
        $unique = array_values(array_unique(array_filter($hashes, static fn (string $h): bool => $h !== '')));
        if ($unique === []) {
            return;
        }

        $quotedTable = $this->quoteIdentifier($conn, $this->tableName);
        foreach (array_chunk($unique, 400) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
            $conn->executeStatement(
                sprintf('DELETE FROM %s WHERE key_hash IN (%s)', $quotedTable, $placeholders),
                $chunk,
            );
        }
    }

    private function usesLegacyMysqlValuesSyntax(Connection $conn, AbstractMySQLPlatform $platform): bool
    {
        $class = strtolower($platform::class);
        if (
            $class === 'doctrine\\dbal\\platforms\\mysqlplatform'
            || str_contains($class, 'mariadb')
            || str_contains($class, 'mysql57')
        ) {
            return true;
        }
        if (str_contains($class, 'mysql84')) {
            return false;
        }

        $this->legacyMysqlSyntaxCache ??= new WeakMap();
        if (isset($this->legacyMysqlSyntaxCache[$conn])) {
            return $this->legacyMysqlSyntaxCache[$conn];
        }

        $serverVersion = self::readConnectionServerVersion($conn);
        $isLegacy = $serverVersion !== '' && self::isLegacyMysqlServerVersion($serverVersion);
        $this->legacyMysqlSyntaxCache[$conn] = $isLegacy;

        return $isLegacy;
    }

    /**
     * MySQL `< 8.0.19` and all MariaDB releases do not support `INSERT ... AS new_row ON DUPLICATE KEY UPDATE`
     * row-alias syntax and require `VALUES(col)`.
     */
    public static function isLegacyMysqlServerVersion(string $serverVersion): bool
    {
        $trimmed = trim($serverVersion);
        if ($trimmed === '') {
            return false;
        }
        if (stripos($trimmed, 'mariadb') !== false) {
            return true;
        }
        if (preg_match('/(\d+\.\d+\.\d+)/', $trimmed, $m) === 1) {
            return version_compare($m[1], '8.0.19', '<');
        }

        return false;
    }

    private static function readConnectionServerVersion(object $conn): string
    {
        if ($conn instanceof Connection) {
            try {
                $params = $conn->getParams();
                if (is_string($params['serverVersion'] ?? null) && trim($params['serverVersion']) !== '') {
                    return trim($params['serverVersion']);
                }
            } catch (Throwable) {
            }
        }

        if (is_callable([$conn, 'getServerVersion'])) {
            try {
                $ver = $conn->getServerVersion();
                if (is_string($ver) && trim($ver) !== '') {
                    return trim($ver);
                }
            } catch (Throwable) {
            }
        }

        if ($conn instanceof Connection) {
            try {
                $ver = $conn->fetchOne('SELECT VERSION()');
                if (is_string($ver) && trim($ver) !== '') {
                    return trim($ver);
                }
            } catch (Throwable) {
            }
        }

        return '';
    }

    /**
     * @return array{0: string, 1: array<string, string>}
     */
    private function buildPrefixWhere(Connection $conn, string $canonicalPrefix): array
    {
        $hash = self::hashKey($canonicalPrefix);
        $childPrefix = self::buildChildPrefix($canonicalPrefix);
        $likePrefix = self::escapeLike($childPrefix) . '%';

        if ($conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            if (mb_strlen($childPrefix, 'UTF-8') >= 191) {
                return [
                    "(key_hash = :hash OR (LEFT(canonical_key, 191) = :prefix191 AND canonical_key LIKE :prefix ESCAPE '!'))",
                    [
                        'hash' => $hash,
                        'prefix191' => mb_substr($childPrefix, 0, 191, 'UTF-8'),
                        'prefix' => $likePrefix,
                    ],
                ];
            }

            // Use PostgreSQL text_pattern_ops operators (~>=~ / ~<=~) so codepoint ordering is
            // immune to glibc UTF-8 LC_COLLATE (where U+10FFFF has weight IGNORE) AND uses the
            // (LEFT(canonical_key, 191) text_pattern_ops) B-Tree index with prepared statements.
            return [
                "(key_hash = :hash OR (LEFT(canonical_key, 191) ~>=~ :rangeStart AND LEFT(canonical_key, 191) ~<=~ :rangeEnd AND canonical_key LIKE :prefix ESCAPE '!'))",
                [
                    'hash' => $hash,
                    'rangeStart' => $childPrefix,
                    'rangeEnd' => $childPrefix . "\u{10FFFF}",
                    'prefix' => $likePrefix,
                ],
            ];
        }

        return [
            "key_hash = :hash OR canonical_key LIKE :prefix ESCAPE '!'",
            [
                'hash' => $hash,
                'prefix' => $likePrefix,
            ],
        ];
    }

    /**
     * Quotes a single SQL identifier via the database platform so both Doctrine DBAL 3.x and 4.x
     * are supported (`Connection::quoteSingleIdentifier()` was added in DBAL 4.0).
     */
    private function quoteIdentifier(Connection $conn, string $identifier): string
    {
        return $conn->getDatabasePlatform()->quoteSingleIdentifier($identifier);
    }

    private static function buildChildPrefix(string $canonicalPrefix): string
    {
        return PathNormalizer::buildCanonicalChildPrefix($canonicalPrefix);
    }

    private static function hashKey(string $canonicalKey): string
    {
        return hash('sha256', $canonicalKey);
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
