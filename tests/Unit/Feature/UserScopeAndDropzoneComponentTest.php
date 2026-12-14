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
use LiveUX\FileManagerBundle\DependencyInjection\Compiler\RegisterTwigFallbackPathPass;
use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\PrefixedFilesystemOperator;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Markup;
use Twig\Runtime\EscaperRuntime;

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

    public function testOutOfBasePathLocalUserScopeTenantAndAdminShareCanonicalKeyAndIsolatedCacheScopes(): void
    {
        $publicBase = $this->tempDir . '/public_uploads';
        $privateRoot = $this->tempDir . '/var_private/baski';
        @mkdir($publicBase, 0775, true);
        @mkdir($privateRoot, 0775, true);

        $normalizer = new PathNormalizer();
        $adminVol = new VolumeConfig(
            name: 'baski',
            label: 'Baskı',
            group: 'local',
            driver: 'LocalFileSystem',
            path: $privateRoot,
            private: true,
        );
        $tenant42Vol = new VolumeConfig(
            name: 'baski',
            label: 'Baskı',
            group: 'local',
            driver: 'LocalFileSystem',
            path: $privateRoot . '/uyeler/uye-42',
            private: true,
            scopeBasePath: $privateRoot,
            userScopeSubpath: 'uyeler/uye-42',
        );
        $tenant99Vol = new VolumeConfig(
            name: 'baski',
            label: 'Baskı',
            group: 'local',
            driver: 'LocalFileSystem',
            path: $privateRoot . '/uyeler/uye-99',
            private: true,
            scopeBasePath: $privateRoot,
            userScopeSubpath: 'uyeler/uye-99',
        );

        // Tenant 42 and Admin (bypassing user_scope) MUST resolve the exact same canonical key for metadata/thumbnail coherence
        $adminKey = $normalizer->buildCanonicalKey($adminVol, 'uyeler/uye-42/logo.png', $publicBase);
        $tenant42Key = $normalizer->buildCanonicalKey($tenant42Vol, 'logo.png', $publicBase);
        self::assertSame($adminKey, $tenant42Key);
        self::assertStringStartsWith('local::@ext_', $tenant42Key);

        // Yet Tenant 42, Tenant 99, and Admin MUST have distinct isolated local_sub:: volume cache scopes
        $cache = new DirectoryCacheManager();
        $scope42 = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($tenant42Vol, '', $publicBase));
        $scope99 = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($tenant99Vol, '', $publicBase));
        $scopeAdmin = $cache->resolveVolumeScopeForRoot($normalizer->buildCanonicalKey($adminVol, '', $publicBase));
        self::assertStringStartsWith('local_sub::@ext_', $scope42);
        self::assertNotSame($scope42, $scope99);
        self::assertNotSame($scopeAdmin, $scope42);
        self::assertNotSame($scopeAdmin, $scope99);

        // PrefixedFilesystemOperator must never allow empty path '' to delete tenant root or probe parent namespace
        $innerFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $innerFs->write('uyeler/uye-42', 'parent-namespace-file');
        $innerFs->createDirectory('uyeler/uye-42-dir');
        $innerFs->write('uyeler/uye-42-dir/doc.txt', 'tenant-file');
        $prefixed = new PrefixedFilesystemOperator($innerFs, 'uyeler/uye-42-dir');
        self::assertFalse($prefixed->fileExists(''));
        $threwOnEmptyDelete = false;
        try {
            $prefixed->deleteDirectory('');
        } catch (PathTraversalDetected) {
            $threwOnEmptyDelete = true;
        }
        self::assertTrue($threwOnEmptyDelete, 'deleteDirectory("") must be rejected to prevent tenant root deletion');
        self::assertTrue($innerFs->fileExists('uyeler/uye-42-dir/doc.txt'));
    }

    public function testProductionStabilityDropzoneRoutesMaxLabelMetadataSyncAndFileFilter(): void
    {
        // 1. Every route generated by DropzoneComponent::getEndpoints() MUST exist in config/routes.php
        $routesPhp = file_get_contents(\dirname(__DIR__, 3) . '/config/routes.php');
        self::assertIsString($routesPhp);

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
                'unlimited_local' => [
                    'volumes' => ['baski'],
                    'upload_max_size' => '0',
                    'upload_subfolder' => '{Y}/{m}',
                    'security' => ['voter_enabled' => false],
                ],
                'direct_s3' => [
                    'volumes' => ['cloud'],
                    'upload_max_size' => '10M',
                    'direct_upload' => ['enabled' => true, 'max_size' => '5G'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        ]]);
        $provider = new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $requestedRoutes = [];
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static function (string $name) use (&$requestedRoutes, $routesPhp): string {
            $requestedRoutes[] = $name;
            self::assertStringContainsString("'" . $name . "'", $routesPhp, sprintf('Route "%s" must exist in config/routes.php', $name));

            return '/_liveux-file-manager/' . $name;
        });

        $dz = new DropzoneComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            csrfValidator: new CsrfRequestValidator(null),
            urlGenerator: $urlGen,
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null),
        );
        $dz->profile = 'direct_s3';
        $endpoints = $dz->getEndpoints();
        self::assertSame('/_liveux-file-manager/liveux_file_manager_api_action', $endpoints['actionUrl']);
        self::assertNotEmpty($endpoints['presignUrl'] ?? '');
        self::assertSame('5G', $dz->getMaxUploadLabel());

        // Unlimited upload_max_size: '0' must return '' (not '0') and detect upload_subfolder recursion
        $dz->reset();
        $dz->profile = 'unlimited_local';
        self::assertSame('', $dz->getMaxUploadLabel());
        self::assertTrue($dz->isLibraryRecursive());

        // Safe inputAttr allowlist preserves data-model / aria-* / required and strips unsafe handlers
        $dz->inputAttr = [
            'data-model' => 'artwork',
            'aria-label' => 'Logo',
            'required' => true,
            'onclick' => 'alert(1)',
            'data-liveux--file-manager-bundle--dropzone-target' => 'evil',
        ];
        self::assertSame([
            'data-model' => 'artwork',
            'aria-label' => 'Logo',
            'required' => 'required',
        ], $dz->getSafeInputAttributes());

        // 2. MetadataSyncListener::extractRelativePathFromCanonical() initializes PathNormalizer lazily on fresh requests
        $listener = new MetadataSyncListener(new NullMetadataStorage());
        $extractMethod = new ReflectionMethod($listener, 'extractRelativePathFromCanonical');
        $vol = $provider->getVolume('baski');
        $canonical = (new PathNormalizer())->buildCanonicalKey($vol, 'nested/logo.png', $this->tempDir);
        self::assertSame('nested/logo.png', $extractMethod->invoke($listener, $vol, $this->tempDir, $canonical));

        // 3. DirectoryLister::list() with typeFilter='file' excludes folders before pagination (50 folders + 2 files -> page 1 returns both files)
        for ($i = 1; $i <= 50; ++$i) {
            mkdir($this->tempDir . DIRECTORY_SEPARATOR . sprintf('folder_%02d', $i), 0777, true);
        }
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'alpha.png', 'png');
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'beta.pdf', 'pdf');

        $lister = new DirectoryLister(
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            fileSecurityGuard: new FileSecurityGuard(),
            cacheManager: new DirectoryCacheManager(),
            metadataStorage: new NullMetadataStorage(),
            authorizer: new FileManagerAuthorizer(null),
        );
        $listing = $lister->list(
            profile: $provider->getProfile('unlimited_local'),
            volumeName: 'baski',
            path: '',
            page: 1,
            perPage: 48,
            typeFilter: 'file',
        );
        self::assertSame(2, $listing->total);
        self::assertCount(2, $listing->items);

        // 4. Dropzone readonly notice exists in i18n fallbacks and ui.stats remains in full ALL_JS_I18N_KEYS
        self::assertContains('ui.stats', BrowserComponent::ALL_JS_I18N_KEYS);
        self::assertArrayHasKey('dropzone_widget.readonly_notice', $dz->getI18nMap());
    }

    public function testSweep107ProductionStabilityFixes(): void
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
                    'driver_options' => ['bucket' => 'b', 'region' => 'eu-central-1', 'endpoint' => 'https://s3.test'],
                ],
            ],
            'profiles' => [
                'admin_root' => [
                    'volumes' => ['baski'],
                    'storage_quota' => null,
                    'security' => ['voter_enabled' => false],
                ],
                'tenant_scoped' => [
                    'volumes' => ['baski'],
                    'upload_max_size' => '10M',
                    'storage_quota' => '50M',
                    'user_scope' => ['enabled' => true, 'prefix' => 'users', 'segment_prefix' => ''],
                    'security' => ['voter_enabled' => false],
                ],
                'direct_s3' => [
                    'volumes' => ['cloud'],
                    'upload_max_size' => '10M',
                    'direct_upload' => ['enabled' => true, 'max_size' => '5G'],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        ]]);
        $provider = new YamlConfigProvider($config['defaults'], $config['volumes'], $config['profiles']);
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $urlGen = $this->createStub(UrlGeneratorInterface::class);
        $urlGen->method('generate')->willReturnCallback(static fn (string $name): string => '/_fm/' . $name);

        $dz = new DropzoneComponent(
            configProvider: $provider,
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            csrfValidator: new CsrfRequestValidator(null),
            urlGenerator: $urlGen,
            messageTranslator: new MessageTranslator(),
            authorizer: new FileManagerAuthorizer(null),
        );

        // 1. DropzoneComponent: direct_upload max label vs server max label, hasUploadPermission vs disabled, BCP-47/RTL delegation
        $dz->profile = 'direct_s3';
        self::assertSame('5G', $dz->getMaxUploadLabel());
        self::assertSame('10M', $dz->getServerMaxUploadLabel());

        $dz->disabled = true;
        self::assertTrue($dz->hasUploadPermission(), 'hasUploadPermission() must stay true when disabled so dynamic JS unlock works');
        self::assertFalse($dz->canUpload(), 'canUpload() must stay false when disabled');
        $dz->disabled = false;

        $dz->locale = 'ar-Latn';
        self::assertFalse($dz->isRtl(), 'Explicit Latin script subtag must resolve LTR via MessageTranslator');
        $dz->locale = 'az-Arab';
        self::assertTrue($dz->isRtl(), 'Explicit Arabic script subtag must resolve RTL via MessageTranslator');
        $dz->locale = 'zh_cn';
        self::assertSame('zh-CN', $dz->getBcp47Locale());
        $dz->locale = 'en';

        // 2. Dropzone.html.twig renders with real Symfony ComponentAttributes containing data-model* without TypeError
        $twig = new Environment(new FilesystemLoader([dirname(__DIR__, 3) . '/templates']));
        $escaper = $twig->getRuntime(EscaperRuntime::class);
        $escaper->addSafeClass(ComponentAttributes::class, ['html']);
        $realAttrs = new ComponentAttributes([
            'data-model' => 'baskiDosya',
            'data-model-flag' => true,
            'data-model-ignored' => false,
            'data-testid' => 'dz-wrap',
        ], $escaper);
        $html = $twig->render('components/Dropzone.html.twig', [
            'this' => $dz,
            'attributes' => $realAttrs,
        ]);
        self::assertStringContainsString('data-model="baskiDosya"', $html);
        self::assertStringContainsString('data-model-flag="data-model-flag"', $html);
        self::assertStringNotContainsString('data-model-ignored', $html);
        self::assertStringContainsString('data-liveux--file-manager-bundle--dropzone-max-size-label-value="10M"', $html);
        self::assertMatchesRegularExpression('/<div[^>]*data-testid="dz-wrap"[^>]*>/', $html);
        self::assertDoesNotMatchRegularExpression('/<div[^>]*data-model="baskiDosya"/', $html);

        // 3. DirectoryLister::searchRecursive() sorts BEFORE slicing to $maxResults
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . '2024', 0777, true);
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . '2026', 0777, true);
        $oldA = $this->tempDir . DIRECTORY_SEPARATOR . '2024' . DIRECTORY_SEPARATOR . 'a_old.png';
        $oldB = $this->tempDir . DIRECTORY_SEPARATOR . '2024' . DIRECTORY_SEPARATOR . 'b_old.png';
        $oldC = $this->tempDir . DIRECTORY_SEPARATOR . '2024' . DIRECTORY_SEPARATOR . 'c_old.png';
        $newZ = $this->tempDir . DIRECTORY_SEPARATOR . '2026' . DIRECTORY_SEPARATOR . 'z_newest.png';
        file_put_contents($oldA, 'a');
        file_put_contents($oldB, 'b');
        file_put_contents($oldC, 'c');
        file_put_contents($newZ, 'z');
        touch($oldA, 1_700_000_001);
        touch($oldB, 1_700_000_002);
        touch($oldC, 1_700_000_003);
        touch($newZ, 1_760_000_999);

        $lister = new DirectoryLister(
            volumeRegistry: $registry,
            pathNormalizer: new PathNormalizer(),
            fileSecurityGuard: new FileSecurityGuard(),
            cacheManager: new DirectoryCacheManager(),
            metadataStorage: new NullMetadataStorage(),
            authorizer: new FileManagerAuthorizer(null),
        );
        $recursiveNewest = $lister->searchRecursive(
            profile: $provider->getProfile('admin_root'),
            volumeName: 'baski',
            basePath: '',
            search: '',
            typeFilter: 'file',
            maxResults: 2,
            sortBy: 'date',
            sortDirection: 'desc',
        );
        self::assertCount(2, $recursiveNewest->items);
        self::assertSame('2026/z_newest.png', $recursiveNewest->items[0]->path);

        // 4. StorageQuotaChecker unscoped admin dirScoped write acquires LOCK_SH on intermediate tenant root
        $quotaChecker = new StorageQuotaChecker($registry, new PathNormalizer(), new DirectoryCacheManager());
        $heldSharedProp = new ReflectionProperty(StorageQuotaChecker::class, 'heldSharedVolumeLocks');
        $adminSharedKeys = $quotaChecker->withQuotaLock(
            $provider->getProfile('admin_root'),
            'baski',
            static fn (): array => array_keys($heldSharedProp->getValue()),
            true,
            'users/42/docs',
        );
        $tenantPhysical = rtrim(str_replace('\\', '/', (string) realpath($this->tempDir)), '/') . '/users/42';
        if (DIRECTORY_SEPARATOR === '\\' || PHP_OS_FAMILY === 'Darwin') {
            $tenantPhysical = mb_strtolower($tenantPhysical, 'UTF-8');
        }
        $expectedTenantKey = 'quota_' . substr(hash('sha256', 'local|' . $tenantPhysical), 0, 3);
        self::assertContains($expectedTenantKey, $adminSharedKeys);

        // 5. FileManagerPickerType multiple:true ModelTransformer normalizes legacy plain string to JSON array
        $formFactory = Forms::createFormFactoryBuilder()
            ->addType(new FileManagerPickerType(
                configProvider: $provider,
                messageTranslator: new MessageTranslator(),
                volumeRegistry: $registry,
                urlGenerator: $urlGen,
            ))
            ->getFormFactory();
        $form = $formFactory->create(FileManagerPickerType::class, '/uploads/baski/legacy.png', [
            'profile' => 'admin_root',
            'multiple' => true,
        ]);
        self::assertSame('["/uploads/baski/legacy.png"]', $form->getViewData());

        // 6. RegisterTwigFallbackPathPass appends bundle templates path to twig.loader.native_filesystem
        $cb = new ContainerBuilder();
        $cb->setDefinition('twig.loader.native_filesystem', new Definition());
        (new RegisterTwigFallbackPathPass(dirname(__DIR__, 3) . '/templates'))->process($cb);
        $calls = $cb->getDefinition('twig.loader.native_filesystem')->getMethodCalls();
        self::assertCount(1, $calls);
        self::assertSame('addPath', $calls[0][0]);
        self::assertSame('LiveUXFileManager', $calls[0][1][1]);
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
