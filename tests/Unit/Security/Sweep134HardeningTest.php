<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\ConfinedLocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class Sweep134HardeningTest extends TestCase
{
    public function testPresignedSizeLimitUsesMatchingTranslationPlaceholders(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep134_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    's3' => [
                        'driver' => 'AwsS3',
                        'driver_options' => [
                            'bucket' => 'bkt',
                            'region' => 'us-east-1',
                            'endpoint' => 'https://s3.example.test',
                        ],
                    ],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['s3'],
                        'upload_max_size' => '1K',
                        'direct_upload' => ['enabled' => true, 'max_size' => '1K'],
                        'security' => ['voter_enabled' => false, 'csrf_protection' => false],
                    ],
                ],
            );
            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $guard = new FileSecurityGuard();
            $service = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $factory,
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: new EventDispatcher(),
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );

            try {
                $service->initiate($provider->getProfile('default'), '', 'huge.png', 2048, 'image/png', 's3');
                self::fail('Expected UploadValidationException for oversized direct upload.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.file_too_large', $e->getTranslationKey());
                $params = $e->getTranslationParams();
                self::assertArrayHasKey('%name%', $params);
                self::assertArrayHasKey('%actual%', $params);
                self::assertArrayHasKey('%max%', $params);
                self::assertSame('huge.png', $params['%name%']);
            }
        } finally {
            @rmdir($workDir);
        }
    }

    public function testPosixRootIntermediateLockKeysAndSweep134SourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $quotaSrc = (string) file_get_contents($root . 'Service/StorageQuotaChecker.php');
        self::assertStringContainsString("\$basePrefix = 'local|' . (\$rootPath === '' ? '/' : \$rootPath);", $quotaSrc);

        $checker = (new ReflectionClass(StorageQuotaChecker::class))->newInstanceWithoutConstructor();
        $append = new ReflectionMethod($checker, 'appendIntermediateQuotaLockKeys');
        $keys = [];
        $append->invokeArgs($checker, ['local|', 'local|/var/uploads', &$keys]);
        self::assertContains('quota_' . substr(hash('sha256', 'local|/var'), 0, 3), $keys);
        self::assertContains('quota_' . substr(hash('sha256', 'local|/var/uploads'), 0, 3), $keys);

        $enrichSrc = (string) file_get_contents($root . 'Service/AssetEnrichmentService.php');
        self::assertStringContainsString('if ($this->metadataStorage instanceof ResetInterface) {', $enrichSrc);
        self::assertStringContainsString('$latest = $this->metadataStorage->get($canonical);', $enrichSrc);

        $dupSrc = (string) file_get_contents($root . 'Service/DuplicateDetector.php');
        self::assertStringContainsString("['index' => \$this->buildVolumeHashIndex(\$profile, \$volume->name), 'maxScanFiles' => \$maxScanFiles]", $dupSrc);

        $adapterSrc = (string) file_get_contents($root . 'Storage/ConfinedLocalFilesystemAdapter.php');
        self::assertStringContainsString('return $this->walkDirectory($fullPath, $basePrefix, $normalizedRoot, $deep);', $adapterSrc);
        self::assertStringContainsString('($isWindows && $this->normalizeComparablePath($resolved) !== $this->normalizeComparablePath($entryPath))', $adapterSrc);

        self::assertTrue(class_exists(AssetEnrichmentService::class));
        self::assertTrue(class_exists(DuplicateDetector::class));
        self::assertTrue(class_exists(ConfinedLocalFilesystemAdapter::class));
    }
}
