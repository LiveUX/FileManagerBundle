<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Tests\Unit\Security;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Local\LocalFilesystemAdapter;
use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\VolumeConfig;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\FileManagerException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use LiveUX\FileManagerBundle\Exception\UploadValidationException;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use WeakMap;

final class DeepAuditHardening4Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'liveux_fm_deep4_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testPresignedUploadInitiateRejectsOverDepthPathBeforeSigningAndUsesValidErrorKeys(): void
    {
        $localFs = new Filesystem(new LocalFilesystemAdapter($this->tempDir));
        $localFs->createDirectory('existing-dir.txt');
        $localFs->write('taken.txt', 'occupied');

        $presignerCalled = false;
        $presigner = static function () use (&$presignerCalled): array {
            $presignerCalled = true;

            return ['url' => 'https://s3.example.test/upload', 'headers' => []];
        };

        $serviceFactory = function (array $profileOverrides) use ($localFs, $presigner): array {
            $provider = new YamlConfigProvider(
                defaults: [],
                volumes: [
                    's3_vol' => [
                        'label' => 'S3 Volume',
                        'driver' => 'AwsS3',
                        'bucket' => 'unit-test-bucket',
                        'region' => 'us-east-1',
                        'url_prefix' => 'https://cdn.example.test',
                    ],
                ],
                profiles: [
                    'default' => array_merge([
                        'volumes' => ['s3_vol'],
                        'direct_upload' => ['enabled' => true],
                        'security' => ['voter_enabled' => false],
                        'overwrite_policy' => 'reject',
                    ], $profileOverrides),
                ],
            );

            $storageFactory = new class($localFs) implements StorageFactoryInterface {
                public function __construct(private readonly Filesystem $fs)
                {
                }

                public function create(VolumeConfig $volume): Filesystem
                {
                    return $this->fs;
                }
            };

            $registry = new VolumeRegistry($provider, $storageFactory);
            $dispatcher = $this->createMock(EventDispatcherInterface::class);
            $dispatcher->expects(self::never())->method('dispatch');
            $service = new PresignedUploadService(
                volumeRegistry: $registry,
                storageFactory: new FlysystemStorageFactory(new DynamicPathResolver()),
                pathNormalizer: new PathNormalizer(),
                filenameNormalizer: new FilenameNormalizer(),
                eventDispatcher: $dispatcher,
                signingSecret: 'test-secret-key-for-unit-tests-0123456789',
                presigner: $presigner,
            );

            return [$service, $provider->getProfile('default')];
        };

        // 1a. Over-depth target path (32 dir segments + filename = 33 segments) fails BEFORE signing
        [$service, $profile] = $serviceFactory([]);
        $deepDir = implode('/', array_map(static fn (int $i): string => 'd' . $i, range(1, 32)));
        try {
            $service->initiate($profile, $deepDir, 'file.txt', 128, 'text/plain', 's3_vol');
            self::fail('Expected InvalidPathException for >32-segment presigned target path.');
        } catch (InvalidPathException) {
            self::assertFalse($presignerCalled, 'Presigner must not be called when target path exceeds max depth.');
        }

        // 1b. Over-depth via upload_subfolder join fails BEFORE signing
        [$subService, $subProfile] = $serviceFactory([
            'upload_subfolder' => implode('/', array_map(static fn (int $i): string => 's' . $i, range(1, 16))),
        ]);
        $midDir = implode('/', array_map(static fn (int $i): string => 'd' . $i, range(1, 20)));
        try {
            $subService->initiate($subProfile, $midDir, 'file.txt', 128, 'text/plain', 's3_vol');
            self::fail('Expected InvalidPathException when targetDirectory + upload_subfolder exceeds max depth.');
        } catch (InvalidPathException) {
            self::assertFalse($presignerCalled, 'Presigner must not be called when joined subfolder exceeds max depth.');
        }

        // 1c. upload_deny uses errors.upload_mime_denied
        [$denyService, $denyProfile] = $serviceFactory(['upload_deny' => ['text/plain']]);
        try {
            $denyService->initiate($denyProfile, '', 'note.txt', 64, 'text/plain', 's3_vol');
            self::fail('Expected UploadValidationException for denied MIME.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_mime_denied', $e->getTranslationKey());
        }

        // 1d. upload_allow uses errors.upload_mime_not_allowed
        [$allowService, $allowProfile] = $serviceFactory(['upload_allow' => ['image/png']]);
        try {
            $allowService->initiate($allowProfile, '', 'note.txt', 64, 'text/plain', 's3_vol');
            self::fail('Expected UploadValidationException for disallowed MIME.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_mime_not_allowed', $e->getTranslationKey());
        }

        // 1e. Directory collision uses errors.folder_exists
        try {
            $service->initiate($profile, '', 'existing-dir.txt', 64, 'text/plain', 's3_vol');
            self::fail('Expected UploadValidationException for folder collision.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.folder_exists', $e->getTranslationKey());
        }

        // 1f. File collision under reject policy uses errors.upload_file_exists
        try {
            $service->initiate($profile, '', 'taken.txt', 64, 'text/plain', 's3_vol');
            self::fail('Expected UploadValidationException for file collision.');
        } catch (UploadValidationException $e) {
            self::assertSame('errors.upload_file_exists', $e->getTranslationKey());
        }
    }

    public function testAssetEnrichmentEnrichAndSaveOnlyMissingValidatesSecurityBeforeMetadataEarlyReturn(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . '.hidden.txt', 'secret');
        mkdir($this->tempDir . DIRECTORY_SEPARATOR . 'excluded', 0775, true);
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'excluded' . DIRECTORY_SEPARATOR . 'doc.txt', 'secret');
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'public.txt', 'hello');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'private' => false,
                ],
                'priv' => [
                    'label' => 'Private',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                    'private' => true,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local', 'priv'],
                    'exclude_patterns' => ['/^excluded$/'],
                    'ai' => ['enabled' => true, 'block_private_volumes' => true],
                    'security' => ['voter_enabled' => true],
                ],
                'ai_off' => [
                    'volumes' => ['local'],
                    'ai' => ['enabled' => false],
                    'security' => ['voter_enabled' => false],
                ],
            ],
        );

        $registry = new VolumeRegistry($provider, new FlysystemStorageFactory(new DynamicPathResolver()));
        $normalizer = new PathNormalizer();

        $metaStorage = $this->createMock(FolderMetadataStorageInterface::class);
        $metaStorage->expects(self::never())->method('get');
        $metaStorage->expects(self::never())->method('save');

        $enricher = $this->createMock(AssetEnricherInterface::class);
        $enricher->expects(self::never())->method('enrich');
        $enricher->method('supports')->willReturn(true);

        // Voter grants EDIT_METADATA & VIEW, but denies AI_ENRICH
        $authChecker = $this->createMock(AuthorizationCheckerInterface::class);
        $authChecker->expects(self::atLeastOnce())->method('isGranted')->willReturnCallback(
            static function (mixed $attribute, mixed $subject = null): bool {
                if (!$subject instanceof FileManagerSubject) {
                    return false;
                }

                return $attribute !== FileManagerPermissions::AI_ENRICH;
            },
        );

        $service = new AssetEnrichmentService(
            volumeRegistry: $registry,
            pathNormalizer: $normalizer,
            metadataStorage: $metaStorage,
            cacheManager: new DirectoryCacheManager(),
            enricher: $enricher,
            authorizer: new FileManagerAuthorizer($authChecker),
        );

        $profile = $provider->getProfile('default');

        // Hidden dot-file rejected BEFORE metadataStorage->get()
        try {
            $service->enrichAndSave($profile, '.hidden.txt', 'local', onlyMissing: true, skipVoter: true);
            self::fail('Expected InvalidPathException for hidden dot-file.');
        } catch (InvalidPathException $e) {
            self::assertSame('errors.hidden_access_forbidden', $e->getTranslationKey());
        }

        // Excluded path rejected BEFORE metadataStorage->get()
        try {
            $service->enrichAndSave($profile, 'excluded/doc.txt', 'local', onlyMissing: true, skipVoter: true);
            self::fail('Expected InvalidPathException for excluded path.');
        } catch (InvalidPathException $e) {
            self::assertSame('errors.excluded_access_forbidden', $e->getTranslationKey());
        }

        // Private volume blocked BEFORE metadataStorage->get()
        try {
            $service->enrichAndSave($profile, 'public.txt', 'priv', onlyMissing: true, skipVoter: true);
            self::fail('Expected AccessDeniedException for private volume.');
        } catch (AccessDeniedException $e) {
            self::assertSame('errors.ai_private_blocked', $e->getTranslationKey());
        }

        // Unauthorized AI_ENRICH rejected BEFORE metadataStorage->get()
        try {
            $service->enrichAndSave($profile, 'public.txt', 'local', onlyMissing: true, skipVoter: false);
            self::fail('Expected AccessDeniedException when AI_ENRICH is denied.');
        } catch (AccessDeniedException) {
            self::addToAssertionCount(1);
        }

        // Disabled AI profile rejected BEFORE metadataStorage->get()
        try {
            $service->enrichAndSave($provider->getProfile('ai_off'), 'public.txt', 'local', onlyMissing: true, skipVoter: true);
            self::fail('Expected FileManagerException when AI is disabled for profile.');
        } catch (FileManagerException $e) {
            self::assertSame('errors.ai_unavailable', $e->getTranslationKey());
        }
    }

    public function testDuplicateDetectorReturnsNullForZeroByteLocalFileWithoutStreaming(): void
    {
        file_put_contents($this->tempDir . DIRECTORY_SEPARATOR . 'empty.txt', '');

        $provider = new YamlConfigProvider(
            defaults: [],
            volumes: [
                'local' => [
                    'label' => 'Local',
                    'driver' => 'LocalFileSystem',
                    'path' => $this->tempDir,
                ],
            ],
            profiles: [
                'default' => [
                    'volumes' => ['local'],
                ],
            ],
        );

        $storageFactory = new FlysystemStorageFactory(new DynamicPathResolver());
        $registry = new VolumeRegistry($provider, $storageFactory);
        $volume = $registry->getVolumeForProfile($provider->getProfile('default'), 'local');

        $filesystemMock = $this->createMock(FilesystemOperator::class);
        $filesystemMock->expects(self::never())->method('readStream');

        $managedProp = new ReflectionProperty(FlysystemStorageFactory::class, 'managedLocalFilesystems');
        /** @var WeakMap<FilesystemOperator, bool> $managedMap */
        $managedMap = $managedProp->getValue($storageFactory);
        $managedMap[$filesystemMock] = true;

        $detector = new DuplicateDetector($registry, new PathNormalizer(), new DirectoryCacheManager());
        $method = new ReflectionMethod(DuplicateDetector::class, 'hashManagedLocalOrStreamFile');

        $hash = $method->invoke($detector, $volume, $filesystemMock, 'empty.txt');
        self::assertNull($hash);
    }

    public function testAllTwelveTranslationCatalogsHaveIdenticalKeysAndPlaceholders(): void
    {
        $translationsDir = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'translations';
        $locales = ['en', 'tr', 'fr', 'de', 'es', 'ar', 'it', 'pt', 'nl', 'pl', 'ja', 'zh_CN'];

        $catalogs = [];
        foreach ($locales as $locale) {
            $file = $translationsDir . DIRECTORY_SEPARATOR . sprintf('LiveUXFileManagerBundle.%s.yaml', $locale);
            self::assertFileExists($file);

            $parsed = Yaml::parseFile($file);
            self::assertIsArray($parsed);

            $flat = $this->flattenYaml($parsed);
            self::assertArrayHasKey('errors.invalid_path', $flat, sprintf('Locale "%s" missing errors.invalid_path', $locale));
            self::assertArrayHasKey('errors.invalid_target_directory', $flat, sprintf('Locale "%s" missing errors.invalid_target_directory', $locale));

            $catalogs[$locale] = $flat;
        }

        self::assertSame('Petrol Yeşili', $catalogs['tr']['colors.teal'] ?? null);

        $enKeys = array_keys($catalogs['en']);
        foreach ($locales as $locale) {
            if ($locale === 'en') {
                continue;
            }

            self::assertSame(
                $enKeys,
                array_keys($catalogs[$locale]),
                sprintf('Locale "%s" leaf keys must match English catalog.', $locale),
            );

            foreach ($catalogs['en'] as $key => $enValue) {
                self::assertSame(
                    $this->extractPlaceholders($enValue),
                    $this->extractPlaceholders($catalogs[$locale][$key]),
                    sprintf('Placeholder mismatch in locale "%s" for key "%s".', $locale, $key),
                );
            }
        }
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<string, string>
     */
    private function flattenYaml(array $data, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $fullKey = $prefix === '' ? (string) $key : $prefix . '.' . (string) $key;
            if (is_array($value)) {
                $result += $this->flattenYaml($value, $fullKey);
            } else {
                $result[$fullKey] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function extractPlaceholders(string $message): array
    {
        preg_match_all('/%[a-zA-Z0-9_]+%/', $message, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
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
