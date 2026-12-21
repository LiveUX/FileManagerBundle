<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\EventListener;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use Psr\Container\ContainerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;
use Twig\Environment;

/**
 * Automatically injects the lazy-loaded DialogHost markup right before </body>
 * on full HTML responses (similar to Symfony's WebDebugToolbarListener), so
 * Modal, OffCanvas, FormType pickers and TinyMCE work with zero base.html.twig edits.
 */
final class AutoInjectDialogHostSubscriber implements EventSubscriberInterface, ResetInterface
{
    private const string HOST_MARKER = 'liveux--file-manager-bundle--dialog';

    private ?Environment $resolvedTwig = null;
    private bool $twigResolved = false;

    private ?ConfigProviderInterface $resolvedConfigProvider = null;
    private bool $configProviderResolved = false;

    private ?FileManagerAuthorizer $resolvedAuthorizer = null;

    private ?MessageTranslator $resolvedMessageTranslator = null;
    private bool $messageTranslatorResolved = false;

    private ?bool $hasVoterProtectedProfileCache = null;

    /** @var array<string, string> */
    private array $renderedHostCache = [];

    private ?string $lastMaskedHtmlHash = null;
    private ?string $lastMaskedHtmlRaw = null;
    private ?string $lastMaskedHtmlAttrs = null;

    /**
     * @param list<string> $includePaths
     * @param list<string> $excludePaths
     */
    public function __construct(
        private readonly ?Environment $twig = null,
        private readonly bool $enabled = true,
        private readonly string $defaultProfile = 'default',
        private readonly int $defaultZIndex = 1050,
        private readonly ?ConfigProviderInterface $configProvider = null,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?ContainerInterface $lazyServices = null,
        private readonly array $includePaths = [],
        private readonly array $excludePaths = [],
    ) {
    }

