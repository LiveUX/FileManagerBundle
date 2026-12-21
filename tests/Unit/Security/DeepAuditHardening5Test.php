<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use League\Flysystem\FilesystemOperator;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\DetectExternalVotersPass;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Util\PrivateTempDirectory;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Environment;

final class DeepAuditHardening5Test extends TestCase
{
    public function testBundleVersionCompilerPassPriorityAndAutoInjectDisabling(): void
    {
        self::assertSame('0.3.10', FileManagerBundle::VERSION);

        $bundle = new FileManagerBundle();
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');

        $passPriority11 = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
            }
        };
        $passPriority9 = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
            }
        };
        $passPriority0 = new class implements CompilerPassInterface {
            public function process(ContainerBuilder $container): void
            {
            }
        };

        $container->addCompilerPass($passPriority0, PassConfig::TYPE_BEFORE_REMOVING, 0);
        $container->addCompilerPass($passPriority9, PassConfig::TYPE_BEFORE_REMOVING, 9);
        $container->addCompilerPass($passPriority11, PassConfig::TYPE_BEFORE_REMOVING, 11);

        $bundle->build($container);

        $beforeRemovingPasses = $container->getCompilerPassConfig()->getBeforeRemovingPasses();
        $detectIndex = null;
        $priority11Index = null;
        $priority9Index = null;
        $priority0Index = null;

        foreach ($beforeRemovingPasses as $index => $pass) {
            if ($pass instanceof DetectExternalVotersPass) {
                $detectIndex = $index;
            } elseif ($pass === $passPriority11) {
                $priority11Index = $index;
            } elseif ($pass === $passPriority9) {
                $priority9Index = $index;
            } elseif ($pass === $passPriority0) {
                $priority0Index = $index;
            }
        }

        self::assertNotNull($detectIndex, 'DetectExternalVotersPass must be registered in TYPE_BEFORE_REMOVING.');
        self::assertNotNull($priority11Index);
        self::assertNotNull($priority9Index);
        self::assertNotNull($priority0Index);
        self::assertGreaterThan($priority11Index, $detectIndex);
        self::assertLessThan($priority9Index, $detectIndex);
        self::assertLessThan($priority0Index, $detectIndex, 'DetectExternalVotersPass must run before priority 0 RegisterListenersPass.');

        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.secret', 'test-secret');
        $container->setParameter('kernel.debug', false);

        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [
            [
                'defaults' => [
                    'auto_inject_dialog_host' => false,
                ],
            ],
        ]);
        $loader = new PhpFileLoader($container, new FileLocator(dirname(__DIR__, 3) . '/config'));
        $instanceof = [];
        $configurator = new ContainerConfigurator(
            $container,
            $loader,
            $instanceof,
            dirname(__DIR__, 3) . '/src/FileManagerBundle.php',
            'FileManagerBundle.php',
        );
        $bundle->loadExtension($config, $configurator, $container);

        self::assertTrue($container->hasDefinition(AutoInjectDialogHostSubscriber::class));
        $definition = $container->getDefinition(AutoInjectDialogHostSubscriber::class);
        self::assertFalse($definition->isAutoconfigured());
        self::assertFalse($definition->hasTag('kernel.event_subscriber'));
    }

    public function testDirectoryListerFullTreeSkipsStorageScanWhenUnauthorizedAndNoExternalVoters(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => [
                    'label' => 'Default',
                    'driver' => 'Local',
                    'path' => sys_get_temp_dir(),
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
                    'security' => [
                        'voter_enabled' => true,
                        'permissions' => [
                            'view' => 'ROLE_ADMIN',
                        ],
                    ],
                ],
            ],
        );

        $filesystem = $this->createMock(FilesystemOperator::class);
        $filesystem->expects(self::never())->method('listContents');

        $storageFactory = new class($filesystem) implements StorageFactoryInterface {
            public function __construct(private readonly FilesystemOperator $filesystem)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->filesystem;
            }
        };

        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects(self::atLeastOnce())->method('isGranted')->willReturn(false);

        $lister = new DirectoryLister(
            volumeRegistry: new VolumeRegistry($provider, $storageFactory),
            pathNormalizer: new PathNormalizer(),
            cacheManager: new DirectoryCacheManager(),
            metadataStorage: new NullMetadataStorage(),
            authChecker: $authChecker,
            hasExternalVoters: false,
        );

        $profile = $provider->getProfile('default');
        $result = $lister->listFullTree($profile, 'default');

        self::assertSame([], $result);
    }

    public function testAutoInjectDialogHostIsolatesRenderedCacheByRequestLocale(): void
    {
        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => [
                    'label' => 'Default',
                    'driver' => 'Local',
                    'path' => sys_get_temp_dir(),
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
                    'locale' => 'en',
                ],
            ],
        );

        $renderCalls = 0;
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::exactly(2))->method('render')->willReturnCallback(static function () use (&$renderCalls): string {
            ++$renderCalls;

            return sprintf('<dialog data-render="%d"></dialog>', $renderCalls);
        });

        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: $twig,
            enabled: true,
            defaultProfile: 'default',
            defaultZIndex: 1050,
            configProvider: $provider,
        );

        $renderMethod = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'renderDialogHost');

        $requestEn1 = Request::create('/admin');
        $requestEn1->setLocale('en');
        $htmlEn1 = $renderMethod->invoke($subscriber, $requestEn1, 'default', false);

        $requestEn2 = Request::create('/admin');
        $requestEn2->setLocale('en');
        $htmlEn2 = $renderMethod->invoke($subscriber, $requestEn2, 'default', false);

        $requestTr = Request::create('/admin');
        $requestTr->setLocale('tr');
        $htmlTr = $renderMethod->invoke($subscriber, $requestTr, 'default', false);

        self::assertSame('<dialog data-render="1"></dialog>', $htmlEn1);
        self::assertSame($htmlEn1, $htmlEn2);
        self::assertSame('<dialog data-render="2"></dialog>', $htmlTr);
        self::assertSame(2, $renderCalls);

        $cacheProp = new ReflectionProperty(AutoInjectDialogHostSubscriber::class, 'renderedHostCache');
        /** @var array<string, string> $cache */
        $cache = $cacheProp->getValue($subscriber);
        self::assertArrayHasKey('|en|default|en|1050|0', $cache);
        self::assertArrayHasKey('|tr|default|en|1050|0', $cache);
    }

    public function testPrivateTempDirectoryResolveVerifiesCachedPathViaLstat(): void
    {
        $prefix = 'liveux_fm_deep5_' . bin2hex(random_bytes(4));
        $dir = PrivateTempDirectory::resolve($prefix, true);
        self::assertIsString($dir);
        self::assertDirectoryExists($dir);

        try {
            // Cached fast-path returns the verified directory
            self::assertSame($dir, PrivateTempDirectory::resolve($prefix, true));

            // Replace directory with a regular file at the same path; @lstat() mode check must reject and evict cache
            self::assertTrue(@rmdir($dir));
            self::assertNotFalse(@file_put_contents($dir, 'not-a-directory'));

            self::assertNull(PrivateTempDirectory::resolve($prefix, false));

            $cacheProp = new ReflectionProperty(PrivateTempDirectory::class, 'verifiedDirs');
            /** @var array<string, string> $verifiedDirs */
            $verifiedDirs = $cacheProp->getValue();
            $cacheKey = rtrim(sys_get_temp_dir(), '/\\') . '|' . $prefix;
            self::assertArrayNotHasKey($cacheKey, $verifiedDirs);
        } finally {
            if (is_file($dir) || is_link($dir)) {
                @unlink($dir);
            } elseif (is_dir($dir)) {
                @rmdir($dir);
            }
        }
    }

    public function testUiConfigDefaultsAndOverridesForInspectorOnFolderAndContextMenuSize(): void
    {
        $processor = new Processor();
        $defaultConfig = $processor->processConfiguration(new Configuration(), [
            [
                'profiles' => [
                    'default' => [],
                    'custom' => [
                        'ui' => [
                            'inspector_on_folder' => true,
                            'context_menu_size' => 'comfortable',
                        ],
                    ],
                ],
            ],
        ]);

        self::assertFalse($defaultConfig['profiles']['default']['ui']['inspector_on_folder']);
        self::assertSame('compact', $defaultConfig['profiles']['default']['ui']['context_menu_size']);
        self::assertTrue($defaultConfig['profiles']['custom']['ui']['inspector_on_folder']);
        self::assertSame('comfortable', $defaultConfig['profiles']['custom']['ui']['context_menu_size']);
    }
}
