<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Service;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\DataCollector\FileManagerDataCollector;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\FileManagerVoter;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use ZipArchive;

final class PerformanceOptimizationPaketATest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_pa_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testAutoInjectSkipsErrorAndProfilerResponsesAndUsesLazyLocator(): void
    {
        $twigInstantiations = 0;
        $locator = new ServiceLocator([
            'twig' => static function () use (&$twigInstantiations): Environment {
                ++$twigInstantiations;

                return new Environment(new ArrayLoader([
                    '@LiveUXFileManager/components/DialogHost.html.twig' => '<div data-controller="liveux--file-manager-bundle--dialog"></div>',
                ]));
            },
        ]);

        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: null,
            enabled: true,
            lazyServices: $locator,
        );
        $kernel = $this->createStub(HttpKernelInterface::class);

        // JSON response must never instantiate Twig
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/api'), HttpKernelInterface::MAIN_REQUEST, new JsonResponse(['ok' => true])));
        self::assertSame(0, $twigInstantiations);

        // 404 / 500 HTML error pages must be skipped without instantiating Twig
        $res404 = new Response('<html><body>Not Found</body></html>', 404, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/missing'), HttpKernelInterface::MAIN_REQUEST, $res404));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $res404->getContent());
        self::assertSame(0, $twigInstantiations);

        // _profiler routes must be skipped without instantiating Twig
        $profReq = Request::create('/_profiler/abc');
        $profReq->attributes->set('_route', '_profiler');
        $profRes = new Response('<html><body>Profiler</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, $profReq, HttpKernelInterface::MAIN_REQUEST, $profRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $profRes->getContent());
        self::assertSame(0, $twigInstantiations);

        // 422 Turbo form validation response & 200 HTML response inject cleanly via fast-path
        $res422 = new Response('<!doctype html><html><head><title>Form</title></head><body><form><p>Error</p></form></body></html>', 422, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/form'), HttpKernelInterface::MAIN_REQUEST, $res422));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $res422->getContent());
        self::assertSame(1, $twigInstantiations);

        // Unclosed quote before </body></html> must still safely fall back and refuse injection
        $malformed = '<html><body><div title="unclosed></body></html>';
        $resMalformed = new Response($malformed, 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse(new ResponseEvent($kernel, Request::create('/bad'), HttpKernelInterface::MAIN_REQUEST, $resMalformed));
        self::assertSame($malformed, (string) $resMalformed->getContent());
    }

    public function testFileManagerVoterOverridesCacheableSupportChecksAndDataCollectorAvoidsZipService(): void
    {
        $voter = new FileManagerVoter();
        self::assertTrue($voter->supportsAttribute(FileManagerPermissions::VIEW));
        self::assertFalse($voter->supportsAttribute('ROLE_ADMIN'));
        self::assertTrue($voter->supportsType(FileManagerSubject::class));
        self::assertFalse($voter->supportsType(stdClass::class));

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: ['main' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir]],
            profiles: ['default' => ['volumes' => ['main']]],
        );
        $collector = new FileManagerDataCollector(
            $provider,
            new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver(), null, 'sec'),
            null,
            null,
        );
        $collector->collect(Request::create('/'), new Response());
        self::assertSame(class_exists(ZipArchive::class), $collector->getDiagnostics()['zip']);
        self::assertContains('classic', $collector->getIconSets());
    }

    public function testTwigDescribeFieldItemPrefersThumbnailWhenRequestedAndStatelessFunctionsWorkWithoutRuntime(): void
    {
        // Stateless extension functions work even in lazy-runtime mode (no UrlGenerator)
        $lazyExt = new FileManagerTwigExtension();
        self::assertSame('tr-TR', $lazyExt->getBcp47Locale('tr_TR'));
        self::assertTrue($lazyExt->isRtlLocale('ar'));
        self::assertSame(['a.jpg', 'b.jpg'], $lazyExt->normalizeFieldItems('["a.jpg","b.jpg"]'));

        $configProvider = new YamlConfigProvider(
            defaults: [],
            volumes: ['pub' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir, 'url_prefix' => '/uploads']],
            profiles: ['default' => ['volumes' => ['pub'], 'thumbnail' => ['enabled' => true]]],
        );
        $registry = new VolumeRegistry($configProvider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $urlGen = new class implements UrlGeneratorInterface {
            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                $route = $name === 'liveux_file_manager_thumb' ? '/_liveux-file-manager/thumb' : '/_liveux-file-manager/download';

                return $route . '?' . http_build_query($parameters);
            }
        };

        $ext = new FileManagerTwigExtension($urlGen, null, null, $configProvider, $registry);

        // Default BC: preferThumbnail=false preserves public URL
        $defaultRel = $ext->describeFieldItem('products/hero.jpg', 'default', null, true, false);
        self::assertSame('/uploads/products/hero.jpg', $defaultRel['imgSrc']);

        // EasyAdmin index: preferThumbnail=true resolves /thumb WebP for both relative paths and matching public URLs
        $thumbRel = $ext->describeFieldItem('products/hero.jpg', 'default', null, true, true);
        self::assertStringStartsWith('/_liveux-file-manager/thumb?', (string) $thumbRel['imgSrc']);

        $thumbUrl = $ext->describeFieldItem('/uploads/products/hero.jpg', 'default', null, true, true);
        self::assertStringStartsWith('/_liveux-file-manager/thumb?', (string) $thumbUrl['imgSrc']);
        self::assertSame('/uploads/products/hero.jpg', $thumbUrl['href']);
    }

    public function testDownloadAndThumbnailHttpCachingRevalidationAndPublicSessionHandling(): void
    {
        $pngBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
        self::assertIsString($pngBytes);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'photo.png', $pngBytes);

        $provider = new YamlConfigProvider(
            defaults: ['base_path' => $this->tempDir],
            volumes: [
                'public_vol' => ['driver' => 'LocalFileSystem', 'path' => $this->tempDir, 'private' => false],
            ],
            profiles: [
                'open' => [
                    'volumes' => ['public_vol'],
                    'security' => ['voter_enabled' => false],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'thumbnail' => ['enabled' => true, 'driver' => 'gd', 'format' => 'png', 'cache_dir' => $this->tempDir . '/_thumbs'],
                ],
                'private_ttl' => [
                    'volumes' => ['public_vol'],
                    'security' => ['voter_enabled' => false],
                    'cache' => ['enabled' => true, 'ttl' => 300],
                    'thumbnail' => ['enabled' => true, 'driver' => 'gd', 'format' => 'png', 'private_max_age' => 300, 'cache_dir' => $this->tempDir . '/_thumbs2'],
                ],
            ],
        );
        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));

        // DownloadController: inline preview on public volume with session uses private, no-cache + working ETag/304 + NO_AUTO_CACHE_CONTROL_HEADER
        $dl = new DownloadController($provider, $registry, new PathNormalizer());
        $req1 = Request::create('/download', 'GET', ['profile' => 'open', 'path' => 'photo.png', 'inline' => '1']);
        $req1->setSession(new Session(new MockArraySessionStorage()));
        $req1->cookies->set($req1->getSession()->getName(), 'sid123');
        $res1 = $dl($req1);
        self::assertSame('true', $res1->headers->get(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER));
        self::assertStringContainsString('no-cache', (string) $res1->headers->get('Cache-Control'));
        self::assertStringNotContainsString('no-store', (string) $res1->headers->get('Cache-Control'));
        $etag = $res1->getEtag();
        self::assertNotNull($etag);

        $req2 = Request::create('/download', 'GET', ['profile' => 'open', 'path' => 'photo.png', 'inline' => '1']);
        $req2->headers->set('If-None-Match', $etag);
        $res2 = $dl($req2);
        self::assertSame(Response::HTTP_NOT_MODIFIED, $res2->getStatusCode());

        // ThumbnailController: explicitly public non-voter volume stays immutable with ?v= even when browser has a session cookie
        $thumbCtrl = new ThumbnailController(
            $provider,
            $registry,
            new PathNormalizer(),
            new ThumbnailManager(new ImagickThumbnailDriver(), new GdThumbnailDriver()),
        );
        $tReq = Request::create('/thumb', 'GET', ['profile' => 'open', 'path' => 'photo.png', 'v' => '12345']);
        $tReq->setSession(new Session(new MockArraySessionStorage()));
        $tReq->cookies->set($tReq->getSession()->getName(), 'sid123');
        $tRes = $thumbCtrl($tReq);
        self::assertStringContainsString('public', (string) $tRes->headers->get('Cache-Control'));
        self::assertStringContainsString('immutable', (string) $tRes->headers->get('Cache-Control'));

        // ThumbnailController: Authorization header with private_max_age=300 emits private, max-age=300 (never public)
        $pReq = Request::create('/thumb', 'GET', ['profile' => 'private_ttl', 'path' => 'photo.png', 'v' => '12345']);
        $pReq->headers->set('Authorization', 'Bearer token');
        $pRes = $thumbCtrl($pReq);
        self::assertStringContainsString('private', (string) $pRes->headers->get('Cache-Control'));
        self::assertStringContainsString('max-age=300', (string) $pRes->headers->get('Cache-Control'));
        self::assertStringNotContainsString('public', (string) $pRes->headers->get('Cache-Control'));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        @rmdir($dir);
    }
}
