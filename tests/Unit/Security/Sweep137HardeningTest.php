<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class Sweep137HardeningTest extends TestCase
{
    public function testDropzoneComponentResetsSplitAccessDeniedFlagsAndHandlesInvalidUtf8Values(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep137_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $container = new Container();
            $container->set('security.token_storage', new TokenStorage());
            $container->set('security.authorization_checker', self::createStub(AuthorizationCheckerInterface::class));
            $resolver = new DynamicPathResolver(new Security($container));
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $workDir]],
                profiles: [
                    'default' => ['volumes' => ['main']],
                    'other' => ['volumes' => ['main']],
                ],
            );
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory($resolver), $resolver);
            $urlGenerator = self::createStub(UrlGeneratorInterface::class);
            $urlGenerator->method('generate')->willReturn('/fm');

            $component = new DropzoneComponent(
                $provider,
                $registry,
                new PathNormalizer(),
                new CsrfRequestValidator(),
                $urlGenerator,
            );

            // Invalid volume marks volume denial; switching to valid volume clears it.
            $component->volume = 'nonexistent';
            self::assertTrue($component->isAccessDenied());
            $component->volume = 'main';
            self::assertFalse($component->isAccessDenied());
            self::assertSame('main', $component->getResolvedVolume()?->name);

            // Invalid path marks path denial; switching to valid volume must NOT clear path denial.
            $component->path = '../escape';
            self::assertTrue($component->isAccessDenied());
            $component->volume = 'main';
            self::assertTrue($component->isAccessDenied());

            // Switching to valid path clears path denial.
            $component->path = 'ok/sub';
            self::assertFalse($component->isAccessDenied());

            // Switching profile + empty path still refreshes cached profile cleanly.
            $component->profile = 'other';
            $component->path = '';
            self::assertSame('', $component->getCleanPath());
            self::assertSame('other', $component->getProfileConfig()->name);

            // Invalid UTF-8 bytes in array value are substituted rather than wiped to ''.
            $component->multiple = true;
            $component->value = ["\xB1valid.png"];
            $encoded = $component->getInitialValueString();
            self::assertNotSame('', $encoded);
            self::assertStringContainsString('valid.png', $encoded);
        } finally {
            @rmdir($workDir);
        }
    }

    public function testSweep137BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $browserComp = (string) file_get_contents($root . 'Twig/Components/BrowserComponent.php');
        self::assertStringContainsString('80% headroom for multipart overhead', $browserComp);
        self::assertStringContainsString('$safeServerChunk >= 262144', $browserComp);

        $dzComp = (string) file_get_contents($root . 'Twig/Components/DropzoneComponent.php');
        self::assertStringContainsString('$safeServerChunk >= 262144', $dzComp);
        self::assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $dzComp);

        $pickerType = (string) file_get_contents($root . 'Form/FileManagerPickerType.php');
        self::assertStringContainsString('JSON_INVALID_UTF8_SUBSTITUTE', $pickerType);

        $uploadMgr = (string) file_get_contents($root . 'Service/UploadManager.php');
        self::assertStringContainsString('$this->resolveEffectiveUploadDir($profile, $cleanDir, $fixedDate)', $uploadMgr);
        self::assertStringContainsString("\$state['targetDir'] = \$targetDir;", $uploadMgr);

        $presignSvc = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('$this->volumeRegistry->getVolumeForProfileWithContext($profile, $volumeName, $requestDate)', $presignSvc);
        self::assertStringContainsString('$this->pathResolver->resolve($profile->uploadSubfolder, $requestDate)', $presignSvc);

        $zipCtrl = (string) file_get_contents($root . 'Controller/ZipDownloadController.php');
        self::assertStringContainsString('$this->assertAuthorizedForPaths($profile, $paths, $volumeName, $requestDate);', $zipCtrl);

        $imgCtrl = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString("'code' => \$e->getTranslationKey(),", $imgCtrl);
        self::assertStringContainsString('is_int($size) && $size > $maxBytes', $imgCtrl);

        $rollbackSvc = (string) file_get_contents($root . 'Service/UploadRollbackService.php');
        self::assertMatchesRegularExpression('/private function probeObjectFingerprint\(\s*VolumeConfig \$volume,\s*string \$cleanPath,\s*\): array/', $rollbackSvc);

        $authorizer = (string) file_get_contents($root . 'Security/FileManagerAuthorizer.php');
        self::assertStringContainsString('implode("\0", $token->getRoleNames())', $authorizer);

        $voter = (string) file_get_contents($root . 'Security/FileManagerVoter.php');
        self::assertStringContainsString('implode("\0", $token->getRoleNames())', $voter);

        $thumbMgr = (string) file_get_contents($root . 'Thumbnail/ThumbnailManager.php');
        self::assertStringContainsString("PHP_OS_FAMILY === 'Darwin'", $thumbMgr);
        self::assertStringContainsString('PathNormalizer::foldCaseInsensitivePath($normalized)', $thumbMgr);

        $privTmp = (string) file_get_contents($root . 'Util/PrivateTempDirectory.php');
        self::assertStringContainsString('PathNormalizer::foldCaseInsensitivePath($normActual)', $privTmp);
    }
}
