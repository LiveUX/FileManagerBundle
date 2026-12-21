<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class Sweep135HardeningTest extends TestCase
{
    public function testDropzoneFallbacksMatchYamlPlaceholdersAndOversizedJsonReturns413(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep135_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['default' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: ['default' => ['volumes' => ['default'], 'security' => ['csrf_protection' => false, 'voter_enabled' => false]]],
            );
            $resolver = new DynamicPathResolver();
            $factory = new FlysystemStorageFactory($resolver);
            $registry = new VolumeRegistry($provider, $factory, $resolver);
            $guard = new FileSecurityGuard();
            $normalizer = new PathNormalizer();
            $csrf = new CsrfRequestValidator();

            $dz = new DropzoneComponent($provider, $registry, $normalizer, $csrf, self::createStub(UrlGeneratorInterface::class));
            $i18n = $dz->getI18nMap();
            self::assertStringContainsString('%name%', $i18n['errors.file_too_large']);
            self::assertStringContainsString('%actual%', $i18n['errors.file_too_large']);
            self::assertStringContainsString('%max%', $i18n['errors.file_too_large']);
            self::assertStringContainsString('%type%', $i18n['errors.file_type_denied']);
            self::assertStringContainsString('%name%', $i18n['errors.file_type_denied']);

            $presignSvc = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: $factory,
                pathNormalizer: $normalizer,
                filenameNormalizer: new FilenameNormalizer($guard),
                eventDispatcher: new EventDispatcher(),
                securityGuard: $guard,
                signingSecret: 'secret-key-for-tests-1234567890',
            );
            $presignCtrl = new PresignedUploadController($provider, $presignSvc, $csrf);
            $presignRes = $presignCtrl->abort(Request::create('/presign/abort', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat('a', 2_097_153)));
            self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $presignRes->getStatusCode());

            $uploadCtrl = new UploadController(
                configProvider: $provider,
                uploadManager: new UploadManager($registry, $normalizer, new FilenameNormalizer($guard), new EventDispatcher()),
                csrfValidator: $csrf,
            );
            $rollbackRes = $uploadCtrl->rollback(Request::create('/upload/rollback', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat('a', 262_145)));
            self::assertSame(Response::HTTP_REQUEST_ENTITY_TOO_LARGE, $rollbackRes->getStatusCode());
        } finally {
            @rmdir($workDir);
        }
    }

    public function testSweep135SourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $imgSrc = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString("\$classified = \$this->cloudErrorClassifier->classifyAndLog(\$e, 'image_edit', \$volumeNameLog, \$volumeDriverLog);", $imgSrc);

        $presignSrc = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString("\$displayName = PathNormalizer::basenameUtf8(str_replace('\\\\', '/', \$filename));", $presignSrc);

        $zipSrc = (string) file_get_contents($root . 'Controller/ZipDownloadController.php');
        self::assertStringContainsString('new BinaryFileResponse($zipPath, Response::HTTP_OK, [], false, null, false, false);', $zipSrc);

        $dupCmdSrc = (string) file_get_contents($root . 'Command/DuplicatesCommand.php');
        self::assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $dupCmdSrc);

        $statsCmdSrc = (string) file_get_contents($root . 'Command/StorageStatsCommand.php');
        self::assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $statsCmdSrc);
    }
}
