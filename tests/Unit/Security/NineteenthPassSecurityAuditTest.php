<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class NineteenthPassSecurityAuditTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_p19_' . bin2hex(random_bytes(5));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var SplFileInfo $file */
        foreach ($it as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }
        @rmdir($this->tempDir);
    }

    public function testAuthorizerFailsClosedWhenSecurityIsAbsentAndVoterIsEnabled(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'default_secure' => [
                    'volumes' => ['local'],
                    // voter_enabled defaults to true
                    'permissions' => ['view' => true, 'upload' => true, 'delete' => true],
                ],
                'explicit_opt_out' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'permissions' => ['view' => true, 'upload' => true, 'delete' => false, 'rename' => 'ROLE_ADMIN'],
                ],
            ],
        );

        // No Symfony Security AuthorizationCheckerInterface installed (null)
        $authorizer = new FileManagerAuthorizer(null);

        $secureProfile = $provider->getProfile('default_secure');
        self::assertFalse($authorizer->isGranted($secureProfile, FileManagerPermissions::VIEW));
        self::assertFalse($authorizer->isGranted($secureProfile, FileManagerPermissions::UPLOAD));
        self::assertFalse($authorizer->isGranted($secureProfile, FileManagerPermissions::DELETE));

        // Explicit opt-out (`voter_enabled: false`) still allows boolean true, denies false & role strings
        $optOutProfile = $provider->getProfile('explicit_opt_out');
        self::assertTrue($authorizer->isGranted($optOutProfile, FileManagerPermissions::VIEW));
        self::assertTrue($authorizer->isGranted($optOutProfile, FileManagerPermissions::UPLOAD));
        self::assertFalse($authorizer->isGranted($optOutProfile, FileManagerPermissions::DELETE));
        self::assertFalse($authorizer->isGranted($optOutProfile, FileManagerPermissions::RENAME));
    }

    public function testShareLinkMaxTtlIsStrictlyEnforcedEvenWhenSmallerThanDefaultTtl(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'report.pdf', 'pdf-bytes');

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: ['local' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: [
                'short_max' => [
                    'volumes' => ['local'],
                    'security' => ['voter_enabled' => false],
                    'share' => [
                        'enabled' => true,
                        'default_ttl' => 86400, // 24 hours
                        'max_ttl' => 3600,      // 1 hour hard ceiling
                    ],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(
            static fn (string $route, array $params = []): string => 'https://example.test/_fm/share?' . http_build_query($params),
        );

        $service = new ShareLinkService($registry, new PathNormalizer(), $urlGen, new UriSigner('test-secret'));
        $profile = $provider->getProfile('short_max');

        // 1. Default TTL must be clamped down to max_ttl (3600), NOT 86400
        $defaultLink = $service->createSignedUrl($profile, 'report.pdf', 'local', null);
        self::assertSame(3600, $defaultLink['ttlSeconds']);

        // 2. Requesting 3 hours (10800) must also be clamped to max_ttl (3600)
        $requestedLink = $service->createSignedUrl($profile, 'report.pdf', 'local', 10800);
        self::assertSame(3600, $requestedLink['ttlSeconds']);
    }

    public function testPresignedCompletionTokenCannotBeReplayedByAnotherUser(): void
    {
        $filesystem = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'r2' => [
                    'label' => 'R2',
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'b', 'region' => 'auto'],
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['r2'],
                    'direct_upload' => ['enabled' => true, 'min_size' => '0', 'max_size' => '5G'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $mockFactory = new class($filesystem) implements StorageFactoryInterface {
            public function __construct(private readonly Filesystem $fs)
            {
            }

            public function create(VolumeConfig $volume): FilesystemOperator
            {
                return $this->fs;
            }
        };

        $tokenStorage = new TokenStorage();
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', 'pass', ['ROLE_USER']), 'main', ['ROLE_USER']));
        $container = new class($tokenStorage) implements ContainerInterface {
            public function __construct(private readonly TokenStorage $ts)
            {
            }

            public function get(string $id): mixed
            {
                return $this->ts;
            }

            public function has(string $id): bool
            {
                return $id === 'security.token_storage';
            }
        };

        $pathResolver = new DynamicPathResolver(new Security($container));
        $service = new PresignedUploadService(
            volumeRegistry: new VolumeRegistry($provider, $mockFactory),
            storageFactory: new FlysystemStorageFactory($pathResolver),
            pathNormalizer: new PathNormalizer(),
            filenameNormalizer: new FilenameNormalizer(),
            eventDispatcher: new EventDispatcher(),
            securityGuard: new FileSecurityGuard(),
            authorizer: new FileManagerAuthorizer(),
            pathResolver: $pathResolver,
            signingSecret: 'audit-secret-2026',
            presigner: static fn (VolumeConfig $v, string $p, int $s, string $m): array => [
                'url' => 'https://r2.example.test/' . $p,
                'headers' => ['Content-Type' => $m],
            ],
        );

        $profile = $provider->getProfile('default');
        $initiated = $service->initiate($profile, '', 'private.mp4', 256, 'video/mp4', 'r2');
        $filesystem->write('private.mp4', str_repeat('A', 256));

        // Switch active security user to "bob" and attempt to replay alice's completionToken
        $tokenStorage->setToken(new UsernamePasswordToken(new InMemoryUser('bob', 'pass', ['ROLE_USER']), 'main', ['ROLE_USER']));

        $this->expectException(AccessDeniedException::class);
        $service->complete($profile, $initiated['completionToken'], 'r2');
    }
}
