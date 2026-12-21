<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Storage;

use ArrayAccess;
use Aws\CommandPool;
use Aws\S3\S3Client;
use DateTimeInterface;
use Generator;
use GuzzleHttp\Promise\EachPromise;
use GuzzleHttp\Psr7\LazyOpenStream;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use Psr\Container\ContainerInterface;
use ReflectionProperty;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use WeakMap;

final class FlysystemStorageFactory implements StorageFactoryInterface, ResetInterface
{
    /**
     * @var array<string, FilesystemOperator>
     */
    private array $instances = [];

    /**
     * Tracks `FilesystemOperator` instances created by `createLocalFilesystem()` so fast-path
     * local disk readers/scanners only bypass Flysystem for our own symlink-confined local adapters.
     *
     * @var WeakMap<FilesystemOperator, true>
     */
    private WeakMap $managedLocalFilesystems;

    /**
     * @var array<string, array{client: S3Client, bucket: string, prefix: string, acl: ?string}>
     */
    private array $s3PresignContexts = [];

    /**
     * Connection-scoped `S3Client` pool keyed only by endpoint/credentials/options (independent of
     * per-tenant `prefix` and preserved across Symfony worker `reset()` so persistent HTTP/TLS pools stay warm).
     *
     * @var array<string, S3Client>
     */
    private array $s3Clients = [];

    /**
     * Memoized `buildCacheKey()` results for token-free volume configs (avoids re-hashing driver
     * options with SHA-256 on every create()/headS3Object()/presign call).
     *
     * @var WeakMap<VolumeConfig, string>
     */
    private WeakMap $cacheKeyMemo;

    public function __construct(
        private readonly DynamicPathResolver $pathResolver,
        private readonly ?ContainerInterface $serviceLocator = null,
    ) {
        $this->managedLocalFilesystems = new WeakMap();
        $this->cacheKeyMemo = new WeakMap();
    }

    public function isManagedLocalFilesystem(FilesystemOperator $filesystem): bool
    {
        return isset($this->managedLocalFilesystems[$filesystem]);
    }

    public function reset(): void
    {
        $this->instances = [];
        $this->s3PresignContexts = [];
        $this->cacheKeyMemo = new WeakMap();
    }

    public function create(VolumeConfig $volume): FilesystemOperator
    {
        $cacheKey = $this->buildCacheKey($volume);
        if (isset($this->instances[$cacheKey])) {
            return $this->instances[$cacheKey];
        }

        $operator = match ($volume->driver) {
            'LocalFileSystem' => $this->createLocalFilesystem($volume),
            'AwsS3' => $this->createS3Filesystem($volume),
            'FlysystemService' => $this->resolveFlysystemService($volume),
            default => throw new FileManagerException(sprintf('Unsupported storage driver "%s".', $volume->driver)),
        };

        if (count($this->instances) >= 64) {
            $this->instances = array_slice($this->instances, -32, null, true);
        }

        $this->instances[$cacheKey] = $operator;

        return $operator;
    }

