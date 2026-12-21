<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;

final class Sweep144HardeningTest extends TestCase
{
    public function testCloudErrorClassifierRedactsNestedSecretsBearerQuotesXmlAttrsAndExemptsNextContinuationToken(): void
    {
        $classifier = new CloudErrorClassifier(null, true);

        $nested = $classifier->sanitizeDiagnosticText(
            'url=https://example.com?X-Amz-Signature=SIG99&foo=bar msg: "password: SECRET1" {"url":"https://x?token=TOK88"}',
        );
        self::assertStringNotContainsString('SIG99', $nested);
        self::assertStringNotContainsString('SECRET1', $nested);
        self::assertStringNotContainsString('TOK88', $nested);

        $extended = $classifier->sanitizeDiagnosticText(
            'Bearer token="abc def" <Signature attr="a&amp;b">XMLSEC77</Signature> userpwd=UP99 <Password>PW55</Password>',
        );
        self::assertStringNotContainsString('abc def', $extended);
        self::assertStringNotContainsString('XMLSEC77', $extended);
        self::assertStringNotContainsString('UP99', $extended);
        self::assertStringNotContainsString('PW55', $extended);

        self::assertSame(
            'next_continuation_token: cursor123',
            $classifier->sanitizeDiagnosticText('next_continuation_token: cursor123'),
        );
    }

    public function testSweep144BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $editor = (string) file_get_contents($root . 'Controller/ImageEditorController.php');
        self::assertStringContainsString("return 'busy';", $editor);
        self::assertStringContainsString("if (\$overwriteStatus === 'busy')", $editor);

        $zip = (string) file_get_contents($root . 'Service/ZipArchiveService.php');
        self::assertStringContainsString("return 'busy';", $zip);
        self::assertStringContainsString("if (\$status === 'busy')", $zip);

        $cache = (string) file_get_contents($root . 'Service/DirectoryCacheManager.php');
        self::assertStringContainsString('return $this->resolvedTagAwareCache->save($item);', $cache);
        self::assertStringContainsString('return $this->cachePool->save($item);', $cache);

        $dup = (string) file_get_contents($root . 'Service/DuplicateDetector.php');
        self::assertStringContainsString('$this->cacheManager->put($profile, $canonicalKey, $fresh, $volume->cacheTtl, $volumeScope, null, $writeToken);', $dup);

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertStringContainsString('foreach (array_keys($protectedOrigPaths + $ambiguousRetainedPaths) as $retainedPath)', $trash);
        self::assertStringContainsString('} catch (Throwable $batchDelErr) {', $trash);

        $ops = (string) file_get_contents($root . 'Service/FileOperationsService.php');
        self::assertStringContainsString("if (\$sourceState !== 'gone') {", $ops);
        self::assertStringContainsString('$this->quotaChecker->withQuotaLock($profile, $volume->name, $executeRename, true, $parentDir, $volume);', $ops);

        $pass = (string) file_get_contents($root . 'DependencyInjection/Compiler/DetectExternalVotersPass.php');
        self::assertStringContainsString("if (!\$container->hasParameter('liveux_file_manager.profiles')) {", $pass);

        $pickerType = (string) file_get_contents($root . 'Form/FileManagerPickerType.php');
        self::assertStringContainsString('$candidatesQ = self::decodeUrlCandidates($spaceNormalizedQPath);', $pickerType);
        self::assertStringContainsString('foreach ($candidatesQ as $candidateQPath)', $pickerType);

        $sub = (string) file_get_contents($root . 'EventListener/AutoInjectDialogHostSubscriber.php');
        self::assertStringContainsString("'noscript' => true,", $sub);
        self::assertStringContainsString('noframes|noscript|template', $sub);

        $thumb = (string) file_get_contents($root . 'Thumbnail/ThumbnailManager.php');
        self::assertStringContainsString("return ['files' => \$files, 'bytes' => \$bytes];", $thumb);
    }
}
