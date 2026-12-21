<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class Sweep147HardeningTest extends TestCase
{
    public function testCloudErrorClassifierEscapedQuotedUnclosedAndTripleEncoded(): void
    {
        $classifier = new CloudErrorClassifier();

        $escapedTwoVars = 'foo=\\"hello\\" password=\\"s3cr3t99\\"';
        $cleanTwoVars = $classifier->sanitizeDiagnosticText($escapedTwoVars);
        self::assertStringNotContainsString('s3cr3t99', $cleanTwoVars);

        $escapedNested = 'msg=\\"https://example.com?token=nested_tok_55\\"';
        $cleanNested = $classifier->sanitizeDiagnosticText($escapedNested);
        self::assertStringNotContainsString('nested_tok_55', $cleanNested);

        $unclosedAuth = 'Authorization: "eyJhbGciOiJIUzI1NiJ9.trunc';
        $cleanUnclosed = $classifier->sanitizeDiagnosticText($unclosedAuth);
        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $cleanUnclosed);

        $unclosedToken = 'token="cut_off_secret_val';
        $cleanUnclosedTok = $classifier->sanitizeDiagnosticText($unclosedToken);
        self::assertStringNotContainsString('cut_off_secret_val', $cleanUnclosedTok);

        $tripleEncoded = 'next=https%25253A%25252F%25252Fex.io%25253FX-Amz-Signature%25253Dtriplesecret88%252526ok%25253D1';
        $cleanTriple = $classifier->sanitizeDiagnosticText($tripleEncoded);
        self::assertStringNotContainsString('triplesecret88', $cleanTriple);
        self::assertStringContainsString('ok%25253D1', $cleanTriple);
    }

    public function testAutoInjectDialogHostTemplateNestedSvgAnnotationXmlAndBoolAttrSelfClose(): void
    {
        $subscriber = new AutoInjectDialogHostSubscriber();
        $mask = new ReflectionMethod(AutoInjectDialogHostSubscriber::class, 'maskIgnoredHtmlRegions');

        $nestedSvgTpl = '<template><svg><template></template></svg></template></body>';
        $masked1 = (string) $mask->invoke($subscriber, $nestedSvgTpl, true);
        self::assertStringEndsWith('</body>', $masked1);

        $mathNonHtml = '<math><annotation-xml><script/><span>ok</span></annotation-xml></math></body>';
        $masked2 = (string) $mask->invoke($subscriber, $mathNonHtml, true);
        self::assertStringContainsString('<span>ok</span>', $masked2);
        self::assertStringEndsWith('</body>', $masked2);

        $mathHtml = '<math><annotation-xml encoding="text/html"><script/>const s = "</body>";</script></annotation-xml></math></body>';
        $masked3 = (string) $mask->invoke($subscriber, $mathHtml, true);
        self::assertSame(1, substr_count(strtolower($masked3), '</body>'));
        self::assertStringEndsWith('</body>', $masked3);

        $boolAttrSelfClose = '<svg><svg data-icon/></svg></body>';
        $masked4 = (string) $mask->invoke($subscriber, $boolAttrSelfClose, true);
        self::assertStringEndsWith('</body>', $masked4);
    }

    public function testPathNormalizerBlocksNfkcFullwidthIllegalOsChars(): void
    {
        $normalizer = new PathNormalizer();

        $this->expectException(InvalidPathException::class);
        $normalizer->normalize("report\u{FF1A}txt");
    }

    public function testSweep147BackendSourceGuards(): void
    {
        $root = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR;

        $dbal = (string) file_get_contents($root . 'Bridge/Doctrine/DoctrineDbalMetadataStorage.php');
        self::assertStringContainsString("public function evict(string \$canonicalKey): void\n    {\n        \$nfc = \\LiveUX\\FileManagerBundle\\Util\\UnicodeHelper::toNfc(\$canonicalKey);\n        unset(\$this->itemCache[\$canonicalKey], \$this->itemCache[\$nfc]);\n        \$this->memoryCache = null;\n    }", $dbal);

        $trash = (string) file_get_contents($root . 'Service/TrashManager.php');
        self::assertSame(2, substr_count($trash, '$this->rollbackBatchTrashCopies('));

        $presign = (string) file_get_contents($root . 'Service/PresignedUploadService.php');
        self::assertStringContainsString('$skipSequentialFallback = true;', $presign);
        self::assertStringContainsString('for ($i = 1; $i <= 16; ++$i)', $presign);

        $guard = (string) file_get_contents($root . 'Security/FileSecurityGuard.php');
        self::assertStringContainsString("preg_match('/[:<>\"|?*]/', UnicodeHelper::toNfkc(\$rawBase)) === 1", $guard);

        $dup = (string) file_get_contents($root . 'Service/DuplicateDetector.php');
        self::assertSame(2, substr_count($dup, "strtolower(\$volume->driver) !== 'awss3'"));
    }
}
