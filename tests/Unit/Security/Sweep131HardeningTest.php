<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Bridge\Doctrine\DoctrineDbalMetadataStorage;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use LiveUX\FileManagerBundle\Util\CloudPathReservationStore;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class Sweep131HardeningTest extends TestCase
{
    public function testDropzoneAllowsDotModifiedInputAttributesAndDeadBrowserMethodsRemoved(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep131_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['default' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: ['default' => ['volumes' => ['default']]],
            );
            $component = new DropzoneComponent(
                $provider,
                new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver())),
                new PathNormalizer(),
                new CsrfRequestValidator(),
                self::createStub(UrlGeneratorInterface::class),
            );
            $component->inputAttr = [
                'data-model.norender' => 'logo',
                'data-bad!attr' => 'ignored',
                'aria-label' => 'Logo upload',
            ];
            $safe = $component->getSafeInputAttributes();
            self::assertSame('logo', $safe['data-model.norender'] ?? null);
            self::assertSame('Logo upload', $safe['aria-label'] ?? null);
            self::assertArrayNotHasKey('data-bad!attr', $safe);

            self::assertFalse(method_exists(BrowserComponent::class, 'getInstanceId'));
            self::assertFalse(method_exists(BrowserComponent::class, 'getRootFolders'));
            self::assertFalse(method_exists(BrowserComponent::class, 'getDiagnostics'));
        } finally {
            @rmdir($workDir);
        }
    }

    public function testZeroPaddedContentLengthAcceptedInPresignedUploadController(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep131_cl_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['default' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: ['default' => ['volumes' => ['default']]],
            );
            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $guard = new FileSecurityGuard();
            $presignService = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $factory,
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: new EventDispatcher(),
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );
            $controller = new PresignedUploadController($provider, $presignService, new CsrfRequestValidator());
            $decode = new ReflectionMethod($controller, 'decodeJsonBody');

            $body = '{"profile":"default"}';
            $padded = str_repeat('0', 20) . strlen($body);
            $req = Request::create('/presign', 'POST', [], [], [], ['CONTENT_LENGTH' => $padded], $body);
            self::assertSame(['profile' => 'default'], $decode->invoke($controller, $req));
        } finally {
            @rmdir($workDir);
        }
    }

    public function testCloudReservationRestoreOnEncodeAndSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;
        $storeSrc = (string) file_get_contents($root . 'Util/CloudPathReservationStore.php');
        self::assertStringContainsString('$previousRaw = stream_get_contents($fp);', $storeSrc);
        self::assertStringContainsString('@ftruncate($fp, $totalLength) === false || @fflush($fp) === false', $storeSrc);

        $dbalSrc = (string) file_get_contents($root . 'Bridge/Doctrine/DoctrineDbalMetadataStorage.php');
        self::assertStringContainsString('$isLegacy = $serverVersion === \'\' || self::isLegacyMysqlServerVersion($serverVersion);', $dbalSrc);
        self::assertStringContainsString('sort($sortedExactHashes, SORT_STRING);', $dbalSrc);
        self::assertStringContainsString('sort($sortedPrefixQueries, SORT_STRING);', $dbalSrc);

        $imgSrc = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString('getVolumeForProfileWithContext($profile, $volStr, $requestDate)', $imgSrc);
        self::assertStringContainsString('getFilesystemWithContext($profile, $volume->name, $requestDate)', $imgSrc);

        $thumbSrc = (string) file_get_contents($root . 'Controller/ThumbnailController.php');
        self::assertStringContainsString('resolveRawVolume($rawVolume, $profile, $requestDate)', $thumbSrc);
        self::assertStringContainsString('getFilesystemWithContext($profile, $volume->name, $requestDate)', $thumbSrc);

        self::assertTrue(DoctrineDbalMetadataStorage::isLegacyMysqlServerVersion('8.0'));
        self::assertTrue(method_exists(CloudPathReservationStore::class, 'writeToHandle'));
    }
}
