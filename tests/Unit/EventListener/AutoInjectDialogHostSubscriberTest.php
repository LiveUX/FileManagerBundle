<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\EventListener;

use LiveUX\FileManagerBundle\DependencyInjection\Configuration;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AutoInjectDialogHostSubscriberTest extends TestCase
{
    public function testInjectsDialogHostBeforeClosingBodyOnHtmlResponse(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber($this->createTwig(), true, 'default', 2500);
        $request = Request::create('/admin/products');
        $request->setLocale('tr');
        $response = new Response('<html><body><h1>Hello</h1></body></html>', 200, ['Content-Type' => 'text/html; charset=UTF-8']);

        $subscriber->onKernelResponse($this->createEvent($request, $response));

        $content = (string) $response->getContent();
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', $content);
        self::assertStringContainsString('profile=default|locale=tr|z=2500', $content);
        self::assertStringEndsWith('</body></html>', $content);
    }

    public function testDoesNotDuplicateIfManualDialogHostAlreadyPresent(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber($this->createTwig(), true);
        $request = Request::create('/admin/products');
        $html = '<html><body><div data-controller="liveux--file-manager-bundle--dialog"></div></body></html>';
        $response = new Response($html, 200, ['Content-Type' => 'text/html']);

        $subscriber->onKernelResponse($this->createEvent($request, $response));

        self::assertSame(1, substr_count((string) $response->getContent(), 'liveux--file-manager-bundle--dialog'));
    }

    public function testSkipsNonHtmlAjaxTurboFrameRedirectsAndDisabledState(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber($this->createTwig(), true);

        // JSON response
        $jsonRes = new JsonResponse(['ok' => true]);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/api'), $jsonRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $jsonRes->getContent());

        // AJAX request
        $ajaxReq = Request::create('/partial', 'GET', [], [], [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
        $ajaxRes = new Response('<html><body>Partial</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent($ajaxReq, $ajaxRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $ajaxRes->getContent());

        // Turbo Frame request
        $turboReq = Request::create('/frame', 'GET', [], [], [], ['HTTP_TURBO_FRAME' => 'modal_frame']);
        $turboRes = new Response('<html><body>Frame</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent($turboReq, $turboRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $turboRes->getContent());

        // Redirect response
        $redirectRes = new RedirectResponse('/login');
        $subscriber->onKernelResponse($this->createEvent(Request::create('/secret'), $redirectRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $redirectRes->getContent());

        // Disabled via config
        $disabled = new AutoInjectDialogHostSubscriber($this->createTwig(), false);
        $htmlRes = new Response('<html><body>Hi</body></html>', 200, ['Content-Type' => 'text/html']);
        $disabled->onKernelResponse($this->createEvent(Request::create('/'), $htmlRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $htmlRes->getContent());
    }

    public function testRespectsAutoInjectIncludeAndExcludePathPatterns(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: $this->createTwig(),
            enabled: true,
            includePaths: ['^/panel'],
            excludePaths: ['^/panel/departman', '[invalid-regex'],
        );

        // Public storefront path outside ^/panel -> skipped
        $publicRes = new Response('<html><body>Store</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/urunler'), $publicRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $publicRes->getContent());

        // Included ^/panel path -> injected
        $panelRes = new Response('<html><body>Panel</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/panel/medya/dosyayoneticisi/'), $panelRes));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $panelRes->getContent());

        // Excluded ^/panel/departman path -> exclude takes precedence over include
        $excludedRes = new Response('<html><body>Dept</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/panel/departman/uretim'), $excludedRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $excludedRes->getContent());
    }

    public function testPathMatchingHandlesPercentEncodedUnicodeMalformedUtf8AndEscapedHashDelimiter(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber(
            twig: $this->createTwig(),
            enabled: true,
            includePaths: ['^/panel', '^/yönetim'],
            excludePaths: ['^/panel/departman'],
        );

        // Percent-encoded ASCII path cannot bypass ^/panel/departman exclude
        $encodedExcludeRes = new Response('<html><body>Dept</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/%70anel/departman'), $encodedExcludeRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $encodedExcludeRes->getContent());

        // Percent-encoded UTF-8 path matches Unicode include pattern ^/yönetim
        $unicodeIncludeRes = new Response('<html><body>Admin</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/y%C3%B6netim'), $unicodeIncludeRes));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $unicodeIncludeRes->getContent());

        // Malformed UTF-8 bytes after rawurldecode still enforce ^/panel/departman exclude without failing /u
        $malformedRes = new Response('<html><body>Malformed</body></html>', 200, ['Content-Type' => 'text/html']);
        $subscriber->onKernelResponse($this->createEvent(Request::create('/panel/departman/%FF'), $malformedRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $malformedRes->getContent());

        // Pre-escaped \# delimiter inside pattern is not double-escaped into literal backslash + delimiter
        $hashSubscriber = new AutoInjectDialogHostSubscriber(
            twig: $this->createTwig(),
            enabled: true,
            includePaths: ['^/panel/tag\#1'],
        );
        $hashMatchRes = new Response('<html><body>Tag1</body></html>', 200, ['Content-Type' => 'text/html']);
        $hashSubscriber->onKernelResponse($this->createEvent(Request::create('/panel/tag%231'), $hashMatchRes));
        self::assertStringContainsString('liveux--file-manager-bundle--dialog', (string) $hashMatchRes->getContent());

        $hashMissRes = new Response('<html><body>Tag2</body></html>', 200, ['Content-Type' => 'text/html']);
        $hashSubscriber->onKernelResponse($this->createEvent(Request::create('/panel/tag%232'), $hashMissRes));
        self::assertStringNotContainsString('liveux--file-manager-bundle--dialog', (string) $hashMissRes->getContent());
    }

    public function testConfigurationRejectsNonStringOrEmptyAutoInjectPathEntries(): void
    {
        $processor = new Processor();
        $configuration = new Configuration();

        $valid = $processor->processConfiguration($configuration, [[
            'defaults' => [
                'auto_inject_paths' => ['^/panel', '%env(FM_INCLUDE_PATH)%'],
                'auto_inject_exclude_paths' => ['^/panel/departman'],
            ],
        ]]);
        self::assertSame(['^/panel', '%env(FM_INCLUDE_PATH)%'], $valid['defaults']['auto_inject_paths']);
        self::assertSame(['^/panel/departman'], $valid['defaults']['auto_inject_exclude_paths']);

        $invalidConfigs = [
            ['defaults' => ['auto_inject_exclude_paths' => [true]]],
            ['defaults' => ['auto_inject_paths' => [false]]],
            ['defaults' => ['auto_inject_paths' => ['   ']]],
            ['defaults' => ['auto_inject_paths' => [null]]],
        ];

        foreach ($invalidConfigs as $invalidConfig) {
            $threw = false;
            try {
                $processor->processConfiguration($configuration, [$invalidConfig]);
            } catch (InvalidConfigurationException) {
                $threw = true;
            }
            self::assertTrue($threw, 'Expected InvalidConfigurationException for invalid auto_inject path config.');
        }
    }

    private function createTwig(): Environment
    {
        return new Environment(new ArrayLoader([
            '@LiveUXFileManager/components/DialogHost.html.twig' => '<div id="liveux-fm-dialog-host" data-controller="liveux--file-manager-bundle--dialog">profile={{ profile }}|locale={{ locale }}|z={{ zIndex }}</div>',
        ]));
    }

    private function createEvent(Request $request, Response $response): ResponseEvent
    {
        $kernel = $this->createStub(HttpKernelInterface::class);

        return new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response);
    }
}
