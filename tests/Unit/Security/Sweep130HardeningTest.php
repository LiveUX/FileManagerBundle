<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\ConfinedLocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class Sweep130HardeningTest extends TestCase
{
    public function testDoctrineLegacyMysqlDetectionAndCloudReservationWriteToHandle(): void
    {
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.18'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('10.11.6-MariaDB'));
        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('unknown-ver'));
        self::assertFalse(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0.19'));
        self::assertFalse(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.4.0'));

        $fp = fopen('php://temp', 'r+b');
        self::assertIsResource($fp);
        try {
            CloudPathReservationStore::writeToHandle($fp, ['alpha.txt' => 2000, 'beta.txt' => 2001]);
            CloudPathReservationStore::writeToHandle($fp, ['a.txt' => 2002]);
            rewind($fp);
            self::assertSame('{"a.txt":2002}', stream_get_contents($fp));

            $badKey = "\xB1\x31";
            $threw = false;
            try {
                CloudPathReservationStore::writeToHandle($fp, [$badKey => 2003]);
            } catch (RuntimeException) {
                $threw = true;
            }
            self::assertTrue($threw, 'Expected RuntimeException on json_encode failure.');
            rewind($fp);
            self::assertSame('{"a.txt":2002}', stream_get_contents($fp), 'Existing shard contents must stay intact on encode failure.');
        } finally {
            fclose($fp);
        }
    }

    public function testConfinedAdapterRootAndWindowsWalkAndVolumeRegistryEndpointDedup(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep130_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $rootAdapter = new ConfinedLocalFilesystemAdapter('/');
            $rootProp = new ReflectionProperty($rootAdapter, 'rootLocation');
            self::assertSame(DIRECTORY_SEPARATOR, $rootProp->getValue($rootAdapter));

            $adapter = new ConfinedLocalFilesystemAdapter($workDir);
            $walk = new ReflectionMethod($adapter, 'walkDirectory');
            $missing = iterator_to_array($walk->invoke($adapter, $workDir . DIRECTORY_SEPARATOR . 'does-not-exist', '', strtolower($workDir), false));
            self::assertSame([], $missing);

            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    's3_a' => ['driver' => 'AwsS3', 'bucket' => 'b', 'prefix' => 'p', 'service' => 's3', 'endpoint' => 'https://a.r2.example'],
                    's3_b' => ['driver' => 'AwsS3', 'bucket' => 'b', 'prefix' => 'p', 'service' => 's3', 'endpoint' => 'https://b.r2.example'],
                ],
                profiles: [
                    'p1' => ['volumes' => ['s3_a']],
                    'p2' => ['volumes' => ['s3_b']],
                ],
            );
            $resolver = new DynamicPathResolver();
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
            $all = $registry->getAllResolvedVolumes();
            self::assertCount(2, $all);
        } finally {
            @rmdir($workDir);
        }
    }

    public function testPickerDeepMultiDecodeAndMultiVolumeTrashSuffixGuard(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep130_pick_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    'v1' => ['driver' => 'LocalFileSystem', 'path' => $workDir, 'url_prefix' => '/uploads'],
                    'v2' => ['driver' => 'LocalFileSystem', 'path' => $workDir, 'url_prefix' => '/uploads/media'],
                ],
                profiles: [
                    'default' => [
                        'volumes' => ['v1', 'v2'],
                        'exclude_patterns' => ['/^secret$/i'],
                        'trash' => ['directory' => 'recycle'],
                    ],
                ],
            );
            $profile = $provider->getProfile('default');
            $method = new ReflectionMethod(FileManagerPickerType::class, 'isUrlAccessibleForProfile');
            $norm = new PathNormalizer();
            $guard = new FileSecurityGuard();

            self::assertFalse($method->invoke(null, '/uploads/%252573ecret/file.jpg', $profile, $norm, $guard, ['/uploads', '/uploads/media']));
            self::assertFalse($method->invoke(null, '/uploads/%25252e%25252e/file.jpg', $profile, $norm, $guard, ['/uploads', '/uploads/media']));
            self::assertFalse($method->invoke(null, '/uploads/users/99/recycle/file.jpg', $profile, $norm, $guard, ['/uploads', '/uploads/media']));
            // 7x nested percent-encoding exceeds bounded 6-round fixpoint and fails closed.
            self::assertFalse($method->invoke(null, '/uploads/%25252525252573ecret/file.jpg', $profile, $norm, $guard, ['/uploads', '/uploads/media']));
            self::assertTrue($method->invoke(null, '/uploads/public/logo.png', $profile, $norm, $guard, ['/uploads', '/uploads/media']));
        } finally {
            @rmdir($workDir);
        }
    }
}