    private function buildCacheKey(VolumeConfig $volume): string
    {
        if (isset($this->cacheKeyMemo[$volume])) {
            return $this->cacheKeyMemo[$volume];
        }

        $rawPrefix = $volume->driverOptions['prefix'] ?? null;
        $isStatic = ($volume->path === null || !str_contains($volume->path, '{'))
            && (!is_string($rawPrefix) || !str_contains($rawPrefix, '{'));

        $resolvedPath = $volume->path !== null ? $this->pathResolver->resolve($volume->path) : '';
        $resolvedPrefix = is_string($rawPrefix) && $rawPrefix !== '' ? $this->pathResolver->resolve($rawPrefix) : '';
        $optionsHash = $this->hashDriverOptions($volume->driverOptions);

        $key = $volume->name . '::' . $volume->driver . '::' . $resolvedPath . '::' . $resolvedPrefix . '::' . $optionsHash;
        // Only memoize token-free volumes: `{user_id}`/`{Y}` templates must re-resolve per user and per day.
        if ($isStatic) {
            $this->cacheKeyMemo[$volume] = $key;
        }

        return $key;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function hashDriverOptions(array $options): string
    {
        if ($options === []) {
            return '0';
        }

        $relevantKeys = [
            'bucket', 'endpoint', 'region', 'version', 'key', 'secret', 'token',
            'service', 'acl', 'disable_acl', 'retain_visibility', 'use_path_style_endpoint',
            'ca_bundle', 'request_checksum_calculation', 'response_checksum_validation',
            'connect_timeout', 'timeout',
        ];
        $normalized = [];
        foreach ($relevantKeys as $k) {
            if (array_key_exists($k, $options)) {
                $normalized[$k] = $options[$k];
            }
        }

        return hash('sha256', (string) json_encode($normalized, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Hashes only S3Client-scoped options (excluding bucket/prefix/acl/service) so multiple buckets
     * on the same AWS S3 / R2 / B2 / MinIO account share a single HTTP/TLS connection pool.
     *
     * @param array<string, mixed> $options
     */
    private function hashS3ClientOptions(array $options): string
    {
        if ($options === []) {
            return '0';
        }

        $clientKeys = [
            'endpoint', 'region', 'version', 'key', 'secret', 'token',
            'use_path_style_endpoint', 'ca_bundle', 'request_checksum_calculation',
            'response_checksum_validation', 'connect_timeout', 'timeout',
        ];
        $normalized = [];
        foreach ($clientKeys as $k) {
            if (array_key_exists($k, $options)) {
                $normalized[$k] = $options[$k];
            }
        }

        return hash('sha256', (string) json_encode($normalized, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function createLocalFilesystem(VolumeConfig $volume): FilesystemOperator
    {
        if ($volume->path === null || $volume->path === '') {
            throw new FileManagerException(sprintf('Volume "%s" requires a non-empty local path.', $volume->name));
        }

        $resolvedPath = $this->pathResolver->resolve($volume->path);
        if (!is_dir($resolvedPath)) {
            $dirMode = $volume->private ? 0750 : 0775;
            if (!@mkdir($resolvedPath, $dirMode, true) && !is_dir($resolvedPath)) {
                throw new FileManagerException('Unable to initialize storage directory.', 'errors.storage_unavailable');
            }
        }

        $filesystem = new Filesystem(new ConfinedLocalFilesystemAdapter($resolvedPath));
        $this->managedLocalFilesystems[$filesystem] = true;

        return $filesystem;
    }

    /**
     * Creates a configured AWS S3Client context for presigned direct uploads (AWS S3, Cloudflare R2, Backblaze B2, MinIO).
     *
     * @return array{client: S3Client, bucket: string, prefix: string, acl: ?string}
     */
    public function createS3PresignContext(VolumeConfig $volume): array
    {
        if ($volume->driver !== 'AwsS3') {
            throw new FileManagerException(sprintf('Presigned direct uploads require an AwsS3 volume (got "%s").', $volume->driver), 'errors.direct_upload_unsupported');
        }

        if (!class_exists(S3Client::class)) {
            throw new FileManagerException('To use presigned S3 direct uploads, install "aws/aws-sdk-php".', 'errors.direct_upload_unsupported');
        }

        $cacheKey = $this->buildCacheKey($volume);
        if (isset($this->s3PresignContexts[$cacheKey])) {
            return $this->s3PresignContexts[$cacheKey];
        }

        $options = $volume->driverOptions;
        $bucket = is_string($options['bucket'] ?? null) ? trim($options['bucket']) : '';
        if ($bucket === '') {
            throw new FileManagerException(sprintf('AwsS3 volume "%s" requires a "bucket" option.', $volume->name));
        }

        $clientConfig = $this->buildS3ClientConfig($options);
        $prefix = is_string($options['prefix'] ?? null)
            ? trim(str_replace('\\', '/', $this->pathResolver->resolve($options['prefix'])), '/')
            : '';

        $hasCustomEndpoint = isset($clientConfig['endpoint']);
        $hasExplicitAcl = is_string($options['acl'] ?? null) && $options['acl'] !== '';
        $disableAcl = isset($options['disable_acl'])
            ? (bool) $options['disable_acl']
            : ($hasCustomEndpoint && !$hasExplicitAcl);

        $clientPoolKey = $this->hashS3ClientOptions($options) . '::' . ($disableAcl ? '1' : '0');
        if (isset($this->s3Clients[$clientPoolKey])) {
            $client = $this->s3Clients[$clientPoolKey];
        } else {
            $client = new S3Client($clientConfig);
            if ($disableAcl) {
                $this->attachStripAclMiddleware($client);
            }
            if (count($this->s3Clients) >= 16) {
                $this->s3Clients = array_slice($this->s3Clients, -8, null, true);
            }
            $this->s3Clients[$clientPoolKey] = $client;
        }

        if (count($this->s3PresignContexts) >= 64) {
            $this->s3PresignContexts = array_slice($this->s3PresignContexts, -32, null, true);
        }

        return $this->s3PresignContexts[$cacheKey] = [
            'client' => $client,
            'bucket' => $bucket,
            'prefix' => $prefix,
            'acl' => (!$disableAcl && $hasExplicitAcl) ? $options['acl'] : null,
        ];
    }

    /**
     * Generates a short-lived AWS SigV4 presigned GetObject URL for direct browser downloads/previews
     * (zero PHP RAM/bandwidth streaming, native HTTP Byte-Range seeking on videos).
     */
    public function createPresignedGetUrl(
        VolumeConfig $volume,
        string $relativePath,
        int $ttlSeconds,
        string $contentDisposition,
        string $contentType,
    ): string {
        $ctx = $this->createS3PresignContext($volume);
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . ltrim($relativePath, '/') : ltrim($relativePath, '/');
        $safeTtl = max(60, min(3600, $ttlSeconds));

        $cmd = $ctx['client']->getCommand('GetObject', [
            'Bucket' => $ctx['bucket'],
            'Key' => $objectKey,
            'ResponseContentDisposition' => $contentDisposition,
            'ResponseContentType' => $contentType,
        ]);

        return (string) $ctx['client']->createPresignedRequest($cmd, '+' . $safeTtl . ' seconds')->getUri();
    }

    /**
     * Performs a single S3 HeadObject round-trip using the cached S3Client context to retrieve
     * existence, size, Content-Type, and Last-Modified together (replacing 3–5 separate Flysystem calls).
     * Returns null when the volume is not AwsS3 or when $filesystem was not created by this factory.
     *
     * @return array{exists: bool, size: int, mimeType: string, lastModified: int, etag: string}|null
     */
    public function headS3Object(
        VolumeConfig $volume,
        string $relativePath,
        ?FilesystemOperator $filesystem = null,
    ): ?array {
        if ($volume->driver !== 'AwsS3' || !class_exists(S3Client::class)) {
            return null;
        }

        $cacheKey = $this->buildCacheKey($volume);
        if ($filesystem !== null && (($this->instances[$cacheKey] ?? null) !== $filesystem)) {
            return null;
        }

        $ctx = $this->createS3PresignContext($volume);
        $cleanRel = ltrim($relativePath, '/');
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $cleanRel : $cleanRel;

        try {
            $result = $ctx['client']->headObject([
                'Bucket' => $ctx['bucket'],
                'Key' => $objectKey,
            ]);
        } catch (Throwable $e) {
            $status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : null;
            $awsCode = method_exists($e, 'getAwsErrorCode') ? $e->getAwsErrorCode() : null;
            if ($status === 404 || (is_string($awsCode) && in_array($awsCode, ['NotFound', 'NoSuchKey'], true))) {
                return ['exists' => false, 'size' => 0, 'mimeType' => '', 'lastModified' => 0, 'etag' => ''];
            }

            throw $e;
        }

        $rawLastModified = $result['LastModified'] ?? null;
        $lastModified = $rawLastModified instanceof DateTimeInterface
            ? $rawLastModified->getTimestamp()
            : (is_numeric($rawLastModified) ? (int) $rawLastModified : 0);

        return [
            'exists' => true,
            'size' => max(0, (int) ($result['ContentLength'] ?? 0)),
            'mimeType' => is_string($result['ContentType'] ?? null) ? trim($result['ContentType']) : '',
            'lastModified' => $lastModified,
            'etag' => is_string($result['ETag'] ?? null) ? trim($result['ETag']) : '',
        ];
    }

    /**
     * Fetches up to `$maxBytes` of an S3 object in a single HTTP Byte-Range `GetObject` request,
     * returning both the prefix content and total object byte length (`ContentRange` / `ContentLength`)
     * without downloading full multi-MB files or issuing separate `HeadObject` round-trips.
     * Returns null when the volume is not AwsS3 or when $filesystem is not owned by this factory.
     *
     * @return array{exists: bool, content: string, size: int}|null
     */
    public function readS3ObjectRange(
        VolumeConfig $volume,
        string $relativePath,
        int $maxBytes,
        ?FilesystemOperator $filesystem = null,
        int $offset = 0,
    ): ?array {
        if ($volume->driver !== 'AwsS3' || !class_exists(S3Client::class)) {
            return null;
        }

        $cacheKey = $this->buildCacheKey($volume);
        if ($filesystem !== null && (($this->instances[$cacheKey] ?? null) !== $filesystem)) {
            return null;
        }

        $ctx = $this->createS3PresignContext($volume);
        $cleanRel = ltrim($relativePath, '/');
        $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $cleanRel : $cleanRel;
        $safeMax = max(1, $maxBytes);
        $safeOffset = max(0, $offset);
        $rangeEnd = $safeOffset > PHP_INT_MAX - ($safeMax - 1) ? PHP_INT_MAX : ($safeOffset + $safeMax - 1);

        try {
            $result = $ctx['client']->getObject([
                'Bucket' => $ctx['bucket'],
                'Key' => $objectKey,
                'Range' => sprintf('bytes=%d-%d', $safeOffset, $rangeEnd),
                '@http' => ['stream' => true],
            ]);
        } catch (Throwable $e) {
            $status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : null;
            $awsCode = method_exists($e, 'getAwsErrorCode') ? $e->getAwsErrorCode() : null;
            if ($status === 404 || (is_string($awsCode) && in_array($awsCode, ['NotFound', 'NoSuchKey'], true))) {
                return ['exists' => false, 'content' => '', 'size' => 0];
            }
            if ($status === 416 || $awsCode === 'InvalidRange') {
                // Recover actual object size from Content-Range (`bytes */N`) when offset is past EOF.
                $resp = method_exists($e, 'getResponse') ? $e->getResponse() : null;
                $cr = is_object($resp) && method_exists($resp, 'getHeaderLine')
                    ? (string) $resp->getHeaderLine('Content-Range')
                    : '';
                $actualSize = preg_match('/\/(\d+)\s*$/', $cr, $m) === 1 ? max(0, (int) $m[1]) : 0;

                return ['exists' => true, 'content' => '', 'size' => $actualSize];
            }

            throw $e;
        }

        $body = $result['Body'] ?? null;
        $meta = $result['@metadata'] ?? null;
        $statusCode = is_array($meta) ? ($meta['statusCode'] ?? null) : null;
        $contentRange = is_string($result['ContentRange'] ?? null) ? $result['ContentRange'] : '';
        $skipBytes = ($safeOffset > 0 && $statusCode === 200 && $contentRange === '') ? $safeOffset : 0;
        $content = $this->readBoundedPsrBody($body, $safeMax, $skipBytes);

        $totalSize = strlen($content);
        if (preg_match('/\/(\d+)\s*$/', $contentRange, $m) === 1) {
            $totalSize = max(0, (int) $m[1]);
        } elseif (is_numeric($result['ContentLength'] ?? null)) {
            $totalSize = max(0, (int) $result['ContentLength']);
        }

        return [
            'exists' => true,
            'content' => $content,
            'size' => $totalSize,
        ];
    }

    /**
     * Fetches up to `$maxBytes` prefixes of multiple S3 objects concurrently via `Aws\CommandPool`
     * (default concurrency 6) so duplicate-candidate prefix filtering avoids N sequential range RTTs.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, array{exists: bool, content: string}>
     */
    public function batchReadS3ObjectRanges(
        VolumeConfig $volume,
        array $relativePaths,
        int $maxBytes,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($relativePaths) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];
        $safeMax = max(1, $maxBytes);
        $rangeHeader = sprintf('bytes=0-%d', $safeMax - 1);

        $orderedPaths = array_values(array_unique(array_filter($relativePaths, static fn (string $p): bool => ltrim($p, '/') !== '')));
        if (count($orderedPaths) < 2) {
            return [];
        }

        $commands = [];
        foreach ($orderedPaths as $rel) {
            $cleanRel = ltrim($rel, '/');
            $objectKey = $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel;
            $commands[] = $client->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key' => $objectKey,
                'Range' => $rangeHeader,
                '@http' => ['stream' => true],
            ]);
        }

        $results = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            function (mixed $result, int|string $index) use (&$results, $orderedPaths, $safeMax): void {
                $idx = (int) $index;
                if (!isset($orderedPaths[$idx]) || !($result instanceof ArrayAccess || is_array($result))) {
                    return;
                }
                $content = $this->readBoundedPsrBody($result['Body'] ?? null, $safeMax);
                $results[$orderedPaths[$idx]] = ['exists' => true, 'content' => $content];
            },
            static function (mixed $reason, int|string $index) use (&$results, $orderedPaths): void {
                $idx = (int) $index;
                if (!isset($orderedPaths[$idx]) || !is_object($reason)) {
                    return;
                }
                $status = method_exists($reason, 'getStatusCode') ? (int) $reason->getStatusCode() : null;
                $awsCode = method_exists($reason, 'getAwsErrorCode') ? (string) $reason->getAwsErrorCode() : null;
                if ($status === 404 || ($awsCode !== null && in_array($awsCode, ['NotFound', 'NoSuchKey'], true))) {
                    $results[$orderedPaths[$idx]] = ['exists' => false, 'content' => ''];
                } elseif ($status === 416 || $awsCode === 'InvalidRange') {
                    $results[$orderedPaths[$idx]] = ['exists' => true, 'content' => ''];
                }
            },
        );

        return $results;
    }

    /**
     * Fetches multiple small S3 objects (e.g. `.trash/<id>/.meta.json` sidecars) concurrently via
     * `Aws\CommandPool` (default concurrency 6) instead of N sequential GetObject round-trips.
     * Returns an empty map when the volume is not AwsS3, $filesystem is not owned by this factory,
     * or `Aws\CommandPool` is unavailable so callers fall back cleanly.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, string>
     */
    public function batchReadS3Objects(
        VolumeConfig $volume,
        array $relativePaths,
        ?FilesystemOperator $filesystem = null,
        int $maxBytesPerObject = 65536,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($relativePaths) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];
        $orderedPaths = array_values(array_unique(array_filter(
            $relativePaths,
            static fn (string $path): bool => ltrim($path, '/') !== '',
        )));
        if (count($orderedPaths) < 2) {
            return [];
        }
        $safeMax = max(1, $maxBytesPerObject);
        $commands = [];
        foreach ($orderedPaths as $rel) {
            $cleanRel = ltrim($rel, '/');
            $objectKey = $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel;
            $commands[] = $client->getCommand('GetObject', [
                'Bucket' => $bucket,
                'Key' => $objectKey,
                'Range' => sprintf('bytes=0-%d', $safeMax),
                '@http' => ['stream' => true],
            ]);
        }

        $results = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            function (mixed $result, int|string $index) use (&$results, $orderedPaths, $safeMax): void {
                $idx = (int) $index;
                if (!isset($orderedPaths[$idx]) || !($result instanceof ArrayAccess || is_array($result))) {
                    return;
                }
                $body = $result['Body'] ?? null;
                if (is_object($body) && method_exists($body, 'read')) {
                    $buf = $this->readBoundedPsrBody($body, $safeMax + 1);
                    if (strlen($buf) <= $safeMax) {
                        $results[$orderedPaths[$idx]] = $buf;
                    }
                } elseif (is_string($body) && strlen($body) <= $safeMax) {
                    $results[$orderedPaths[$idx]] = $body;
                }
            },
            static function (mixed $reason, int|string $index) use (&$results, $orderedPaths): void {
                $idx = (int) $index;
                if (
                    isset($orderedPaths[$idx])
                    && is_object($reason)
                    && (
                        (method_exists($reason, 'getStatusCode') && (int) $reason->getStatusCode() === 416)
                        || (method_exists($reason, 'getAwsErrorCode') && (string) $reason->getAwsErrorCode() === 'InvalidRange')
                    )
                ) {
                    $resp = method_exists($reason, 'getResponse') ? $reason->getResponse() : null;
                    $contentRange = is_object($resp) && method_exists($resp, 'getHeaderLine')
                        ? trim((string) $resp->getHeaderLine('Content-Range'))
                        : '';
                    if ($contentRange === '' || str_ends_with($contentRange, '/0')) {
                        $results[$orderedPaths[$idx]] = '';
                    }
                }
            },
        );

        return $results;
    }

    /**
     * Streams multiple S3 objects directly to local temp files concurrently via `Aws\CommandPool`
     * (default concurrency 6) for fast cloud ZIP assembly without buffering files in PHP RAM.
     * Short-circuits immediately when $maxTotalBytes > 0 and cumulative downloaded bytes exceed it.
     *
     * @param list<array{path: string, tempFile: string, maxBytes: int}> $targets
     *
     * @return array{files: array<string, int>, exceededTotal: bool, oversized: array<string, int>}
     */
    public function batchDownloadS3ObjectsToTemp(
        VolumeConfig $volume,
        array $targets,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
        int $maxTotalBytes = 0,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($targets) < 2 || !class_exists(EachPromise::class)) {
            return ['files' => [], 'exceededTotal' => false, 'oversized' => []];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];
        $safeConcurrency = max(1, min(10, $concurrency));
        $downloaded = [];
        $oversized = [];
        /** @var array<int, object> $inFlight */
        $inFlight = [];
        $state = new class {
            public bool $exceeded = false;
            public int $bytes = 0;
        };

        $promiseGenerator = (static function () use ($targets, $client, $bucket, $prefix, $state, &$inFlight): Generator {
            foreach ($targets as $idx => $entry) {
                if ($state->exceeded) {
                    break;
                }
                $cleanRel = ltrim($entry['path'], '/');
                $objectKey = $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel;
                $cmdArgs = [
                    'Bucket' => $bucket,
                    'Key' => $objectKey,
                    'SaveAs' => $entry['tempFile'],
                ];
                // Cap S3 transfer at maxBytes + 1 bytes so an unexpectedly huge object can never exhaust
                // /tmp or egress bandwidth before filesize() classification runs.
                if ($entry['maxBytes'] > 0) {
                    $cmdArgs['Range'] = sprintf('bytes=0-%d', $entry['maxBytes']);
                }
                $promise = $client->executeAsync($client->getCommand('GetObject', $cmdArgs));
                if (is_object($promise)) {
                    $inFlight[$idx] = $promise;
                }
                yield $idx => $promise;
            }
        })();

        $pool = new EachPromise($promiseGenerator, [
            'concurrency' => static fn (): int => $state->exceeded ? 0 : $safeConcurrency,
            'fulfilled' => function (mixed $result, int|string $index) use (&$downloaded, &$oversized, &$inFlight, $state, $targets, $maxTotalBytes): void {
                $idx = (int) $index;
                unset($inFlight[$idx]);
                $body = (is_array($result) || $result instanceof ArrayAccess) ? ($result['Body'] ?? null) : null;
                $this->closeStreamIfInitialized($body);
                unset($result);
                if (!isset($targets[$idx])) {
                    return;
                }
                $tempFile = $targets[$idx]['tempFile'];
                if ($state->exceeded) {
                    @unlink($tempFile);

                    return;
                }
                $maxBytes = $targets[$idx]['maxBytes'];
                clearstatcache(true, $tempFile);
                $size = @filesize($tempFile);
                if (!is_int($size) || ($maxBytes > 0 && $size > $maxBytes)) {
                    @unlink($tempFile);
                    if (is_int($size) && $maxBytes > 0 && $size > $maxBytes) {
                        $oversized[$targets[$idx]['path']] = $size;
                        // Only abort remaining items when a cumulative cap ($maxTotalBytes > 0, e.g. ZIP assembly)
                        // applies; per-file CLI batch workers skip oversized files individually without aborting peers.
                        if ($maxTotalBytes > 0) {
                            $state->exceeded = true;
                            $this->cancelPendingTransfers($inFlight);
                        }
                    }

                    return;
                }
                if ($maxTotalBytes > 0 && ($state->bytes + $size) > $maxTotalBytes) {
                    @unlink($tempFile);
                    $state->exceeded = true;
                    $this->cancelPendingTransfers($inFlight);

                    return;
                }
                $state->bytes += $size;
                $downloaded[$targets[$idx]['path']] = $size;
            },
            'rejected' => function (mixed $reason, int|string $index) use (&$downloaded, &$inFlight, $state, $targets): void {
                $idx = (int) $index;
                unset($inFlight[$idx]);
                $resp = is_object($reason) && method_exists($reason, 'getResponse') ? $reason->getResponse() : null;
                $respBody = is_object($resp) && method_exists($resp, 'getBody') ? $resp->getBody() : null;
                $this->closeStreamIfInitialized($respBody);
                if (!isset($targets[$idx])) {
                    return;
                }
                if ($state->exceeded) {
                    @unlink($targets[$idx]['tempFile']);

                    return;
                }
                // By RFC 9110 §14.1.2, `Range: bytes=0-$maxBytes` ($maxBytes > 0) is satisfiable for any
                // object with size >= 1; HTTP 416 / InvalidRange with absent or `*/0` Content-Range indicates
                // a genuinely 0-byte object (AWS S3 often omits Content-Range on 416 responses).
                if (
                    $targets[$idx]['maxBytes'] > 0
                    && is_object($reason)
                    && (
                        (method_exists($reason, 'getStatusCode') && (int) $reason->getStatusCode() === 416)
                        || (method_exists($reason, 'getAwsErrorCode') && (string) $reason->getAwsErrorCode() === 'InvalidRange')
                    )
                ) {
                    $contentRange = is_object($resp) && method_exists($resp, 'getHeaderLine')
                        ? trim((string) $resp->getHeaderLine('Content-Range'))
                        : '';
                    if ($contentRange === '' || str_ends_with($contentRange, '/0')) {
                        if (@file_put_contents($targets[$idx]['tempFile'], '') !== false) {
                            $downloaded[$targets[$idx]['path']] = 0;

                            return;
                        }
                    }
                }
                @unlink($targets[$idx]['tempFile']);
            },
        ]);
        try {
            $pool->promise()->wait();
        } finally {
            $this->cancelPendingTransfers($inFlight);
        }

        return ['files' => $downloaded, 'exceededTotal' => $state->exceeded, 'oversized' => $oversized];
    }