    public function reset(): void
    {
        $this->resolvedAuthorizer?->reset();
        $this->hasVoterProtectedProfileCache = null;
        $this->renderedHostCache = [];
        $this->lastMaskedHtmlHash = null;
        $this->lastMaskedHtmlRaw = null;
        $this->lastMaskedHtmlAttrs = null;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onKernelResponse', -128],
        ];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$this->shouldInject($event)) {
            return;
        }

        $response = $event->getResponse();
        $content = $response->getContent();
        if (!is_string($content) || $content === '') {
            return;
        }

        if (str_contains($content, self::HOST_MARKER) || stripos($content, '</body') === false) {
            return;
        }

        try {
            $bodyPos = $this->findLastTopLevelBodyCloseOffset($content);
            if ($bodyPos === null) {
                return;
            }

            $resolvedProfile = $this->resolveProfileName();
            $authorizedProfile = $resolvedProfile !== null
                ? $this->resolveAuthorizedProfileName($resolvedProfile)
                : null;
            if ($authorizedProfile === null) {
                return;
            }
            $hasPicker = $this->hasActivePickerMarkup($content);

            // On pages with active FileManagerPickerType widgets, picker_controller.js already registers
            // window.LiveUXFileManager; render a passive placeholder so dialog_controller.js + dialog.css
            // (~26.5 KB) stay at 0 KB until the user clicks Browse.
            $snippet = $this->renderDialogHost($event->getRequest(), $authorizedProfile, $hasPicker);
            if ($snippet === null) {
                return;
            }

            $updated = substr($content, 0, $bodyPos) . "\n" . $snippet . "\n" . substr($content, $bodyPos);
            $response->setContent($updated);
            $response->headers->remove('Content-Length');
            if ($response->headers->has('ETag')) {
                $response->setEtag(md5($updated), true);
            }
        } finally {
            $this->lastMaskedHtmlHash = null;
            $this->lastMaskedHtmlRaw = null;
            $this->lastMaskedHtmlAttrs = null;
        }
    }

    private function resolveAuthorizedProfileName(string $profileName): ?string
    {
        $configProvider = $this->getConfigProvider();
        if ($configProvider === null) {
            return $profileName;
        }

        $authorizer = $this->getAuthorizer();
        try {
            $primaryProfile = $configProvider->getProfile($profileName);
            if ($this->isProfileAuthorizedForView($authorizer, $primaryProfile)) {
                return $profileName;
            }

            foreach ($configProvider->getProfileNames() as $otherName) {
                if ($otherName === $profileName) {
                    continue;
                }
                $otherProfile = $configProvider->getProfile($otherName);
                if ($this->isProfileAuthorizedForView($authorizer, $otherProfile)) {
                    return $otherName;
                }
            }

            return null;
        } catch (Throwable) {
            return null;
        }
    }

    private function isProfileAuthorizedForView(FileManagerAuthorizer $authorizer, \LiveUX\FileManagerBundle\Config\ProfileConfig $profile): bool
    {
        $volumes = $profile->volumes !== [] ? $profile->volumes : [$profile->name];
        // When voter_enabled is false or no external voters are registered, VIEW depends solely on the
        // profile's static permission/role rule (identical across every attached volume).
        if (($profile->security['voter_enabled'] ?? true) !== true || !$authorizer->hasExternalVoters()) {
            return $authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $volumes[0]);
        }

        foreach ($volumes as $volumeName) {
            if ($authorizer->isGranted($profile, FileManagerPermissions::VIEW, '', $volumeName)) {
                return true;
            }
        }

        return false;
    }

    private function hasActivePickerMarkup(string $htmlContent): bool
    {
        $marker = 'liveux--file-manager-bundle--picker';
        $pos = stripos($htmlContent, $marker);
        if ($pos === false) {
            return false;
        }

        // Fast-path: verify the first occurrence sits inside a real data-controller attribute of an
        // active HTML tag outside comments / CDATA / raw-text / <template> / quoted attribute values.
        $prefix = substr($htmlContent, 0, $pos);
        if ($this->isPrefixSafeFromIgnoredContainers($prefix)) {
            $tagStart = strrpos($prefix, '<');
            if ($tagStart !== false && $this->isOffsetOutsideUnclosedTag($prefix, $pos, $tagStart)) {
                $len = strlen($htmlContent);
                $tagName = $this->readOpeningTagName($htmlContent, $tagStart + 1, $len);
                if ($tagName !== null) {
                    $windowEnd = $this->findOpeningTagClose($htmlContent, $tagStart + 1 + strlen($tagName), min($len, $tagStart + 8192));
                    if ($windowEnd !== null && $windowEnd > $pos) {
                        $tagSlice = substr($htmlContent, $tagStart, $windowEnd - $tagStart + 1);
                        if ($this->tagHasActivePickerController($tagSlice)) {
                            return true;
                        }
                    }
                }
            }
        }

        $masked = $this->maskIgnoredHtmlRegions($htmlContent, false);
        $maskedLen = strlen($masked);
        $markerLen = strlen($marker);
        $cursor = 0;
        while (($hit = stripos($masked, $marker, $cursor)) !== false) {
            // Walk real top-level opening tags forward from $cursor so a `<span data-controller="...picker">`
            // inside a quoted HTML attribute (e.g. data-bs-content='...') is skipped rather than reverse-matched.
            $foundTagEnd = null;
            while ($cursor < $hit) {
                $lt = strpos($masked, '<', $cursor);
                if ($lt === false || $lt >= $hit) {
                    break;
                }
                $tagName = $this->readOpeningTagName($masked, $lt + 1, $maskedLen);
                if ($tagName === null) {
                    $cursor = $lt + 1;
                    continue;
                }
                $tagEnd = $this->findOpeningTagClose($masked, $lt + 1 + strlen($tagName), $maskedLen);
                if ($tagEnd === null) {
                    return false;
                }
                if ($tagEnd >= $hit) {
                    if ($this->tagHasActivePickerController(substr($masked, $lt, $tagEnd - $lt + 1))) {
                        return true;
                    }
                    $foundTagEnd = $tagEnd;
                    break;
                }
                $cursor = $tagEnd + 1;
            }
            $cursor = $foundTagEnd !== null ? $foundTagEnd + 1 : $hit + $markerLen;
        }

        return false;
    }

    /**
     * Parses actual HTML attributes inside `<tag ...>` so a `data-controller="...picker"` substring
     * embedded inside an unrelated quoted attribute (e.g. `title="..."` or `data-demo='...'`) never
     * triggers a false-positive passive DialogHost or authorization bypass.
     */
    private function tagHasActivePickerController(string $tagSlice): bool
    {
        $len = strlen($tagSlice);
        if ($len < 3 || $tagSlice[0] !== '<') {
            return false;
        }
        $tagName = $this->readOpeningTagName($tagSlice, 1, $len);
        if ($tagName === null) {
            return false;
        }

        $i = 1 + strlen($tagName);
        while ($i < $len) {
            $i += strspn($tagSlice, " \t\n\r\f/", $i);
            if ($i >= $len || $tagSlice[$i] === '>') {
                break;
            }
            $nameLen = strcspn($tagSlice, " \t\n\r\f=>/\"'", $i);
            if ($nameLen === 0) {
                ++$i;
                continue;
            }
            $attrName = strtolower(substr($tagSlice, $i, $nameLen));
            $i += $nameLen;
            $i += strspn($tagSlice, " \t\n\r\f", $i);
            if ($i >= $len || $tagSlice[$i] !== '=') {
                continue;
            }
            ++$i;
            $i += strspn($tagSlice, " \t\n\r\f", $i);
            if ($i >= $len) {
                break;
            }

            $ch = $tagSlice[$i];
            if ($ch === '"' || $ch === "'") {
                $valStart = $i + 1;
                $close = strpos($tagSlice, $ch, $valStart);
                if ($close === false) {
                    return false;
                }
                $attrValue = substr($tagSlice, $valStart, $close - $valStart);
                $i = $close + 1;
            } else {
                $valLen = strcspn($tagSlice, " \t\n\r\f>", $i);
                $attrValue = substr($tagSlice, $i, $valLen);
                $i += $valLen;
            }

            if (
                $attrName === 'data-controller'
                && preg_match('/(?:^|[\t\n\f\r ])liveux--file-manager-bundle--picker(?:$|[\t\n\f\r ])/i', $attrValue) === 1
            ) {
                return true;
            }
        }

        return false;
    }

    private function isPrefixSafeFromIgnoredContainers(string $prefix): bool
    {
        $count = preg_match_all(
            '/(?:<!--|<!\[CDATA\[|<(?:script|style|textarea|title|iframe|xmp|noembed|noframes|noscript|template)(?:$|[\t\n\f\r \/>]))/i',
            $prefix,
            $matches,
            PREG_OFFSET_CAPTURE,
        );
        if ($count === false) {
            return false;
        }

        if ($count > 0) {
            $lastComment = null;
            $lastCdata = null;
            $lastRawTag = [];
            $firstTemplate = null;

            foreach ($matches[0] as [$token, $offset]) {
                if ($token === '<!--') {
                    $lastComment = $offset;
                } elseif ($token[1] === '!') {
                    $lastCdata = $offset;
                } else {
                    $tag = strtolower(rtrim(substr($token, 1), "\t\n\f\r />"));
                    if ($tag === 'template') {
                        $firstTemplate ??= $offset;
                    } else {
                        $lastRawTag[$tag] = $offset;
                    }
                }
            }

            if ($lastComment !== null && strpos($prefix, '-->', $lastComment + 4) === false) {
                return false;
            }
            if ($lastCdata !== null && strpos($prefix, ']]>', $lastCdata + 9) === false) {
                return false;
            }
            foreach ($lastRawTag as $tag => $lastOpen) {
                if (!$this->hasClosedRawTextTagAfter($prefix, $tag, $lastOpen + 1)) {
                    return false;
                }
            }
            if ($firstTemplate !== null && !$this->hasBalancedTemplates($prefix, $firstTemplate)) {
                return false;
            }
        }

        // Reject only `<` inside quoted HTML attribute values (possessive zero-backtracking scan).
        // Allowing `>` inside quotes preserves the C-level fast-path on Symfony UX / Stimulus pages
        // containing `data-action="click->controller#action"`, while `isOffsetOutsideUnclosedTag()`
        // uses quote-aware `findOpeningTagClose()` to verify tag boundaries accurately.
        return preg_match('/<[a-zA-Z](?:[^<>"\']++|"[^"<]*"|\'[^\'<]*\')*+(?:"[^"<]*<|\'[^\'<]*<)/', $prefix) !== 1;
    }

    private function hasBalancedTemplates(string $prefix, int $firstTemplate): bool
    {
        // Comments, CDATA, or raw-text/RCDATA elements inside or after `<template>` may contain
        // literal `</template>` text (e.g. `<script>const x = "</template>";</script>`), so fall
        // back to the full HTML tokenizer when any of them appear from the first `<template>` onward.
        if (preg_match('/<!--|<!\[CDATA\[|<(?:script|style|textarea|title|xmp|noscript|iframe|noembed|noframes)(?=[\t\n\f\r \/>])/i', $prefix, $ignored, 0, $firstTemplate) === 1) {
            return false;
        }

        $count = preg_match_all('/<(\/?)template(?=[\t\n\f\r \/>])/i', $prefix, $matches, 0, $firstTemplate);
        if ($count === false || $count === 0) {
            return true;
        }

        $depth = 0;
        foreach ($matches[1] as $slash) {
            if ($slash === '') {
                ++$depth;
            } else {
                --$depth;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0;
    }

    private function hasClosedRawTextTagAfter(string $prefix, string $tag, int $afterPos): bool
    {
        $needle = '</' . $tag;
        $needleLen = strlen($needle);
        $len = strlen($prefix);
        $pos = $afterPos;

        while ($pos < $len) {
            $hit = stripos($prefix, $needle, $pos);
            if ($hit === false) {
                return false;
            }
            $after = $hit + $needleLen;
            $after += strspn($prefix, " \t\n\r\f", $after);
            if ($after < $len && $prefix[$after] === '>') {
                return true;
            }
            $pos = $hit + 2;
        }

        return false;
    }

    private function isOffsetOutsideUnclosedTag(string $prefix, int $prefixLen, int $offset): bool
    {
        if ($offset <= 0) {
            return true;
        }
        $searchFrom = $offset - $prefixLen - 1;
        $prevLt = strrpos($prefix, '<', $searchFrom);
        if ($prevLt === false) {
            return true;
        }
        if ($prevLt + 1 < $offset && $prefix[$prevLt + 1] === '/') {
            $closeGt = strpos($prefix, '>', $prevLt + 2);

            return $closeGt !== false && $closeGt < $offset;
        }

        $tagName = $this->readOpeningTagName($prefix, $prevLt + 1, $offset);
        if ($tagName !== null) {
            $tagEnd = $this->findOpeningTagClose($prefix, $prevLt + 1 + strlen($tagName), $offset);

            return $tagEnd !== null && $tagEnd < $offset;
        }

        $prevGt = strrpos($prefix, '>', $searchFrom);

        return $prevGt !== false && $prevGt > $prevLt;
    }

    private function shouldInject(ResponseEvent $event): bool
    {
        if (!$this->enabled || !$this->hasTwigConfigured() || !$event->isMainRequest()) {
            return false;
        }

        $request = $event->getRequest();
        if (
            $request->isXmlHttpRequest()
            || $request->headers->has('Turbo-Frame')
            || ($request->headers->has('HX-Request') && !$request->headers->has('HX-Boosted'))
            || $request->getRequestFormat() !== 'html'
        ) {
            return false;
        }

        $route = $request->attributes->get('_route');
        if (is_string($route) && (str_starts_with($route, '_profiler') || str_starts_with($route, '_wdt'))) {
            return false;
        }

        if (!$this->matchesConfiguredPaths(rawurldecode($request->getPathInfo()))) {
            return false;
        }

        $response = $event->getResponse();
        $status = $response->getStatusCode();
        if (
            $response instanceof BinaryFileResponse
            || $response instanceof StreamedResponse
            || $response->isEmpty()
            || $response->isRedirection()
            || $status < 200
            || ($status >= 300 && $status !== Response::HTTP_UNPROCESSABLE_ENTITY)
            || $response->headers->has('Content-Disposition')
            || $response->headers->has('Content-Encoding')
            || $response->headers->has('X-LiveUX-FM-Dialog')
        ) {
            return false;
        }

        $contentType = (string) $response->headers->get('Content-Type', '');
        if ($contentType === '' || !str_contains(strtolower($contentType), 'text/html')) {
            return false;
        }

        if ($this->isSharedCacheableResponse($response) && $this->hasAnyVoterProtectedProfile()) {
            return false;
        }

        return true;
    }

    private function matchesConfiguredPaths(string $pathInfo): bool
    {
        foreach ($this->excludePaths as $pattern) {
            if ($this->matchesPathPattern($pattern, $pathInfo)) {
                return false;
            }
        }

        if ($this->includePaths === []) {
            return true;
        }

        foreach ($this->includePaths as $pattern) {
            if ($this->matchesPathPattern($pattern, $pathInfo)) {
                return true;
            }
        }

        return false;
    }

    private function matchesPathPattern(string $pattern, string $pathInfo): bool
    {
        $trimmed = trim($pattern);
        if ($trimmed === '') {
            return false;
        }

        $escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)#/', '$1\\#', $trimmed) ?? str_replace('#', '\\#', $trimmed);
        $modifiers = (preg_match('//u', $pathInfo) === 1 && preg_match('//u', $escaped) === 1) ? 'u' : '';

        return @preg_match('#' . $escaped . '#' . $modifiers, $pathInfo) === 1;
    }

    private function isSharedCacheableResponse(Response $response): bool
    {
        if (
            $response->headers->has('Surrogate-Control')
            || $response->headers->has('CDN-Cache-Control')
            || $response->headers->has('Cloudflare-CDN-Cache-Control')
        ) {
            return true;
        }

        if (
            $response->headers->hasCacheControlDirective('private')
            || $response->headers->hasCacheControlDirective('no-store')
        ) {
            return false;
        }

        return $response->headers->hasCacheControlDirective('public')
            || $response->headers->hasCacheControlDirective('s-maxage')
            || $response->isCacheable();
    }

    private function hasAnyVoterProtectedProfile(): bool
    {
        if ($this->hasVoterProtectedProfileCache !== null) {
            return $this->hasVoterProtectedProfileCache;
        }

        $configProvider = $this->getConfigProvider();
        if ($configProvider === null) {
            return $this->hasVoterProtectedProfileCache = false;
        }

        foreach ($configProvider->getProfileNames() as $name) {
            try {
                $profile = $configProvider->getProfile($name);
                if ($profile->isVoterEnabled() || ($profile->permissions['view'] ?? true) !== true) {
                    return $this->hasVoterProtectedProfileCache = true;
                }
            } catch (Throwable) {
            }
        }

        return $this->hasVoterProtectedProfileCache = false;
    }

    /**
     * Locates the last top-level `</body>` offset using a strict C-level fast-path (~380× faster on
     * standard HTML documents), falling back to the full O(N) HTML-region masker whenever any
     * trailing content, unclosed raw-text/template/comment/quote, or ambiguous `<body` occurs.
     */
    private function findLastTopLevelBodyCloseOffset(string $html): ?int
    {
        $fastOffset = $this->tryFastTopLevelBodyCloseOffset($html);
        if ($fastOffset !== null) {
            return $fastOffset;
        }

        $masked = $this->maskIgnoredHtmlRegions($html, true);
        if (preg_match('/<body(?=[\t\n\f\r \/>])/i', $masked) !== 1) {
            return null;
        }

        if (preg_match_all('/<\/body[\t\n\f\r ]*>/i', $masked, $matches, PREG_OFFSET_CAPTURE) === 0 || $matches[0] === []) {
            return null;
        }

        $last = $matches[0][count($matches[0]) - 1];

        return (int) $last[1];
    }

    private function tryFastTopLevelBodyCloseOffset(string $html): ?int
    {
        $lastClose = strripos($html, '</body');
        if ($lastClose === false || $lastClose < 6) {
            return null;
        }

        $tail = substr($html, $lastClose);
        if (strlen($tail) > 128 || preg_match('/^<\/body[\t\n\f\r ]*>[\t\n\f\r ]*(?:<\/html[\t\n\f\r ]*>[\t\n\f\r ]*)?$/i', $tail) !== 1) {
            return null;
        }

        $prefix = substr($html, 0, $lastClose);
        if (!$this->isPrefixSafeForFastBodyClose($prefix)) {
            return null;
        }

        if (preg_match('/<body(?=[\t\n\f\r \/>])/i', $prefix, $bodyMatch, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        $bodyTagClose = $this->findOpeningTagClose($prefix, $bodyMatch[0][1] + 5, $lastClose);
        if ($bodyTagClose === null) {
            return null;
        }

        $headMasked = $this->maskIgnoredHtmlRegions(substr($prefix, 0, $bodyTagClose + 1), true);
        if (preg_match('/<body(?=[\t\n\f\r \/>])/i', $headMasked) !== 1) {
            return null;
        }

        return $lastClose;
    }

    private function isPrefixSafeForFastBodyClose(string $prefix): bool
    {
        $prefixLen = strlen($prefix);
        if ($prefixLen === 0 || strrpos($prefix, '<') === false || !$this->isOffsetOutsideUnclosedTag($prefix, $prefixLen, $prefixLen)) {
            return false;
        }

        if (!$this->isPrefixSafeFromIgnoredContainers($prefix)) {
            return false;
        }

        return $this->hasNoUnclosedTagQuoteAtEnd($prefix, $prefixLen, '"')
            && $this->hasNoUnclosedTagQuoteAtEnd($prefix, $prefixLen, "'");
    }

    /**
     * Proves the final quote of type `$quote` in `$prefix` is not the opener of an unclosed
     * tag attribute swallowing `</body></html>` at EOF.
     */
    private function hasNoUnclosedTagQuoteAtEnd(string $prefix, int $prefixLen, string $quote): bool
    {
        $lastQuote = strrpos($prefix, $quote);
        if ($lastQuote === false || $lastQuote === 0) {
            return true;
        }

        $tagStart = strrpos($prefix, '<', $lastQuote - $prefixLen - 1);
        if ($tagStart === false) {
            return true;
        }

        if (!$this->isOffsetOutsideUnclosedTag($prefix, $prefixLen, $tagStart)) {
            return false;
        }

        if ($tagStart + 1 < $prefixLen && $prefix[$tagStart + 1] === '/') {
            $closeGt = strpos($prefix, '>', $tagStart + 2);
            if ($closeGt !== false && $closeGt < $lastQuote) {
                return true;
            }
        } elseif ($tagStart + 1 < $prefixLen) {
            $tagName = $this->readOpeningTagName($prefix, $tagStart + 1, $prefixLen);
            if ($tagName !== null) {
                $tagEnd = $this->findOpeningTagClose($prefix, $tagStart + 1 + strlen($tagName), $prefixLen);
                // Because isPrefixSafeFromIgnoredContainers() already verified no quoted attribute contains
                // `<` or `>`, a closed opening tag proves `$lastQuote` is either closed inside that tag
                // (`$tagEnd > $lastQuote`) or plain text content after it (`$tagEnd < $lastQuote`, e.g. `It's`).
                if ($tagEnd !== null) {
                    return true;
                }
            }
        }

        // Inline JS/CSS strings or comparisons like `if (a < b) fn("x")` inside a closed <script> or <style>
        // block before </body> are raw text, not unclosed HTML tag attributes.
        foreach (['script', 'style'] as $rawTag) {
            $openPos = strripos($prefix, '<' . $rawTag, $lastQuote - $prefixLen - 1);
            if ($openPos === false || !$this->isOffsetOutsideUnclosedTag($prefix, $prefixLen, $openPos)) {
                continue;
            }
            $openTagName = $this->readOpeningTagName($prefix, $openPos + 1, $lastQuote);
            if ($openTagName === null || strtolower($openTagName) !== $rawTag) {
                continue;
            }
            $openTagClose = $this->findOpeningTagClose($prefix, $openPos + 1 + strlen($openTagName), $lastQuote);
            if ($openTagClose === null || $openTagClose >= $lastQuote) {
                continue;
            }
            if (
                $this->hasClosedRawTextTagAfter($prefix, $rawTag, $lastQuote + 1)
                && !$this->hasClosedRawTextTagAfter(substr($prefix, 0, $lastQuote), $rawTag, $openTagClose + 1)
            ) {
                return true;
            }
        }

        return false;
    }

    private const array RAW_TEXT_AND_RCDATA_TAGS = [
        'script' => true,
        'style' => true,
        'textarea' => true,
        'title' => true,
        'iframe' => true,
        'xmp' => true,
        'noembed' => true,
        'noframes' => true,
        'noscript' => true,
    ];

    private function maskIgnoredHtmlRegions(string $html, bool $maskAttributeValues = false): string
    {
        $len = strlen($html);
        $hash = $len . ':' . hash('xxh128', $html);
        if ($this->lastMaskedHtmlHash === $hash) {
            if (!$maskAttributeValues && $this->lastMaskedHtmlRaw !== null) {
                return $this->lastMaskedHtmlRaw;
            }
            if ($maskAttributeValues && $this->lastMaskedHtmlAttrs !== null) {
                return $this->lastMaskedHtmlAttrs;
            }
            if ($maskAttributeValues && $this->lastMaskedHtmlRaw !== null) {
                $html = $this->lastMaskedHtmlRaw;
            }
        } else {
            $this->lastMaskedHtmlHash = $hash;
            $this->lastMaskedHtmlRaw = null;
            $this->lastMaskedHtmlAttrs = null;
        }
        $chunks = [];
        $copyFrom = 0;
        $cursor = 0;
        /** @var list<string> $modeStack */
        $modeStack = [];
        $nextBodyHit = $maskAttributeValues ? stripos($html, 'body', 0) : false;

        while ($cursor < $len) {
            $lt = strpos($html, '<', $cursor);
            if ($lt === false) {
                break;
            }

            $nextCh = $html[$lt + 1] ?? '';
            if ($nextCh === '/') {
                if ($modeStack !== []) {
                    $closeTag = $this->readOpeningTagName($html, $lt + 2, $len);
                    if ($closeTag !== null) {
                        $closeEnd = $this->findOpeningTagClose($html, $lt + 2 + strlen($closeTag), $len);
                        if ($closeEnd !== null) {
                            $this->popModeStack($modeStack, strtolower($closeTag));
                            $cursor = $closeEnd + 1;
                            continue;
                        }
                    }
                }
                $cursor = $lt + 2;
                continue;
            }

            if ($nextCh === '!') {
                if (substr_compare($html, '<!--', $lt, 4) === 0) {
                    $end = strpos($html, '-->', $lt + 4);
                    $next = $end === false ? $len : $end + 3;
                    if ($lt > $copyFrom) {
                        $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                    }
                    $chunks[] = str_repeat(' ', $next - $lt);
                    $cursor = $next;
                    $copyFrom = $next;
                    continue;
                }

                if (substr_compare($html, '<![CDATA[', $lt, 9, true) === 0) {
                    $end = strpos($html, ']]>', $lt + 9);
                    $next = $end === false ? $len : $end + 3;
                    if ($lt > $copyFrom) {
                        $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                    }
                    $chunks[] = str_repeat(' ', $next - $lt);
                    $cursor = $next;
                    $copyFrom = $next;
                    continue;
                }

                $cursor = $lt + 2;
                continue;
            }

            if (!ctype_alpha($nextCh)) {
                $cursor = $lt + 1;
                continue;
            }

            $tagName = $this->readOpeningTagName($html, $lt + 1, $len);
            if ($tagName === null) {
                $cursor = $lt + 1;
                continue;
            }

            $tagEnd = $this->findOpeningTagClose($html, $lt + 1 + strlen($tagName), $len);
            if ($tagEnd === null) {
                if ($lt > $copyFrom) {
                    $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                }
                $chunks[] = str_repeat(' ', $len - $lt);
                $copyFrom = $len;
                break;
            }

            $lowerTag = strtolower($tagName);
            $isSelfClosing = $this->isTagSelfClosing($html, $lt + 1 + strlen($tagName), $tagEnd);
            $inForeign = $this->isForeignMode($modeStack);
            if ($lowerTag === 'script' || $lowerTag === 'style' || isset(self::RAW_TEXT_AND_RCDATA_TAGS[$lowerTag])) {
                if (!($inForeign && $isSelfClosing)) {
                    $blockEnd = $this->findRawTextElementEnd($html, $tagEnd + 1, $len, $lowerTag);
                    if ($lt > $copyFrom) {
                        $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                    }
                    $chunks[] = str_repeat(' ', $blockEnd - $lt);
                    $cursor = $blockEnd;
                    $copyFrom = $blockEnd;
                    continue;
                }
            } elseif ($lowerTag === 'template' && !($inForeign && $isSelfClosing)) {
                $blockEnd = $this->findNestedTemplateEnd($html, $tagEnd + 1, $len);
                if ($lt > $copyFrom) {
                    $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                }
                $chunks[] = str_repeat(' ', $blockEnd - $lt);
                $cursor = $blockEnd;
                $copyFrom = $blockEnd;
                continue;
            } else {
                $this->pushModeStack($modeStack, $lowerTag, $isSelfClosing, $html, $lt + 1 + strlen($tagName), $tagEnd);
            }

            if ($maskAttributeValues && $nextBodyHit !== false) {
                if ($nextBodyHit < $lt) {
                    $nextBodyHit = stripos($html, 'body', $lt);
                }
                if ($nextBodyHit !== false && $nextBodyHit < $tagEnd) {
                    $rawTag = substr($html, $lt, $tagEnd - $lt + 1);
                    $maskedTag = $this->maskQuotedAttributeValuesInTag($rawTag);
                    if ($maskedTag !== $rawTag) {
                        if ($lt > $copyFrom) {
                            $chunks[] = substr($html, $copyFrom, $lt - $copyFrom);
                        }
                        $chunks[] = $maskedTag;
                        $copyFrom = $tagEnd + 1;
                    }
                }
            }

            $cursor = $tagEnd + 1;
        }

        if ($chunks === []) {
            $result = $html;
        } else {
            if ($copyFrom < $len) {
                $chunks[] = substr($html, $copyFrom);
            }
            $result = implode('', $chunks);
        }

        if ($maskAttributeValues) {
            $this->lastMaskedHtmlAttrs = $result;
        } else {
            $this->lastMaskedHtmlRaw = $result;
        }

        return $result;
    }

    private function maskQuotedAttributeValuesInTag(string $rawTag): string
    {
        $len = strlen($rawTag);
        $i = strcspn($rawTag, '"\'', 0);
        if ($i >= $len) {
            return $rawTag;
        }

        $chunks = [];
        $copyFrom = 0;
        while ($i < $len) {
            $quote = $rawTag[$i];
            $close = strpos($rawTag, $quote, $i + 1);
            $valStart = $i + 1;
            $valEnd = $close === false ? $len : $close;
            if ($valEnd > $valStart) {
                $chunks[] = substr($rawTag, $copyFrom, $valStart - $copyFrom);
                $chunks[] = str_repeat(' ', $valEnd - $valStart);
                $copyFrom = $valEnd;
            }
            if ($close === false) {
                break;
            }
            $i = $close + 1;
            $i += strcspn($rawTag, '"\'', $i);
        }

        if ($chunks === []) {
            return $rawTag;
        }

        if ($copyFrom < $len) {
            $chunks[] = substr($rawTag, $copyFrom);
        }

        return implode('', $chunks);
    }

    private function readOpeningTagName(string $html, int $start, int $len): ?string
    {
        if ($start >= $len || !ctype_alpha($html[$start])) {
            return null;
        }

        $span = strspn($html, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-:', $start + 1);
        $i = $start + 1 + $span;

        if ($i < $len && strspn($html, " \t\n\r\f/>", $i, 1) !== 1) {
            return null;
        }

        return substr($html, $start, $i - $start);
    }

    private function findOpeningTagClose(string $html, int $start, int $len): ?int
    {
        $i = $start;
        while ($i < $len) {
            $i += strcspn($html, '"\'>', $i);
            if ($i >= $len) {
                return null;
            }

            $ch = $html[$i];
            if ($ch === '>') {
                return $i;
            }

            $closeQuote = strpos($html, $ch, $i + 1);
            if ($closeQuote === false) {
                return null;
            }

            $i = $closeQuote + 1;
        }

        return null;
    }

    private function findRawTextElementEnd(string $html, int $start, int $len, string $lowerTag): int
    {
        $needle = '</' . $lowerTag;
        $needleLen = strlen($needle);
        $pos = $start;

        while ($pos < $len) {
            $hit = stripos($html, $needle, $pos);
            if ($hit === false) {
                return $len;
            }
            $after = $hit + $needleLen;
            while ($after < $len && in_array($html[$after], [' ', "\t", "\n", "\r", "\f"], true)) {
                ++$after;
            }
            if ($after < $len && $html[$after] === '>') {
                return $after + 1;
            }
            $pos = $hit + 2;
        }

        return $len;
    }

    private function findNestedTemplateEnd(string $html, int $start, int $len): int
    {
        $depth = 1;
        $pos = $start;

        /** @var list<string> $modeStack */
        $modeStack = [];
        while ($pos < $len && $depth > 0) {
            $lt = strpos($html, '<', $pos);
            if ($lt === false) {
                return $len;
            }

            if (substr_compare($html, '<!--', $lt, 4) === 0) {
                $end = strpos($html, '-->', $lt + 4);
                $pos = $end === false ? $len : $end + 3;
                continue;
            }

            if (substr_compare($html, '<![CDATA[', $lt, 9, true) === 0) {
                $end = strpos($html, ']]>', $lt + 9);
                $pos = $end === false ? $len : $end + 3;
                continue;
            }

            if (($html[$lt + 1] ?? '') === '/') {
                $closeTag = $this->readOpeningTagName($html, $lt + 2, $len);
                if ($closeTag !== null) {
                    $closeEnd = $this->findOpeningTagClose($html, $lt + 2 + strlen($closeTag), $len);
                    if ($closeEnd !== null) {
                        $lowerClose = strtolower($closeTag);
                        if ($lowerClose === 'template' && !$this->isForeignMode($modeStack)) {
                            --$depth;
                            $pos = $closeEnd + 1;
                            continue;
                        }
                        $this->popModeStack($modeStack, $lowerClose);
                        $pos = $closeEnd + 1;
                        continue;
                    }
                }
                $pos = $lt + 2;
                continue;
            }

            $tagName = $this->readOpeningTagName($html, $lt + 1, $len);
            if ($tagName !== null) {
                $tagEnd = $this->findOpeningTagClose($html, $lt + 1 + strlen($tagName), $len);
                if ($tagEnd === null) {
                    return $len;
                }
                $lowerTag = strtolower($tagName);
                $isSelfClosing = $this->isTagSelfClosing($html, $lt + 1 + strlen($tagName), $tagEnd);
                $inForeign = $this->isForeignMode($modeStack);
                if ($lowerTag === 'template' && !($inForeign && $isSelfClosing)) {
                    if ($inForeign) {
                        $modeStack[] = 'foreign:template';
                    } else {
                        ++$depth;
                    }
                    $pos = $tagEnd + 1;
                    continue;
                }
                if (($lowerTag === 'script' || $lowerTag === 'style' || isset(self::RAW_TEXT_AND_RCDATA_TAGS[$lowerTag])) && !($inForeign && $isSelfClosing)) {
                    $pos = $this->findRawTextElementEnd($html, $tagEnd + 1, $len, $lowerTag);
                    continue;
                }
                $this->pushModeStack($modeStack, $lowerTag, $isSelfClosing, $html, $lt + 1 + strlen($tagName), $tagEnd);
                $pos = $tagEnd + 1;
                continue;
            }

            $pos = $lt + 1;
        }

        return $pos;
    }

    /**
     * @param list<string> $modeStack
     */
    private function isForeignMode(array $modeStack): bool
    {
        if ($modeStack === []) {
            return false;
        }

        return str_starts_with($modeStack[array_key_last($modeStack)], 'foreign:');
    }

    /**
     * @param list<string> $modeStack
     */
    private function pushModeStack(array &$modeStack, string $lowerTag, bool $isSelfClosing, string $html = '', int $attrsStart = 0, int $tagEnd = 0): void
    {
        if ($isSelfClosing) {
            return;
        }
        if ($lowerTag === 'svg' || $lowerTag === 'math') {
            $modeStack[] = 'foreign:' . $lowerTag;

            return;
        }
        if ($modeStack === []) {
            return;
        }
        $top = $modeStack[array_key_last($modeStack)];
        if ($top === 'foreign:svg' && ($lowerTag === 'foreignobject' || $lowerTag === 'desc' || $lowerTag === 'title')) {
            $modeStack[] = 'html:' . $lowerTag;

            return;
        }
        if ($top === 'foreign:math') {
            if (in_array($lowerTag, ['mi', 'mo', 'mn', 'ms', 'mtext'], true)) {
                $modeStack[] = 'html:' . $lowerTag;
            } elseif ($lowerTag === 'annotation-xml' && $tagEnd > $attrsStart) {
                $rawAttrs = substr($html, $attrsStart, $tagEnd - $attrsStart);
                if (preg_match('/\bencoding\s*=\s*(?:"\s*(?:text\/html|application\/xhtml\+xml)\s*"|\'\s*(?:text\/html|application\/xhtml\+xml)\s*\'|(?:text\/html|application\/xhtml\+xml)(?=[\s\/>]|$))/i', $rawAttrs) === 1) {
                    $modeStack[] = 'html:annotation-xml';
                }
            }
        }
    }

    /**
     * @param list<string> $modeStack
     */
    private function popModeStack(array &$modeStack, string $lowerCloseTag): void
    {
        for ($i = count($modeStack) - 1; $i >= 0; --$i) {
            $entry = $modeStack[$i];
            $colonPos = strpos($entry, ':');
            $name = $colonPos !== false ? substr($entry, $colonPos + 1) : $entry;
            if ($name === $lowerCloseTag) {
                $modeStack = array_slice($modeStack, 0, $i);

                return;
            }
        }
    }

    private function isTagSelfClosing(string $html, int $attrsStart, int $tagEnd): bool
    {
        if ($tagEnd <= $attrsStart || $html[$tagEnd - 1] !== '/') {
            return false;
        }
        $slashPos = $tagEnd - 1;
        $state = 'before_attr';
        $quote = '';
        for ($i = $attrsStart; $i < $slashPos; ++$i) {
            $ch = $html[$i];
            $isWs = $ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\f";
            if ($state === 'quoted') {
                if ($ch === $quote) {
                    $state = 'after_quoted';
                }
                continue;
            }
            if ($state === 'after_quoted' || $state === 'before_attr') {
                if ($isWs || $ch === '/') {
                    $state = 'before_attr';
                } elseif ($ch !== '=') {
                    $state = 'attr_name';
                }
                continue;
            }
            if ($state === 'attr_name') {
                if ($isWs) {
                    $state = 'after_attr_name';
                } elseif ($ch === '=') {
                    $state = 'before_attr_val';
                } elseif ($ch === '/') {
                    $state = 'before_attr';
                }
                continue;
            }
            if ($state === 'after_attr_name') {
                if ($ch === '=') {
                    $state = 'before_attr_val';
                } elseif ($isWs || $ch === '/') {
                    $state = 'before_attr';
                } else {
                    $state = 'attr_name';
                }
                continue;
            }
            if ($state === 'before_attr_val') {
                if ($isWs) {
                    continue;
                }
                if ($ch === '"' || $ch === "'") {
                    $quote = $ch;
                    $state = 'quoted';
                } else {
                    $state = 'unquoted_val';
                }
                continue;
            }
            if ($isWs) {
                $state = 'before_attr';
            }
        }

        return $state !== 'quoted' && $state !== 'unquoted_val' && $state !== 'before_attr_val';
    }

    private function resolveProfileName(): ?string
    {
        $configProvider = $this->getConfigProvider();
        if ($configProvider === null) {
            return $this->defaultProfile;
        }

        if ($configProvider->hasProfile($this->defaultProfile)) {
            return $this->defaultProfile;
        }

        $names = $configProvider->getProfileNames();

        return $names[0] ?? null;
    }

    private function renderDialogHost(Request $request, string $profileName, bool $passive = false): ?string
    {
        $twig = $this->getTwig();
        if ($twig === null) {
            return null;
        }

        $locale = $request->getLocale();
        $zIndex = $this->defaultZIndex;
        $configProvider = $this->getConfigProvider();
        if ($configProvider !== null && $configProvider->hasProfile($profileName)) {
            try {
                $profile = $configProvider->getProfile($profileName);
                if (is_string($profile->locale) && trim($profile->locale) !== '') {
                    $locale = trim($profile->locale);
                }
                if (is_int($profile->ui['z_index'] ?? null)) {
                    $zIndex = $profile->ui['z_index'];
                }
            } catch (Throwable) {
                // Keep defaults on profile hydration error.
            }
        }

        $cacheKey = $request->getBaseUrl() . '|' . $request->getLocale() . '|' . $profileName . '|' . $locale . '|' . $zIndex . '|' . ($passive ? '1' : '0');
        $isDefaultOrigin = $request->getScheme() === 'http' && $request->getHost() === 'localhost' && $request->getPort() === 80;
        if (!$isDefaultOrigin) {
            $cacheKey .= '|' . $request->getSchemeAndHttpHost();
        }
        if (isset($this->renderedHostCache[$cacheKey])) {
            return $this->renderedHostCache[$cacheKey];
        }

        $context = [
            'profile' => $profileName,
            'locale' => $locale,
            'passive' => $passive,
        ];
        if ($zIndex !== 1050) {
            $context['zIndex'] = $zIndex;
        }
        $translator = $this->getMessageTranslator();
        if ($translator !== null) {
            $labels = $translator->transMany([
                'errors.load_fm',
                'actions.close',
                'preview.loading',
                'title',
            ], $locale);
            $context['errorMessage'] = $labels['errors.load_fm'] ?? 'Failed to load File Manager.';
            $context['closeLabel'] = $labels['actions.close'] ?? 'Close';
            $context['loadingLabel'] = $labels['preview.loading'] ?? 'Loading preview…';
            $context['dialogTitle'] = $labels['title'] ?? 'File Manager';
        }

        try {
            $rendered = $twig->render('@LiveUXFileManager/components/DialogHost.html.twig', $context);
            if (count($this->renderedHostCache) >= 32) {
                $this->renderedHostCache = [];
            }

            return $this->renderedHostCache[$cacheKey] = $rendered;
        } catch (Throwable) {
            return null;
        }
    }

    private function hasTwigConfigured(): bool
    {
        return $this->twig !== null || ($this->lazyServices !== null && $this->lazyServices->has('twig'));
    }

    private function getTwig(): ?Environment
    {
        if ($this->twig !== null) {
            return $this->twig;
        }
        if ($this->twigResolved) {
            return $this->resolvedTwig;
        }
        $this->twigResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('twig')) {
            $svc = $this->lazyServices->get('twig');
            $this->resolvedTwig = $svc instanceof Environment ? $svc : null;
        }

        return $this->resolvedTwig;
    }

    private function getConfigProvider(): ?ConfigProviderInterface
    {
        if ($this->configProvider !== null) {
            return $this->configProvider;
        }
        if ($this->configProviderResolved) {
            return $this->resolvedConfigProvider;
        }
        $this->configProviderResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('configProvider')) {
            $svc = $this->lazyServices->get('configProvider');
            $this->resolvedConfigProvider = $svc instanceof ConfigProviderInterface ? $svc : null;
        }

        return $this->resolvedConfigProvider;
    }

    private function getAuthorizer(): FileManagerAuthorizer
    {
        if ($this->resolvedAuthorizer !== null) {
            return $this->resolvedAuthorizer;
        }

        if ($this->authChecker === null && $this->lazyServices !== null && $this->lazyServices->has('authorizer')) {
            $svc = $this->lazyServices->get('authorizer');
            if ($svc instanceof FileManagerAuthorizer) {
                return $this->resolvedAuthorizer = $svc;
            }
        }

        $checker = $this->authChecker;
        if ($checker === null && $this->lazyServices !== null && $this->lazyServices->has('authChecker')) {
            $svc = $this->lazyServices->get('authChecker');
            $checker = $svc instanceof AuthorizationCheckerInterface ? $svc : null;
        }

        return $this->resolvedAuthorizer = new FileManagerAuthorizer($checker);
    }

    private function getMessageTranslator(): ?MessageTranslator
    {
        if ($this->messageTranslatorResolved) {
            return $this->resolvedMessageTranslator;
        }
        $this->messageTranslatorResolved = true;
        if ($this->lazyServices !== null && $this->lazyServices->has('messageTranslator')) {
            $svc = $this->lazyServices->get('messageTranslator');
            $this->resolvedMessageTranslator = $svc instanceof MessageTranslator ? $svc : null;
        }

        return $this->resolvedMessageTranslator;
    }
}
