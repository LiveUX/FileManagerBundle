<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Feature;

use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathTraversalDetected;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\PrefixedFilesystemOperator;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Markup;

final class UserScopeAndDropzoneComponentTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_userscope_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testConfigurationParsesUserScopeDefaultsAndCustomValues(): void
    {
        $provider = $this->createProvider([
            'enabled' => true,
            'prefix' => 'uyeler',
            'segment_prefix' => 'uye-',
            'strategy' => 'id',
            'bypass_roles' => ['ROLE_ADMIN', 'ROLE_OPERATOR'],
            'allow_anonymous' => false,
        ]);
        $profile = $provider->getProfile('uye_baski');

        self::assertTrue($profile->isUserScopeEnabled());
        self::assertSame('uyeler', $profile->userScope['prefix']);
        self::assertSame('uye-', $profile->userScope['segment_prefix']);
        self::assertSame('id', $profile->userScope['strategy']);
        self::assertSame(['ROLE_ADMIN', 'ROLE_OPERATOR'], $profile->userScope['bypass_roles']);
        self::assertFalse($profile->userScope['allow_anonymous']);
    }

    public function testUserScopeStrategiesIsolationAndAdminBypass(): void
    {
        $profile = $this->createScopedProfile('id', 'baski', 'uye-');

        // 1. Authenticated user 42 -> baski/uye-42
        $user42 = $this->createFakeUser(42, 'ali@firma.com');
        $resolver42 = new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER']));
        self::assertSame('baski/uye-42', $resolver42->resolveUserScopeSubpath($profile));
        self::assertSame('42', $resolver42->getCurrentUserKeyForProfile($profile));

        // 2. Strategy = identifier -> sanitized email with collision-proof hash suffix
        $profileIdent = $this->createScopedProfile('identifier', 'uyeler', '');
        $identSubpath = $resolver42->resolveUserScopeSubpath($profileIdent);
        self::assertNotNull($identSubpath);
        self::assertMatchesRegularExpression('/^uyeler\/ali_firma_com--h-[0-9a-f]{16}$/', $identSubpath);

        // 3. Strategy = hash -> deterministic u-<24-hex> key
        $profileHash = $this->createScopedProfile('hash', 'vault', '');
        $hashSubpath = $resolver42->resolveUserScopeSubpath($profileHash);
        self::assertNotNull($hashSubpath);
        self::assertMatchesRegularExpression('/^vault\/u-[0-9a-f]{24}$/', $hashSubpath);

        // 4. Anonymous user with allow_anonymous=false -> AccessDeniedException (fail-closed)
        $anonResolver = new DynamicPathResolver($this->createFakeSecurity(null, []));
        try {
            $anonResolver->resolveUserScopeSubpath($profile);
            self::fail('Expected AccessDeniedException for unauthenticated user.');
        } catch (AccessDeniedException $e) {
            self::assertSame('errors.access_denied', $e->getTranslationKey());
        }

        // 5. Anonymous user with allow_anonymous=true -> baski/uye-guest
        $profileAnonAllowed = $this->createScopedProfile('id', 'baski', 'uye-', ['ROLE_ADMIN'], true);
        self::assertSame('baski/uye-guest', $anonResolver->resolveUserScopeSubpath($profileAnonAllowed));

        // 6. ROLE_ADMIN bypasses user_scope and sees full volume root (null subpath)
        $adminUser = $this->createFakeUser(1, 'admin@firma.com');
        $adminResolver = new DynamicPathResolver($this->createFakeSecurity($adminUser, ['ROLE_ADMIN']));
        self::assertTrue($adminResolver->canBypassUserScope($profile));
        self::assertNull($adminResolver->resolveUserScopeSubpath($profile));
        self::assertNull($adminResolver->getCurrentUserKeyForProfile($profile));

        // 7. Unsafe traversal prefix is rejected
        $badProfile = $this->createScopedProfile('id', '../escape', 'uye-');
        $this->expectException(InvalidPathException::class);
        $resolver42->resolveUserScopeSubpath($badProfile);
    }

    public function testVolumeRegistryIsolatesTenantsAndAdminSeesAllInLocalAndS3(): void
    {
        $provider = $this->createProvider([
            'enabled' => true,
            'prefix' => 'uyeler',
            'segment_prefix' => 'uye-',
            'strategy' => 'id',
            'bypass_roles' => ['ROLE_ADMIN'],
            'allow_anonymous' => false,
        ]);
        $profile = $provider->getProfile('uye_baski');

        $user42 = $this->createFakeUser(42, 'u42@example.com');
        $registry42 = new VolumeRegistry(
            $provider,
            new FlysystemStorageFactory(new DynamicPathResolver()),
            new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER'])),
        );
        $vol42 = $registry42->getVolumeForProfile($profile, 'baski');
        self::assertStringEndsWith('/uyeler/uye-42', str_replace('\\', '/', (string) $vol42->path));
        self::assertSame('/uploads/baski/uyeler/uye-42', $vol42->urlPrefix);

        $fs42 = $registry42->getFilesystem($profile, 'baski');
        $fs42->write('logo42.png', 'PNG42');

        $user99 = $this->createFakeUser(99, 'u99@example.com');
        $registry99 = new VolumeRegistry(
            $provider,
            new FlysystemStorageFactory(new DynamicPathResolver()),
            new DynamicPathResolver($this->createFakeSecurity($user99, ['ROLE_USER'])),
        );
        $fs99 = $registry99->getFilesystem($profile, 'baski');
        $fs99->write('logo99.png', 'PNG99');

        // User 42 cannot see User 99's file and vice versa
        self::assertTrue($fs42->fileExists('logo42.png'));
        self::assertFalse($fs42->fileExists('logo99.png'));
        self::assertTrue($fs99->fileExists('logo99.png'));
        self::assertFalse($fs99->fileExists('logo42.png'));

        // ROLE_ADMIN sees the entire root containing both tenants
        $admin = $this->createFakeUser(1, 'admin@example.com');
        $registryAdmin = new VolumeRegistry(
            $provider,
            new FlysystemStorageFactory(new DynamicPathResolver()),
            new DynamicPathResolver($this->createFakeSecurity($admin, ['ROLE_ADMIN'])),
        );
        $adminVol = $registryAdmin->getVolumeForProfile($profile, 'baski');
        self::assertSame(rtrim(str_replace('\\', '/', $this->tempDir), '/'), rtrim(str_replace('\\', '/', (string) $adminVol->path), '/'));
        $adminFs = $registryAdmin->getFilesystem($profile, 'baski');
        self::assertTrue($adminFs->fileExists('uyeler/uye-42/logo42.png'));
        self::assertTrue($adminFs->fileExists('uyeler/uye-99/logo99.png'));

        // AwsS3 driver prefix scoping
        $s3Vol42 = $registry42->getVolumeForProfile($provider->getProfile('s3_scoped'), 'cloud');
        self::assertSame('baski/uyeler/uye-42', $s3Vol42->driverOptions['prefix']);

        $s3VolAdmin = $registryAdmin->getVolumeForProfile($provider->getProfile('s3_scoped'), 'cloud');
        self::assertSame('baski', $s3VolAdmin->driverOptions['prefix']);
    }

    public function testPrefixedFilesystemOperatorConfinesAndBlocksTraversal(): void
    {
        $inner = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $inner->write('uyeler/uye-42/logo.png', 'USER42');
        $inner->write('uyeler/uye-99/secret.png', 'USER99');

        $scoped42 = new PrefixedFilesystemOperator($inner, 'uyeler/uye-42');
        self::assertTrue($scoped42->fileExists('logo.png'));
        self::assertSame('USER42', $scoped42->read('logo.png'));
        self::assertFalse($scoped42->fileExists('secret.png'));

        $listed = [];
        foreach ($scoped42->listContents('', true) as $attr) {
            $listed[] = $attr->path();
        }
        self::assertSame(['logo.png'], $listed);

        $this->expectException(PathTraversalDetected::class);
        $scoped42->read('../uye-99/secret.png');
    }

    public function testShareLinkAdminBypassAndDownloadControllerPrivateCacheAnd403(): void
    {
        $provider = $this->createProvider([
            'enabled' => true,
            'prefix' => 'uyeler',
            'segment_prefix' => 'uye-',
            'strategy' => 'id',
            'bypass_roles' => ['ROLE_ADMIN'],
            'allow_anonymous' => false,
        ]);
        $profile = $provider->getProfile('uye_baski');

        // Seed file for user 42
        $user42 = $this->createFakeUser(42, 'u42@example.com');
        $registry42 = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER'])));
        $registry42->getFilesystem($profile, 'baski')->write('logo.png', 'PNGDATA');

        // Anonymous DownloadController -> 403
        $anonRegistry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver($this->createFakeSecurity(null, [])));
        $downloadAnon = new DownloadController($provider, $anonRegistry, new PathNormalizer());
        $req = Request::create('/_liveux-file-manager/download', 'GET', ['profile' => 'uye_baski', 'volume' => 'baski', 'path' => 'logo.png']);
        try {
            $downloadAnon($req);
            self::fail('Expected 403 for anonymous download on user_scope profile.');
        } catch (AccessDeniedHttpException) {
            $this->addToAssertionCount(1);
        }

        // Authenticated DownloadController -> 200 with private Cache-Control
        $download42 = new DownloadController($provider, $registry42, new PathNormalizer());
        $res = $download42($req);
        self::assertSame(200, $res->getStatusCode());
        self::assertStringContainsString('private', (string) $res->headers->get('Cache-Control'));

        // Admin creates share link on user_scope profile -> embeds u=*
        $admin = $this->createFakeUser(1, 'admin@example.com');
        $adminResolver = new DynamicPathResolver($this->createFakeSecurity($admin, ['ROLE_ADMIN']));
        $adminRegistry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), $adminResolver);
        $urlGen = $this->createMock(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(
            static fn (string $route, array $params): string => 'https://example.test/_fm/share?' . http_build_query($params),
        );
        $shareService = new ShareLinkService(
            volumeRegistry: $adminRegistry,
            pathNormalizer: new PathNormalizer(),
            urlGenerator: $urlGen,
            uriSigner: new UriSigner('test-secret-key'),
            pathResolver: $adminResolver,
        );
        $signed = $shareService->createSignedUrl($profile, 'uyeler/uye-42/logo.png', 'baski');
        self::assertStringContainsString('u=%2A', $signed['url']);
    }

    public function testDropzoneComponentPropsAccessDeniedFallbackAndTwigRender(): void
    {
        $provider = $this->createProvider([
            'enabled' => true,
            'prefix' => 'uyeler',
            'segment_prefix' => 'uye-',
            'strategy' => 'id',
            'bypass_roles' => ['ROLE_ADMIN'],
            'allow_anonymous' => false,
        ]);

        $urlGen = $this->createMock(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $name): string => '/_fm/' . $name);
        $csrf = new CsrfRequestValidator(null);

        // 1. Authenticated user
        $user42 = $this->createFakeUser(42, 'u42@example.com');
        $registry42 = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver($this->createFakeSecurity($user42, ['ROLE_USER'])));
        $dz = new DropzoneComponent(
            configProvider: $provider,
            volumeRegistry: $registry42,
            pathNormalizer: new PathNormalizer(),
            csrfValidator: $csrf,
            urlGenerator: $urlGen,
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null),
        );
        $dz->profile = 'uye_baski';
        $dz->name = 'baski_dosya';
        $dz->showLibrary = true;
        $dz->multiple = false;
        $dz->locale = 'tr';
        $dz->variant = 'minimal';

        self::assertTrue($dz->canView());
        self::assertTrue($dz->canUpload());
        self::assertSame('minimal', $dz->getResolvedVariant());
        $dz->variant = 'unknown-style';
        self::assertSame('default', $dz->getResolvedVariant());
        $dz->variant = 'minimal';
        self::assertSame('baski', $dz->getResolvedVolumeName());
        self::assertSame('/uploads/baski/uyeler/uye-42', $dz->getPublicUrlPrefix());
        self::assertSame('image/png,image/svg+xml,application/pdf', $dz->getAcceptAttribute());
        self::assertSame(10 * 1024 * 1024, $dz->getMaxUploadBytes());
        self::assertSame('10M', $dz->getMaxUploadLabel());
        self::assertArrayHasKey('uploadUrl', $dz->getEndpoints());
        self::assertArrayHasKey('listUrl', $dz->getEndpoints());

        // Render Twig template cleanly
        $twig = new Environment(new FilesystemLoader(\dirname(__DIR__, 3) . '/templates'));
        $html = $twig->render('components/Dropzone.html.twig', [
            'this' => $dz,
            'attributes' => new class {
                /** @param array<string, mixed> $defaults */
                public function defaults(array $defaults): Markup
                {
                    $parts = [];
                    foreach ($defaults as $k => $v) {
                        $parts[] = $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES) . '"';
                    }

                    return new Markup(implode(' ', $parts), 'UTF-8');
                }
            },
        ]);
        self::assertStringContainsString('data-controller="liveux--file-manager-bundle--dropzone"', $html);
        self::assertStringContainsString('data-variant="minimal"', $html);
        self::assertStringContainsString('liveux-fm-dz--minimal', $html);
        self::assertStringContainsString('data-live-ignore', $html);
        self::assertStringContainsString('name="baski_dosya"', $html);
        self::assertStringContainsString('liveux-fm-dz-tabs', $html);
        self::assertStringContainsString('liveux-fm-dz-library', $html);

        // 2. Unauthenticated user -> graceful access denied (no exception crash) and no data-controller/CSRF leaked
        $anonRegistry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver($this->createFakeSecurity(null, [])));
        $dzAnon = new DropzoneComponent(
            configProvider: $provider,
            volumeRegistry: $anonRegistry,
            pathNormalizer: new PathNormalizer(),
            csrfValidator: $csrf,
            urlGenerator: $urlGen,
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null),
        );
        $dzAnon->profile = 'uye_baski';
        self::assertTrue($dzAnon->isAccessDenied());
        self::assertFalse($dzAnon->canView());
        self::assertFalse($dzAnon->canUpload());

        $anonHtml = $twig->render('components/Dropzone.html.twig', [
            'this' => $dzAnon,
            'attributes' => new class {
                /** @param array<string, mixed> $defaults */
                public function defaults(array $defaults): Markup
                {
                    $parts = [];
                    foreach ($defaults as $k => $v) {
                        $parts[] = $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES) . '"';
                    }

                    return new Markup(implode(' ', $parts), 'UTF-8');
                }
            },
        ]);
        self::assertStringNotContainsString('data-controller=', $anonHtml);
        self::assertStringNotContainsString('csrf-token-value', $anonHtml);

        // 3. Traversal path fails closed instead of silently falling back to root & getInputId() is collision-resistant across resets
        $dz->path = '../secret';
        self::assertFalse($dz->canView());
        $firstId = $dz->getInputId();
        self::assertMatchesRegularExpression('/^liveux-fm-dz-[0-9a-f]{8}$/', $firstId);
        $dz->reset();
        $secondId = $dz->getInputId();
        self::assertMatchesRegularExpression('/^liveux-fm-dz-[0-9a-f]{8}$/', $secondId);
        self::assertNotSame($firstId, $secondId);

        // 4. ProfileFileScanner::resolveTargetVolumes() returns raw volumes on user_scope profiles without crashing under CLI (unauthenticated)
        $cliScanner = new ProfileFileScanner($provider, $anonRegistry, new PathNormalizer());
        $cliVols = $cliScanner->resolveTargetVolumes($provider->getProfile('uye_baski'), null);
        self::assertCount(1, $cliVols);
        self::assertSame('baski', $cliVols[0]->name);
        self::assertTrue($cliScanner->volumeUsesUserIdToken($provider->getProfile('uye_baski'), 'baski'));
    }

    public function testFlysystemServiceUserScopeCanonicalKeyAndCacheScopeIsolation(): void
    {
        $normalizer = new PathNormalizer();
        $vol42 = new VolumeConfig(
            name: 'custom_fs',
            label: 'Custom FS',
            group: 'network',
            driver: 'FlysystemService',
            driverOptions: ['service' => 'app.custom_storage', 'prefix' => 'uyeler/uye-42'],
        );
        $vol99 = new VolumeConfig(
            name: 'custom_fs',
            label: 'Custom FS',
            group: 'network',
            driver: 'FlysystemService',
            driverOptions: ['service' => 'app.custom_storage', 'prefix' => 'uyeler/uye-99'],
        );
        $volAdmin = new VolumeConfig(
            name: 'custom_fs',
            label: 'Custom FS',
            group: 'network',
            driver: 'FlysystemService',
            driverOptions: ['service' => 'app.custom_storage', 'prefix' => ''],
        );

        $key42 = $normalizer->buildCanonicalKey($vol42, 'avatar.jpg', '');
        $key99 = $normalizer->buildCanonicalKey($vol99, 'avatar.jpg', '');
        self::assertNotSame($key42, $key99, 'Tenant 42 and Tenant 99 must have distinct FlysystemService canonical keys');
        self::assertStringContainsString('/uyeler/uye-42/avatar.jpg', $key42);
        self::assertStringContainsString('/uyeler/uye-99/avatar.jpg', $key99);

        // Sibling key resolution translates into admin root without leaking into tenant 99
        $resolved = $normalizer->resolveFlysystemServiceCanonicalKeysForTarget($vol42, 'avatar.jpg', '', [$vol99, $volAdmin]);
        self::assertContains($normalizer->buildCanonicalKey($volAdmin, 'uyeler/uye-42/avatar.jpg', ''), $resolved);
        self::assertNotContains($key99, $resolved);

        // DirectoryCacheManager assigns isolated flysystemservice_sub:: volume scopes
        $cache = new DirectoryCacheManager();
        $scope42 = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($vol42, '', ''));
        $scope99 = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($vol99, '', ''));
        self::assertStringStartsWith('flysystemservice_sub::', $scope42);
        self::assertNotSame($scope42, $scope99);

        // PrefixedFilesystemOperator rejects traversal in constructor prefix
        $this->expectException(PathTraversalDetected::class);
        new PrefixedFilesystemOperator(new Filesystem(new LocalFilesystemAdapter($this->tempDir)), '../escape');
    }

    /**
     * @param array<string, mixed> $userScope
     */
    private function createProvider(array $userScope): YamlConfigProvider
    {
        $processor = new Processor();
        $config = $processor->processConfiguration(new Configuration(), [[
            'volumes' => [
                'baski' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'url_prefix' => '/uploads/baski',
                ],
                'cloud' => [
                    'driver' => 'AwsS3',
                    'driver_options' => ['bucket' => 'my-bucket', 'prefix' => 'baski'],
                ],
            ],
            'profiles' => [
                'uye_baski' => [
                    'volumes' => ['baski'],
                    'upload_allow' => ['image/png', 'image/svg+xml', 'application/pdf'],
                    'upload_max_size' => '10M',
                    'security' => ['voter_enabled' => false],
                    'user_scope' => $userScope,
                ],
                's3_scoped' => [
                    'volumes' => ['cloud'],
                    'security' => ['voter_enabled' => false],
                    'user_scope' => $userScope,
                ],
            ],
        ]]);

        return new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
    }

    /**
     * @param list<string> $bypassRoles
     */
    private function createScopedProfile(
        string $strategy,
        string $prefix,
        string $segmentPrefix,
        array $bypassRoles = ['ROLE_ADMIN'],
        bool $allowAnonymous = false,
    ): ProfileConfig {
        return $this->createProvider([
            'enabled' => true,
            'prefix' => $prefix,
            'segment_prefix' => $segmentPrefix,
            'strategy' => $strategy,
            'bypass_roles' => $bypassRoles,
            'allow_anonymous' => $allowAnonymous,
        ])->getProfile('uye_baski');
    }

    private function createFakeUser(int $id, string $identifier): UserInterface
    {
        return new class($id, $identifier) implements UserInterface {
            public function __construct(private readonly int $id, private readonly string $identifier)
            {
            }

            public function getId(): int
            {
                return $this->id;
            }

            public function getRoles(): array
            {
                return ['ROLE_USER'];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return $this->identifier;
            }
        };
    }

    /**
     * @param list<string> $roles
     */
    private function createFakeSecurity(?UserInterface $user, array $roles): Security
    {
        $security = $this->createMock(Security::class);
        $security->method('getUser')->willReturn($user);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attr): bool => is_string($attr) && in_array($attr, $roles, true),
        );

        return $security;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
    }
}