    private function readBoundedPsrBody(mixed $body, int $maxBytes, int $skipBytes = 0): string
    {
        $safeMax = max(1, $maxBytes);
        $safeSkip = max(0, $skipBytes);
        if (is_string($body)) {
            return substr($body, $safeSkip, $safeMax);
        }
        if (!is_object($body) || !method_exists($body, 'read')) {
            return '';
        }

        $content = '';
        try {
            $remainingSkip = $safeSkip;
            while ($remainingSkip > 0 && (!method_exists($body, 'eof') || !$body->eof())) {
                $discardLen = min(65536, $remainingSkip);
                $discard = $body->read($discardLen);
                if (!is_string($discard) || $discard === '') {
                    return '';
                }
                $remainingSkip -= strlen($discard);
            }

            $remaining = $safeMax;
            while ($remaining > 0 && (!method_exists($body, 'eof') || !$body->eof())) {
                $chunk = $body->read($remaining);
                if (!is_string($chunk) || $chunk === '') {
                    break;
                }
                $content .= $chunk;
                $remaining -= strlen($chunk);
            }
        } finally {
            $this->closeStreamIfInitialized($body);
        }

        return $content;
    }

    /**
     * @param array<int, object> $inFlight
     */
    private function cancelPendingTransfers(array &$inFlight): void
    {
        $pending = $inFlight;
        $inFlight = [];
        foreach ($pending as $promise) {
            if (method_exists($promise, 'cancel')) {
                try {
                    $promise->cancel();
                } catch (Throwable) {
                    // Best-effort cancellation of sibling transfers.
                }
            }
        }
    }

