<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class Sweep136HardeningTest extends TestCase
{
    public function testVolumeRegistryDynamicScopeKeyAndAllResolvedVolumesIsolateDistinctIdentifierTenants(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep136_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $tokenStorage = new TokenStorage();
            $container = new Container();
            $container->set('security.token_storage', $tokenStorage);
            $container->set('security.authorization_checker', self::createStub(AuthorizationCheckerInterface::class));
            $resolver = new DynamicPathResolver(new Security($container));
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['shared' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: [
                    'scoped' => [
                        'volumes' => ['shared'],
                        'user_scope' => ['enabled' => true, 'prefix' => 'u', 'strategy' => 'identifier'],
                    ],
                ],
            );
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
            $profile = $provider->getProfile('scoped');

            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('tenant-alpha@example.com', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
            $keyA = $registry->getDynamicScopeKey($profile);
            $volsA = $registry->getAllResolvedVolumes();

            $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('tenant-beta@example.com', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
            $keyB = $registry->getDynamicScopeKey($profile);
            $volsB = $registry->getAllResolvedVolumes();

            $pathsA = array_map(static fn ($vol): ?string => $vol->path, $volsA);
            $pathsB = array_map(static fn ($vol): ?string => $vol->path, $volsB);

            self::assertNotSame($keyA, $keyB);
            self::assertStringContainsString('|scope:scoped:', $keyA);
            self::assertStringContainsString('|scope:scoped:', $keyB);
            self::assertCount(2, $volsA);
            self::assertCount(2, $volsB);
            self::assertNotSame($pathsA, $pathsB);
            self::assertNotSame($volsA[1]->path, $volsB[1]->path);
        } finally {
            @rmdir($workDir);
        }
    }

    public function testSweep136BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $imgSrc = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString('$classified = $this->cloudErrorClassifier->classifyAndLog($e, \'image_edit\', $volumeNameLog, $volumeDriverLog);', $imgSrc);

        $presignSrc = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('json_encode($claims, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)', $presignSrc);

        $rollbackSrc = (string) file_get_contents($root . 'Service/UploadRollbackService.php');
        self::assertStringContainsString('json_encode($claims, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)', $rollbackSrc);
        self::assertStringContainsString('$filesystem = $this->volumeRegistry->getStorageFactory()->create($volume);', $rollbackSrc);

        $uploadSrc = (string) file_get_contents($root . 'Controller/UploadController.php');
        self::assertStringContainsString('fixedDate: $uploadedAt,', $uploadSrc);

        $uploadMgrSrc = (string) file_get_contents($root . 'Service/UploadManager.php');
        self::assertStringContainsString('?DateTimeImmutable $fixedDate = null,', $uploadMgrSrc);

        $zipCtrlSrc = (string) file_get_contents($root . 'Controller/ZipDownloadController.php');
        self::assertStringContainsString('$this->zipArchiveService->createTempZip($profile, $paths, $volumeName, $requestDate);', $zipCtrlSrc);

        $zipSvcSrc = (string) file_get_contents($root . 'Service/ZipArchiveService.php');
        self::assertStringContainsString('$this->expandPathsForZip($filesystem, $profile, $volume->name, $paths, $maxFiles, $volume);', $zipSvcSrc);
    }
}
