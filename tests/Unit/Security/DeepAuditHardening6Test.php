<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use DateTimeImmutable;
use LiveUX\FileManagerBundle\Bridge\SymfonyAI\SymfonyAiAssetEnricher;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Event\FileUploadedEvent;
use LiveUX\FileManagerBundle\Event\FolderCreatedEvent;
use LiveUX\FileManagerBundle\Event\ItemRenamedEvent;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

final class DeepAuditHardening6Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep6_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testCloudErrorClassifierRedactsUrlsHeadersJsonSecretsAndAwsKeyIds(): void
    {
        $classifier = new CloudErrorClassifier();

        $urlSanitized = $classifier->sanitizeDiagnosticText('Failed connecting to https://alice:s3cr3tPass@s3.example.com/bucket');
        self::assertStringContainsString('https://[REDACTED]@s3.example.com/bucket', $urlSanitized);
        self::assertStringNotContainsString('alice', $urlSanitized);
        self::assertStringNotContainsString('s3cr3tPass', $urlSanitized);

        $headersSanitized = $classifier->sanitizeDiagnosticText(
            "Proxy-Authorization: Basic dXNlcjpwYXNz\nX-Amz-Security-Token: FwoGZXIvYXdz\nX-Api-Key: sk-live-99999",
        );
        self::assertStringContainsString('Proxy-Authorization: [REDACTED]', $headersSanitized);
        self::assertStringContainsString('X-Amz-Security-Token: [REDACTED]', $headersSanitized);
        self::assertStringContainsString('X-Api-Key: [REDACTED]', $headersSanitized);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $headersSanitized);
        self::assertStringNotContainsString('FwoGZXIvYXdz', $headersSanitized);
        self::assertStringNotContainsString('sk-live-99999', $headersSanitized);

        $jsonSanitized = $classifier->sanitizeDiagnosticText(
            '{"secret":"s1","password":"p2","token":"t3","private_key":"k4","access_key":"a5"}',
        );
        self::assertStringContainsString('"secret":"[REDACTED]"', $jsonSanitized);
        self::assertStringContainsString('"password":"[REDACTED]"', $jsonSanitized);
        self::assertStringContainsString('"token":"[REDACTED]"', $jsonSanitized);
        self::assertStringContainsString('"private_key":"[REDACTED]"', $jsonSanitized);
        self::assertStringContainsString('"access_key":"[REDACTED]"', $jsonSanitized);
        self::assertStringNotContainsString('"s1"', $jsonSanitized);
        self::assertStringNotContainsString('"p2"', $jsonSanitized);
        self::assertStringNotContainsString('"t3"', $jsonSanitized);
        self::assertStringNotContainsString('"k4"', $jsonSanitized);
        self::assertStringNotContainsString('"a5"', $jsonSanitized);

        $awsKeySanitized = $classifier->sanitizeDiagnosticText(
            'Denied for AKIAIOSFODNN7EXAMPLE and temp ASIAIOSFODNN7EXAMPLE',
        );
        self::assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $awsKeySanitized);
        self::assertStringNotContainsString('ASIAIOSFODNN7EXAMPLE', $awsKeySanitized);
        self::assertSame('Denied for [REDACTED] and temp [REDACTED]', $awsKeySanitized);
    }

    public function testDownloadAndShareControllersEnforceRfc9110ExactIfRangeAndRejectEmptyHeader(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'default' => ['label' => 'Default', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => ['volumes' => ['default']],
            ],
        );
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();

        $downloadController = new DownloadController($provider, $registry, $normalizer);
        $downloadMatcher = new ReflectionMethod(DownloadController::class, 'matchesIfRange');

        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $shareService = new ShareLinkService($registry, $normalizer, $urlGenerator, new UriSigner('deep6-secret'));
        $shareController = new ShareController($provider, $registry, $normalizer, $shareService);
        $shareMatcher = new ReflectionMethod(ShareController::class, 'matchesShareIfRange');

        $mtime = 1700000000;
        $exactDate = (new DateTimeImmutable('@' . $mtime))->format(\DATE_RFC7231);
        $futureDate = (new DateTimeImmutable('@' . ($mtime + 60)))->format(\DATE_RFC7231);
        $pastDate = (new DateTimeImmutable('@' . ($mtime - 60)))->format(\DATE_RFC7231);

        // Missing If-Range header -> true
        $noHeaderReq = Request::create('/download');
        self::assertTrue((bool) $downloadMatcher->invoke($downloadController, $noHeaderReq, 'etag1', $mtime));
        self::assertTrue((bool) $shareMatcher->invoke($shareController, $noHeaderReq, $mtime));

        // Present but empty If-Range header -> false
        $emptyReq = Request::create('/download');
        $emptyReq->headers->set('If-Range', '');
        self::assertFalse((bool) $downloadMatcher->invoke($downloadController, $emptyReq, 'etag1', $mtime));
        self::assertFalse((bool) $shareMatcher->invoke($shareController, $emptyReq, $mtime));

        // Exact HTTP-date match -> true
        $exactReq = Request::create('/download');
        $exactReq->headers->set('If-Range', $exactDate);
        self::assertTrue((bool) $downloadMatcher->invoke($downloadController, $exactReq, 'etag1', $mtime));
        self::assertTrue((bool) $shareMatcher->invoke($shareController, $exactReq, $mtime));

        // Future HTTP-date (non-exact) -> false under RFC 9110 §13.1.5
        $futureReq = Request::create('/download');
        $futureReq->headers->set('If-Range', $futureDate);
        self::assertFalse((bool) $downloadMatcher->invoke($downloadController, $futureReq, 'etag1', $mtime));
        self::assertFalse((bool) $shareMatcher->invoke($shareController, $futureReq, $mtime));

        // Past HTTP-date -> false
        $pastReq = Request::create('/download');
        $pastReq->headers->set('If-Range', $pastDate);
        self::assertFalse((bool) $downloadMatcher->invoke($downloadController, $pastReq, 'etag1', $mtime));
        self::assertFalse((bool) $shareMatcher->invoke($shareController, $pastReq, $mtime));
    }

    public function testApiControllerFilesystemErrorJsonResponseHandlesArrayVolumeQuerySafely(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'default' => ['label' => 'Default', 'driver' => 'LocalFileSystem', 'path' => $this->tempDir],
            ],
            profiles: [
                'default' => ['volumes' => ['default']],
            ],
        );
        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();

        $controller = new ApiController(
            configProvider: $provider,
            volumeRegistry: $registry,
            directoryLister: new DirectoryLister($registry, $normalizer, new DirectoryCacheManager(), new NullMetadataStorage()),
            pathNormalizer: $normalizer,
        );

        $method = new ReflectionMethod(ApiController::class, 'filesystemErrorJsonResponse');
        $request = Request::create('/api/list?volume[]=x', 'GET');

        $response = $method->invoke($controller, new RuntimeException('Storage failure'), Response::HTTP_BAD_GATEWAY, $request);
        self::assertInstanceOf(JsonResponse::class, $response);
        self::assertSame(Response::HTTP_BAD_GATEWAY, $response->getStatusCode());

        $decoded = json_decode((string) $response->getContent(), true);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok'] ?? true);
    }

    public function testSymfonyAiAssetEnricherNormalizesParameterizedMimeTypes(): void
    {
        $normalize = new ReflectionMethod(SymfonyAiAssetEnricher::class, 'normalizeMimeType');
        self::assertSame('text/plain', $normalize->invoke(null, 'text/plain; charset=utf-8'));
        self::assertSame('image/jpeg', $normalize->invoke(null, ' IMAGE/JPEG ; quality=90 '));

        if (interface_exists(PlatformInterface::class)) {
            $platform = $this->createStub(PlatformInterface::class);
            $enricher = new SymfonyAiAssetEnricher($platform);
            self::assertTrue($enricher->supports('text/plain; charset=utf-8'));
            self::assertTrue($enricher->supports('IMAGE/PNG; version=1'));
            self::assertFalse($enricher->supports('application/pdf; charset=utf-8'));
        }
    }

    public function testAutoInjectDialogHostSubscriberBalancedVsUnclosedTemplate(): void
    {
        $twig = $this->createStub(Environment::class);
        $twig->method('render')->willReturn('<div data-liveux-fm-dialog-host="1"></div>');

        $subscriber = new AutoInjectDialogHostSubscriber($twig, true);
        $kernel = $this->createStub(HttpKernelInterface::class);
        $isPrefixSafe = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'isPrefixSafeFromIgnoredContainers');

        // Balanced <template>...</template> stays on fast-path and injects before </body>
        $balancedPrefix = '<html><body><template id="row"><p>Item</p></template><main>Ok</main>';
        self::assertTrue((bool) $isPrefixSafe->invoke($subscriber, $balancedPrefix));

        $balancedRes = new Response($balancedPrefix . '</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/balanced'), HttpKernelInterface::MAIN_REQUEST, $balancedRes));
        self::assertStringContainsString('data-liveux-fm-dialog-host="1"', (string) $balancedRes->getContent());

        // Unclosed <template> before </body> fails balance check and must NOT inject inside <template>
        $unclosedPrefix = '<html><body><template id="row"><p>Item</p>';
        self::assertFalse((bool) $isPrefixSafe->invoke($subscriber, $unclosedPrefix));

        $unclosedHtml = $unclosedPrefix . '</body></html>';
        $unclosedRes = new Response($unclosedHtml, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/unclosed-tpl'), HttpKernelInterface::MAIN_REQUEST, $unclosedRes));
        self::assertSame($unclosedHtml, (string) $unclosedRes->getContent());

        // Stray closing </template> before opening <template> drops depth below 0 -> unsafe
        self::assertFalse((bool) $isPrefixSafe->invoke($subscriber, '<html><body></template><template>'));
    }

    public function testCacheInvalidationListenerSkipsTreeOnFileRenameAndDeepIndexOnLocalVolumes(): void
    {
        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'local_vol' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                ],
                'mem_vol' => [
                    'label' => 'Mem',
                    'driver' => 'InMemory',
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local_vol', 'mem_vol'],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'ui' => ['show_folder_item_count' => false],
                ],
            ],
        );

        $factory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $factory);
        $normalizer = new PathNormalizer();
        $cachePool = new ArrayAdapter();
        $cacheManager = new DirectoryCacheManager($cachePool);
        $listener = new CacheInvalidationListener($cacheManager, $normalizer, $provider, $registry);

        $profile = $provider->getProfile('default');
        $localVolume = $registry->getVolumeForProfile($profile, 'local_vol');
        $memVolume = $registry->getVolumeForProfile($profile, 'mem_vol');

        $localTreeKey = $normalizer->buildCanonicalKey($localVolume, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
        $localDeepKey = $normalizer->buildCanonicalKey($localVolume, DirectoryLister::DEEP_INDEX_CACHE_KEY, $profile->basePath);
        $memTreeKey = $normalizer->buildCanonicalKey($memVolume, DirectoryLister::TREE_CACHE_KEY, $profile->basePath);
        $memDeepKey = $normalizer->buildCanonicalKey($memVolume, DirectoryLister::DEEP_INDEX_CACHE_KEY, $profile->basePath);

        $treeComputations = 0;
        $deepComputations = 0;
        $cacheManager->remember($profile, $localTreeKey, static function () use (&$treeComputations): array {
            ++$treeComputations;

            return ['v' => $treeComputations];
        });
        $cacheManager->remember($profile, $localDeepKey, static function () use (&$deepComputations): array {
            ++$deepComputations;

            return ['v' => $deepComputations];
        });

        // 1. File-only rename on local volume skips BOTH __tree_v2__ and __cloud_deep_index__
        $listener->onMutate(new ItemRenamedEvent(
            $profile,
            $localVolume,
            'a.txt',
            $normalizer->buildCanonicalKey($localVolume, 'a.txt', $profile->basePath),
            'b.txt',
            $normalizer->buildCanonicalKey($localVolume, 'b.txt', $profile->basePath),
            false,
        ));
        $cacheManager->remember($profile, $localTreeKey, static function () use (&$treeComputations): array {
            ++$treeComputations;

            return ['v' => $treeComputations];
        });
        $cacheManager->remember($profile, $localDeepKey, static function () use (&$deepComputations): array {
            ++$deepComputations;

            return ['v' => $deepComputations];
        });
        self::assertSame(1, $treeComputations, 'File-only rename must NOT invalidate __tree_v2__');
        self::assertSame(1, $deepComputations, 'Local volume mutation must NOT invalidate __cloud_deep_index__');

        // 2. File upload with show_folder_item_count=false skips BOTH __tree_v2__ and __cloud_deep_index__
        $listener->onMutate(new FileUploadedEvent(
            $profile,
            $localVolume,
            'new.txt',
            $normalizer->buildCanonicalKey($localVolume, 'new.txt', $profile->basePath),
            128,
        ));
        $cacheManager->remember($profile, $localTreeKey, static function () use (&$treeComputations): array {
            ++$treeComputations;

            return ['v' => $treeComputations];
        });
        $cacheManager->remember($profile, $localDeepKey, static function () use (&$deepComputations): array {
            ++$deepComputations;

            return ['v' => $deepComputations];
        });
        self::assertSame(1, $treeComputations, 'File upload when show_folder_item_count=false must NOT invalidate __tree_v2__');
        self::assertSame(1, $deepComputations, 'Local volume file upload must NOT invalidate __cloud_deep_index__');

        // 3. Folder creation on local volume invalidates __tree_v2__ but STILL skips __cloud_deep_index__
        $listener->onMutate(new FolderCreatedEvent(
            $profile,
            $localVolume,
            'subdir',
            $normalizer->buildCanonicalKey($localVolume, 'subdir', $profile->basePath),
        ));
        $cacheManager->remember($profile, $localTreeKey, static function () use (&$treeComputations): array {
            ++$treeComputations;

            return ['v' => $treeComputations];
        });
        $cacheManager->remember($profile, $localDeepKey, static function () use (&$deepComputations): array {
            ++$deepComputations;

            return ['v' => $deepComputations];
        });
        self::assertSame(2, $treeComputations, 'Folder creation must invalidate __tree_v2__');
        self::assertSame(1, $deepComputations, 'Local volume folder creation must still NOT invalidate __cloud_deep_index__');

        // 4. Non-local volume folder creation invalidates BOTH __tree_v2__ and __cloud_deep_index__
        $memTreeComputations = 0;
        $memDeepComputations = 0;
        $cacheManager->remember($profile, $memTreeKey, static function () use (&$memTreeComputations): array {
            ++$memTreeComputations;

            return ['v' => $memTreeComputations];
        });
        $cacheManager->remember($profile, $memDeepKey, static function () use (&$memDeepComputations): array {
            ++$memDeepComputations;

            return ['v' => $memDeepComputations];
        });
        $listener->onMutate(new FolderCreatedEvent(
            $profile,
            $memVolume,
            'cloud-dir',
            $normalizer->buildCanonicalKey($memVolume, 'cloud-dir', $profile->basePath),
        ));
        $cacheManager->remember($profile, $memTreeKey, static function () use (&$memTreeComputations): array {
            ++$memTreeComputations;

            return ['v' => $memTreeComputations];
        });
        $cacheManager->remember($profile, $memDeepKey, static function () use (&$memDeepComputations): array {
            ++$memDeepComputations;

            return ['v' => $memDeepComputations];
        });
        self::assertSame(2, $memTreeComputations, 'Non-local folder creation must invalidate __tree_v2__');
        self::assertSame(2, $memDeepComputations, 'Non-local folder creation must invalidate __cloud_deep_index__');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $entries = scandir($dir);
        if ($entries === false) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