    private function closeStreamIfInitialized(mixed $stream): void
    {
        if (!is_object($stream) || !method_exists($stream, 'close')) {
            return;
        }
        if (class_exists(LazyOpenStream::class) && $stream instanceof LazyOpenStream) {
            try {
                if (!(new ReflectionProperty(LazyOpenStream::class, 'stream'))->isInitialized($stream)) {
                    return;
                }
            } catch (Throwable) {
                return;
            }
        }
        try {
            $stream->close();
        } catch (Throwable) {
            // Best-effort file handle release.
        }
    }

    /**
     * Copies multiple S3 objects within the same bucket concurrently via `Aws\CommandPool`
     * (default concurrency 6) for fast cloud folder copy/move/rename/trash operations.
     * Objects >= 5 GiB are skipped so callers fall back to Flysystem multipart copy.
     *
     * @param list<array{src: string, dest: string, size?: ?int}> $pairs
     *
     * @return array<string, true> Map of source relative path => true for succeeded copies
     */
    public function batchCopyS3Objects(
        VolumeConfig $volume,
        array $pairs,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($pairs) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];
        $acl = $ctx['acl'];
        $encodedBucket = rawurlencode($bucket);

        $eligible = [];
        $commands = [];
        foreach ($pairs as $pair) {
            if (($pair['size'] ?? 0) >= 5_368_709_120) {
                continue;
            }
            $srcRel = ltrim($pair['src'], '/');
            $destRel = ltrim($pair['dest'], '/');
            $srcKey = $prefix !== '' ? $prefix . '/' . $srcRel : $srcRel;
            $destKey = $prefix !== '' ? $prefix . '/' . $destRel : $destRel;
            $encodedSrcKey = implode('/', array_map('rawurlencode', explode('/', $srcKey)));
            $params = [
                'Bucket' => $bucket,
                'Key' => $destKey,
                'CopySource' => $encodedBucket . '/' . $encodedSrcKey,
            ];
            if ($acl !== null) {
                $params['ACL'] = $acl;
            }
            $eligible[] = $pair['src'];
            $commands[] = $client->getCommand('CopyObject', $params);
        }

