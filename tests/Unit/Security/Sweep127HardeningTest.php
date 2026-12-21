<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final class Sweep127HardeningTest extends TestCase
{
    public function testHandleUploadRejectsInvalidChunkBoundsAndMismatchedSessionMetadata(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep127_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $manager = $this->createUploadManager($workDir, 'overwrite', 'warn', false);
            $profile = $this->createConfigProvider($workDir, 'overwrite', 'warn', false)->getProfile('default');

            $tmp1 = $this->createTempUploadedFile($workDir, 'part0.txt', 'hello ');
            try {
                $manager->handleUpload($profile, $tmp1, '', null, 'sess-12345678', 0, 0, 'demo.txt');
                self::fail('Expected UploadValidationException for totalChunks=0.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.invalid_chunk_index', $e->getTranslationKey());
            }

            $tmp2 = $this->createTempUploadedFile($workDir, 'part1.txt', 'hello ');
            try {
                $manager->handleUpload($profile, $tmp2, '', null, 'sess-12345678', 1, 1, 'demo.txt');
                self::fail('Expected UploadValidationException for chunkIndex>=totalChunks.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.invalid_chunk_index', $e->getTranslationKey());
            }

            $sessionId = 'sess_mismatch_' . bin2hex(random_bytes(4));
            $chunk0 = $this->createTempUploadedFile($workDir, 'chunk0.bin', 'AAAA');
            $res = $manager->handleUpload($profile, $chunk0, '', null, $sessionId, 0, 3, 'alpha.txt');
            self::assertFalse($res['completed']);

            $chunk1BadTotal = $this->createTempUploadedFile($workDir, 'chunk1_bad_total.bin', 'BBBB');
            try {
                $manager->handleUpload($profile, $chunk1BadTotal, '', null, $sessionId, 1, 2, 'alpha.txt');
                self::fail('Expected UploadValidationException for totalChunks mismatch.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.invalid_chunk_index', $e->getTranslationKey());
            }

            $chunk1BadName = $this->createTempUploadedFile($workDir, 'chunk1_bad_name.bin', 'BBBB');
            try {
                $manager->handleUpload($profile, $chunk1BadName, '', null, $sessionId, 1, 3, 'beta.txt');
                self::fail('Expected UploadValidationException for mid-session clientName mismatch.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.invalid_upload_id', $e->getTranslationKey());
            }
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    public function testDuplicateAndOverwritePoliciesInteractConsistently(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep127_dup_' . bin2hex(random_bytes(6));
        $srcDir = $workDir . '_src';
        mkdir($workDir, 0770, true);
        mkdir($srcDir, 0770, true);
        try {
            // 1) overwrite + reject: replacing the same file succeeds; uploading same bytes under a new name rejects.
            $providerReject = $this->createConfigProvider($workDir, 'overwrite', 'reject', true);
            $profileReject = $providerReject->getProfile('default');
            $managerReject = $this->createUploadManager($workDir, 'overwrite', 'reject', true, $providerReject);

            $first = $this->createTempUploadedFile($srcDir, 'first.txt', 'identical-payload-127');
            $res1 = $managerReject->handleUpload($profileReject, $first, '', null, null, 0, 1, 'same.txt');
            self::assertTrue($res1['completed']);

            $overwriteSame = $this->createTempUploadedFile($srcDir, 'overwrite.txt', 'identical-payload-127');
            $res2 = $managerReject->handleUpload($profileReject, $overwriteSame, '', null, null, 0, 1, 'same.txt');
            self::assertTrue($res2['completed']);
            self::assertTrue($res2['overwritten'] ?? false);

            $diffName = $this->createTempUploadedFile($srcDir, 'diff.txt', 'identical-payload-127');
            try {
                $managerReject->handleUpload($profileReject, $diffName, '', null, null, 0, 1, 'copy.txt');
                self::fail('Expected UploadValidationException for genuine duplicate under another name.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.duplicate_file_detected', $e->getTranslationKey());
            }

            // 2) reject + reuse: existing target path must trigger upload_file_exists instead of bypassing via reuse.
            $providerReuse = $this->createConfigProvider($workDir, 'reject', 'reuse', true);
            $profileReuse = $providerReuse->getProfile('default');
            $managerReuse = $this->createUploadManager($workDir, 'reject', 'reuse', true, $providerReuse);

            $reuseAttempt = $this->createTempUploadedFile($srcDir, 'reuse.txt', 'identical-payload-127');
            try {
                $managerReuse->handleUpload($profileReuse, $reuseAttempt, '', null, null, 0, 1, 'same.txt');
                self::fail('Expected UploadValidationException for overwrite_policy=reject before duplicate reuse.');
            } catch (UploadValidationException $e) {
                self::assertSame('errors.upload_file_exists', $e->getTranslationKey());
            }

            // 3) overwrite + warn: self-overwrite must not emit self-referential duplicateOf.
            $providerWarn = $this->createConfigProvider($workDir, 'overwrite', 'warn', true);
            $profileWarn = $providerWarn->getProfile('default');
            $managerWarn = $this->createUploadManager($workDir, 'overwrite', 'warn', true, $providerWarn);

            $warnOverwrite = $this->createTempUploadedFile($srcDir, 'warn.txt', 'identical-payload-127');
            $resWarn = $managerWarn->handleUpload($profileWarn, $warnOverwrite, '', null, null, 0, 1, 'same.txt');
            self::assertTrue($resWarn['completed']);
            self::assertArrayNotHasKey('duplicateOf', $resWarn);
        } finally {
            $this->removeDirectory($workDir);
            $this->removeDirectory($srcDir);
        }
    }

    public function testApiControllerStrictInputHelpers(): void
    {
        $workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fm_sweep127_api_' . bin2hex(random_bytes(6));
        mkdir($workDir, 0770, true);
        try {
            $provider = $this->createConfigProvider($workDir, 'overwrite', 'warn', false);
            $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()), new DynamicPathResolver());
            $controller = new ApiController($provider, $registry);

            $ttlMethod = new ReflectionMethod($controller, 'parseOptionalTtl');
            self::assertSame(1, $ttlMethod->invoke($controller, ['ttl' => '0000000000000000001']));
            self::assertSame(0, $ttlMethod->invoke($controller, ['ttl' => '0000']));
            self::assertNull($ttlMethod->invoke($controller, ['ttl' => '']));
            self::assertNull($ttlMethod->invoke($controller, ['ttl' => null]));
            self::assertSame(PHP_INT_MAX, $ttlMethod->invoke($controller, ['ttl' => str_repeat('9', 20)]));

            foreach (['abc', '-1', '12.5', [], 1.5, true] as $badTtl) {
                $this->assertInvalidJson(fn () => $ttlMethod->invoke($controller, ['ttl' => $badTtl]));
            }

            $boolMethod = new ReflectionMethod($controller, 'strictBool');
            self::assertTrue($boolMethod->invoke($controller, ['flag' => '1'], 'flag', false));
            self::assertFalse($boolMethod->invoke($controller, ['flag' => '0'], 'flag', true));
            self::assertFalse($boolMethod->invoke($controller, ['flag' => null], 'flag', false));
            foreach ([[], 'maybe', 2, 1.5] as $badBool) {
                $this->assertInvalidJson(fn () => $boolMethod->invoke($controller, ['flag' => $badBool], 'flag', false));
            }

            $patternMethod = new ReflectionMethod($controller, 'parseOptionalPatternString');
            self::assertSame('#ff00aa', $patternMethod->invoke($controller, ['color' => ' #ff00aa '], 'color', '/^#[0-9a-fA-F]{6}$/'));
            self::assertNull($patternMethod->invoke($controller, ['color' => ''], 'color', '/^#[0-9a-fA-F]{6}$/'));
            self::assertNull($patternMethod->invoke($controller, ['color' => null], 'color', '/^#[0-9a-fA-F]{6}$/'));
            foreach (['red', [], 123] as $badColor) {
                $this->assertInvalidJson(fn () => $patternMethod->invoke($controller, ['color' => $badColor], 'color', '/^#[0-9a-fA-F]{6}$/'));
            }

            $optStrMethod = new ReflectionMethod($controller, 'requireOptionalString');
            self::assertSame('', $optStrMethod->invoke($controller, ['alt' => ''], 'alt'));
            self::assertNull($optStrMethod->invoke($controller, ['alt' => null], 'alt'));
            foreach ([[], 42, false] as $badAlt) {
                $this->assertInvalidJson(fn () => $optStrMethod->invoke($controller, ['alt' => $badAlt], 'alt'));
            }

            $tagsMethod = new ReflectionMethod($controller, 'parseMetadataTags');
            self::assertSame(['logo', 'hero'], $tagsMethod->invoke($controller, ['tags' => ['Logo', 'hero']]));
            self::assertSame([], $tagsMethod->invoke($controller, ['tags' => []]));
            self::assertSame([], $tagsMethod->invoke($controller, ['tags' => null]));
            foreach ([123, true, ['ok', 99]] as $badTags) {
                $this->assertInvalidJson(fn () => $tagsMethod->invoke($controller, ['tags' => $badTags]));
            }

            $focalMethod = new ReflectionMethod($controller, 'parseMetadataFocalPoint');
            self::assertSame(['x' => 0.25, 'y' => 0.75], $focalMethod->invoke($controller, ['focalPoint' => ['x' => 0.25, 'y' => 0.75]]));
            self::assertNull($focalMethod->invoke($controller, ['focalPoint' => null]));
            foreach (['0.5,0.5', ['x' => 'bad', 'y' => 0.5], ['x' => 0.5]] as $badFocal) {
                $this->assertInvalidJson(fn () => $focalMethod->invoke($controller, ['focalPoint' => $badFocal]));
            }
        } finally {
            $this->removeDirectory($workDir);
        }
    }

    private function assertInvalidJson(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected FileManagerException with errors.invalid_json.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.invalid_json', $e->getTranslationKey());
        }
    }

    private function createConfigProvider(string $root, string $overwritePolicy, string $duplicatePolicy, bool $dupEnabled): YamlConfigProvider
    {
        return new YamlConfigProvider(
            defaults: [],
            volumes: [
                'default' => [
                    'driver' => 'LocalFileSystem',
                    'path' => $root,
                    'cache_ttl' => 60,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['default'],
                    'upload_allow' => ['text/plain', 'text/*'],
                    'overwrite_policy' => $overwritePolicy,
                    'duplicate_detection' => [
                        'enabled' => $dupEnabled,
                        'policy' => $duplicatePolicy,
                    ],
                ],
            ],
        );
    }

    private function createUploadManager(
        string $root,
        string $overwritePolicy,
        string $duplicatePolicy,
        bool $dupEnabled,
        ?YamlConfigProvider $provider = null,
    ): UploadManager {
        $configProvider = $provider ?? $this->createConfigProvider($root, $overwritePolicy, $duplicatePolicy, $dupEnabled);
        $normalizer = new PathNormalizer();
        $guard = new FileSecurityGuard();
        $pathResolver = new DynamicPathResolver();
        $factory = new FlysystemStorageFactory($pathResolver);
        $registry = new VolumeRegistry($configProvider, $factory, $pathResolver);
        $cacheManager = new DirectoryCacheManager(new ArrayAdapter());
        $detector = $dupEnabled ? new DuplicateDetector($registry, $normalizer, $cacheManager, $guard, $factory) : null;
        $authChecker = $this->createStub(AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(true);

        return new UploadManager(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            filenameNormalizer: new FilenameNormalizer($guard),
            eventDispatcher: new EventDispatcher(),
            authChecker: $authChecker,
            fileSecurityGuard: $guard,
            duplicateDetector: $detector,
            storageFactory: $factory,
        );
    }

    private function createTempUploadedFile(string $dir, string $name, string $contents): UploadedFile
    {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        file_put_contents($path, $contents);

        return new UploadedFile($path, $name, 'text/plain', null, true);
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
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