        if (count($commands) < 2) {
            return [];
        }

        $copied = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            static function (mixed $result, int|string $index) use (&$copied, $eligible): void {
                unset($result);
                $idx = (int) $index;
                if (isset($eligible[$idx])) {
                    $copied[$eligible[$idx]] = true;
                }
            },
            static function (): void {
                // Any rejected pair stays absent from $copied so the caller falls back to $filesystem->copy().
            },
        );

        return $copied;
    }

    /**
     * Deletes multiple S3 objects in chunks of 1,000 via AWS S3 `DeleteObjects` batch API.
     * Returns only keys confirmed deleted by the provider; unconfirmed keys fall back to single deletes.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, true> Map of relative path => true for confirmed deleted objects
     */
    public function batchDeleteS3Objects(
        VolumeConfig $volume,
        array $relativePaths,
        ?FilesystemOperator $filesystem = null,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($relativePaths) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];

        $keyToRel = [];
        $objects = [];
        foreach (array_unique($relativePaths) as $rel) {
            $cleanRel = ltrim($rel, '/');
            if ($cleanRel === '') {
                continue;
            }
            $objectKey = $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel;
            if (isset($keyToRel[$objectKey])) {
                continue;
            }
            $keyToRel[$objectKey] = $rel;
            $objects[] = ['Key' => $objectKey];
        }

        if (count($objects) < 2) {
            return [];
        }

        $deleted = [];
        foreach (array_chunk($objects, 1000) as $chunk) {
            try {
                $result = $client->deleteObjects([
                    'Bucket' => $bucket,
                    'Delete' => [
                        'Objects' => $chunk,
                        'Quiet' => false,
                    ],
                ]);
            } catch (Throwable) {
                continue;
            }

            $errorKeys = [];
            $errors = $result['Errors'] ?? null;
            if (is_array($errors)) {
                foreach ($errors as $err) {
                    if (is_array($err) && is_string($err['Key'] ?? null)) {
                        $errorKeys[$err['Key']] = true;
                    }
                }
            }

            $confirmed = $result['Deleted'] ?? null;
            if (is_array($confirmed)) {
                foreach ($confirmed as $item) {
                    $k = is_array($item) && is_string($item['Key'] ?? null) ? $item['Key'] : null;
                    if ($k !== null && !isset($errorKeys[$k]) && isset($keyToRel[$k])) {
                        $deleted[$keyToRel[$k]] = true;
                    }
                }
            }
        }

        return $deleted;
    }

    /**
     * Uploads multiple S3 objects (in-memory body or local source file) concurrently via `Aws\CommandPool`
     * (default concurrency 6) for fast bulk `.meta.json` sidecar persistence and ZIP cloud extraction.
     *
     * @param list<array{path: string, body?: string, sourceFile?: string, contentType?: string}> $objects
     *
     * @return array<string, true> Map of relative path => true for succeeded uploads
     */
    public function batchWriteS3Objects(
        VolumeConfig $volume,
        array $objects,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($objects) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];
        $acl = $ctx['acl'];

        $eligible = [];
        $commands = [];
        foreach ($objects as $obj) {
            $cleanRel = ltrim($obj['path'], '/');
            if ($cleanRel === '') {
                continue;
            }
            $objectKey = $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel;
            $params = [
                'Bucket' => $bucket,
                'Key' => $objectKey,
            ];
            if (isset($obj['sourceFile']) && is_file($obj['sourceFile'])) {
                $params['SourceFile'] = $obj['sourceFile'];
            } elseif (isset($obj['body'])) {
                $params['Body'] = $obj['body'];
            } else {
                continue;
            }
            if (isset($obj['contentType']) && $obj['contentType'] !== '') {
                $params['ContentType'] = $obj['contentType'];
            }
            if ($acl !== null) {
                $params['ACL'] = $acl;
            }
            $eligible[] = $obj['path'];
            $commands[] = $client->getCommand('PutObject', $params);
        }

        if (count($commands) < 2) {
            return [];
        }

        $written = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            static function (mixed $result, int|string $index) use (&$written, $eligible): void {
                unset($result);
                $idx = (int) $index;
                if (isset($eligible[$idx])) {
                    $written[$eligible[$idx]] = true;
                }
            },
            static function (): void {
                // Any rejected object stays absent from $written so caller falls back to $filesystem->write/writeStream.
            },
        );

        return $written;
    }

    /**
     * Issues concurrent S3 `HeadObject` calls via `Aws\CommandPool` to validate existence and file size
     * for multiple paths in parallel instead of sequential per-item probes.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, array{exists: bool, size: int, lastModified: int}>
     */
    public function batchHeadS3Objects(
        VolumeConfig $volume,
        array $relativePaths,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($relativePaths) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];

        $ordered = array_values(array_unique(array_filter($relativePaths, static fn (string $p): bool => ltrim($p, '/') !== '')));
        if (count($ordered) < 2) {
            return [];
        }

        $commands = [];
        foreach ($ordered as $rel) {
            $cleanRel = ltrim($rel, '/');
            $commands[] = $client->getCommand('HeadObject', [
                'Bucket' => $bucket,
                'Key' => $prefix !== '' ? $prefix . '/' . $cleanRel : $cleanRel,
            ]);
        }

        $results = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            static function (mixed $result, int|string $index) use (&$results, $ordered): void {
                $idx = (int) $index;
                if (!isset($ordered[$idx]) || !($result instanceof ArrayAccess || is_array($result))) {
                    return;
                }
                $lm = $result['LastModified'] ?? null;
                $ts = $lm instanceof DateTimeInterface ? $lm->getTimestamp() : (is_int($lm) ? $lm : 0);
                $results[$ordered[$idx]] = [
                    'exists' => true,
                    'size' => isset($result['ContentLength']) ? max(0, (int) $result['ContentLength']) : 0,
                    'lastModified' => $ts,
                ];
            },
            static function (mixed $reason, int|string $index) use (&$results, $ordered): void {
                $idx = (int) $index;
                if (!isset($ordered[$idx])) {
                    return;
                }
                $isNotFound = is_object($reason) && (
                    (method_exists($reason, 'getStatusCode') && (int) $reason->getStatusCode() === 404)
                    || (method_exists($reason, 'getAwsErrorCode') && in_array((string) $reason->getAwsErrorCode(), ['NotFound', 'NoSuchKey'], true))
                );
                if ($isNotFound) {
                    $results[$ordered[$idx]] = ['exists' => false, 'size' => 0, 'lastModified' => 0];
                }
            },
        );

        return $results;
    }

    /**
     * Checks existence of multiple S3 directory prefixes concurrently via batched `ListObjectsV2`
     * (`Delimiter: '/'`, `MaxKeys: 1`) calls, avoiding sequential N+1 directory probes during bulk operations.
     *
     * @param list<string> $relativePaths
     *
     * @return array<string, bool>
     */
    public function batchCheckS3DirectoriesExist(
        VolumeConfig $volume,
        array $relativePaths,
        ?FilesystemOperator $filesystem = null,
        int $concurrency = 6,
    ): array {
        if (!$this->canRunS3CommandPool($volume, $filesystem) || count($relativePaths) < 2) {
            return [];
        }

        $ctx = $this->createS3PresignContext($volume);
        $client = $ctx['client'];
        $bucket = $ctx['bucket'];
        $prefix = $ctx['prefix'];

        $ordered = array_values(array_unique(array_filter($relativePaths, static fn (string $p): bool => trim($p, '/') !== '')));
        if (count($ordered) < 2) {
            return [];
        }

        $commands = [];
        foreach ($ordered as $rel) {
            $cleanRel = trim($rel, '/');
            $dirPrefix = ($prefix !== '' ? $prefix . '/' : '') . $cleanRel . '/';
            $commands[] = $client->getCommand('ListObjectsV2', [
                'Bucket' => $bucket,
                'Prefix' => $dirPrefix,
                'Delimiter' => '/',
                'MaxKeys' => 1,
            ]);
        }

        $results = [];
        $this->executeS3CommandPool(
            $client,
            $commands,
            $concurrency,
            static function (mixed $result, int|string $index) use (&$results, $ordered): void {
                $idx = (int) $index;
                if (!isset($ordered[$idx]) || !($result instanceof ArrayAccess || is_array($result))) {
                    return;
                }
                $contents = $result['Contents'] ?? [];
                $prefixes = $result['CommonPrefixes'] ?? [];
                $results[$ordered[$idx]] = (is_array($contents) && $contents !== []) || (is_array($prefixes) && $prefixes !== []);
            },
            static function (mixed $reason, int|string $index) use (&$results, $ordered): void {
                $idx = (int) $index;
                if (!isset($ordered[$idx])) {
                    return;
                }
                $isNotFound = is_object($reason) && (
                    (method_exists($reason, 'getStatusCode') && (int) $reason->getStatusCode() === 404)
                    || (method_exists($reason, 'getAwsErrorCode') && in_array((string) $reason->getAwsErrorCode(), ['NotFound', 'NoSuchKey'], true))
                );
                if ($isNotFound) {
                    $results[$ordered[$idx]] = false;
                }
            },
        );

        return $results;
    }

    /**
     * Opens a streaming PHP resource for an inclusive byte range of an S3 object (`Range: bytes=$start-$end`)
     * so proxied video/audio/PDF downloads serve HTTP 206 Partial Content without fetching from byte 0.
     *
     * @return resource|null
     */
    public function openS3ObjectRangeStream(
        VolumeConfig $volume,
        string $relativePath,
        int $start,
        int $end,
        ?FilesystemOperator $filesystem = null,
    ): mixed {
        if ($start < 0 || $end < $start || !$this->canRunS3CommandPool($volume, $filesystem)) {
            return null;
        }

        try {
            $ctx = $this->createS3PresignContext($volume);
            $cleanRel = ltrim($relativePath, '/');
            $objectKey = $ctx['prefix'] !== '' ? $ctx['prefix'] . '/' . $cleanRel : $cleanRel;
            $result = $ctx['client']->getObject([
                'Bucket' => $ctx['bucket'],
                'Key' => $objectKey,
                'Range' => sprintf('bytes=%d-%d', $start, $end),
                '@http' => ['stream' => true],
            ]);
            $body = $result['Body'] ?? null;
            $meta = $result['@metadata'] ?? null;
            $statusCode = is_array($meta) ? ($meta['statusCode'] ?? null) : null;
            $contentRange = is_string($result['ContentRange'] ?? null) ? $result['ContentRange'] : '';
            if (
                $statusCode !== 206
                || ($contentRange !== '' && (preg_match('/^bytes\s+(\d+)-(\d+)\//i', $contentRange, $m) !== 1 || (int) $m[1] !== $start))
            ) {
                $this->closeStreamIfInitialized($body);

                return null;
            }
            if (is_object($body) && method_exists($body, 'detach')) {
                $stream = $body->detach();
                if (is_resource($stream)) {
                    return $stream;
                }
            }
            $this->closeStreamIfInitialized($body);
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    public function canRunS3CommandPool(VolumeConfig $volume, ?FilesystemOperator $filesystem = null): bool
    {
        if ($volume->driver !== 'AwsS3' || !class_exists(S3Client::class) || !class_exists(CommandPool::class)) {
            return false;
        }

        if ($filesystem === null) {
            return true;
        }

        $cacheKey = $this->buildCacheKey($volume);

        return ($this->instances[$cacheKey] ?? null) === $filesystem;
    }

    /**
     * @param iterable<int, mixed>                             $commands
     * @param callable(mixed, int|string, mixed=): void        $onFulfilled
     * @param (callable(mixed, int|string, mixed=): void)|null $onRejected
     */
    private function executeS3CommandPool(
        S3Client $client,
        iterable $commands,
        int $concurrency,
        callable $onFulfilled,
        ?callable $onRejected = null,
    ): void {
        $options = [
            'concurrency' => max(1, min(10, $concurrency)),
            'fulfilled' => $onFulfilled,
            'preserve_iterator_keys' => true,
        ];
        if ($onRejected !== null) {
            $options['rejected'] = $onRejected;
        }

        $pool = new CommandPool($client, $commands, $options);
        $pool->promise()->wait();
    }

    private function createS3Filesystem(VolumeConfig $volume): FilesystemOperator
    {
        if (!class_exists(AwsS3V3Adapter::class) || !class_exists(S3Client::class)) {
            throw new FileManagerException('To use AwsS3 driver, install "league/flysystem-aws-s3-v3" and "aws/aws-sdk-php".');
        }

        $ctx = $this->createS3PresignContext($volume);
        $options = $volume->driverOptions;
        $filesystemConfig = [
            Config::OPTION_RETAIN_VISIBILITY => isset($options['retain_visibility']) && (bool) $options['retain_visibility'],
        ];
        if ($ctx['acl'] !== null) {
            $filesystemConfig['ACL'] = $ctx['acl'];
        }

        return new Filesystem(new AwsS3V3Adapter($ctx['client'], $ctx['bucket'], $ctx['prefix']), $filesystemConfig);
    }

    private function attachStripAclMiddleware(S3Client $client): void
    {
        $client->getHandlerList()->appendInit(static function (callable $handler): callable {
            return static function ($command, $request = null) use ($handler) {
                if ($command instanceof ArrayAccess && isset($command['ACL'])) {
                    unset($command['ACL']);
                }

                return $handler($command, $request);
            };
        }, 'liveux_fm_strip_acl');
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function buildS3ClientConfig(array $options): array
    {
        $version = $options['version'] ?? null;
        $region = $options['region'] ?? null;

        $clientConfig = [
            'version' => is_string($version) && $version !== '' ? $version : 'latest',
            'region' => is_string($region) && $region !== '' ? $region : 'us-east-1',
        ];

        $endpoint = is_string($options['endpoint'] ?? null) ? trim($options['endpoint']) : '';
        $hasCustomEndpoint = $endpoint !== '';
        if ($hasCustomEndpoint) {
            $clientConfig['endpoint'] = $endpoint;
        }

        $clientConfig = $this->applyS3ChecksumOptions($clientConfig, $options, $hasCustomEndpoint);

        if (isset($options['use_path_style_endpoint'])) {
            $clientConfig['use_path_style_endpoint'] = (bool) $options['use_path_style_endpoint'];
        }

        $key = $options['key'] ?? null;
        $secret = $options['secret'] ?? null;
        $token = $options['token'] ?? null;
        if (is_string($key) && $key !== '' && is_string($secret) && $secret !== '') {
            $creds = [
                'key' => $key,
                'secret' => $secret,
            ];
            if (is_string($token) && $token !== '') {
                $creds['token'] = $token;
            }
            $clientConfig['credentials'] = $creds;
        }

        $caBundle = $options['ca_bundle'] ?? null;
        if (is_string($caBundle) && $caBundle !== '') {
            $clientConfig['http']['verify'] = $caBundle;
        }

        $connectTimeout = is_numeric($options['connect_timeout'] ?? null) ? max(1.0, min(60.0, (float) $options['connect_timeout'])) : 10.0;
        $requestTimeout = is_numeric($options['timeout'] ?? null) ? max(5.0, min(300.0, (float) $options['timeout'])) : 30.0;
        $clientConfig['http']['connect_timeout'] = $connectTimeout;
        $clientConfig['http']['timeout'] = $requestTimeout;

        return $clientConfig;
    }

    /**
     * Compatibility with aws/aws-sdk-php >= 3.337 on S3-compatible providers
     * (Cloudflare R2, Backblaze B2, Supabase Storage, MinIO, RustFS).
     *
     * @param array<string, mixed> $clientConfig
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function applyS3ChecksumOptions(array $clientConfig, array $options, bool $hasCustomEndpoint): array
    {
        $requestChecksum = $options['request_checksum_calculation'] ?? null;
        if (is_string($requestChecksum) && $requestChecksum !== '') {
            $clientConfig['request_checksum_calculation'] = $requestChecksum;
        } elseif ($hasCustomEndpoint) {
            $clientConfig['request_checksum_calculation'] = 'when_required';
        }

        $responseChecksum = $options['response_checksum_validation'] ?? null;
        if (is_string($responseChecksum) && $responseChecksum !== '') {
            $clientConfig['response_checksum_validation'] = $responseChecksum;
        } elseif ($hasCustomEndpoint) {
            $clientConfig['response_checksum_validation'] = 'when_required';
        }

        return $clientConfig;
    }

    private function resolveFlysystemService(VolumeConfig $volume): FilesystemOperator
    {
        $serviceId = is_string($volume->driverOptions['service'] ?? null) ? trim($volume->driverOptions['service']) : '';
        if ($serviceId === '') {
            throw new FileManagerException(sprintf('FlysystemService volume "%s" requires a "service" option.', $volume->name));
        }

        if ($this->serviceLocator === null || !$this->serviceLocator->has($serviceId)) {
            throw new FileManagerException('Configured storage service is unavailable.', 'errors.storage_unavailable');
        }

        $service = $this->serviceLocator->get($serviceId);
        if (!$service instanceof FilesystemOperator) {
            throw new FileManagerException(sprintf('Service "%s" must implement %s.', $serviceId, FilesystemOperator::class));
        }

        $rawPrefix = $volume->driverOptions['prefix'] ?? null;
        if (is_string($rawPrefix) && trim($rawPrefix) !== '') {
            $resolvedPrefix = trim(str_replace('\\', '/', $this->pathResolver->resolve($rawPrefix)), '/');
            if ($resolvedPrefix !== '') {
                return new PrefixedFilesystemOperator($service, $resolvedPrefix);
            }
        }

        return $service;
    }
}
