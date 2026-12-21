<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\DataCollector;

use Imagick;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\FileManagerBundle;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use Symfony\Bundle\FrameworkBundle\DataCollector\AbstractDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use ZipArchive;

final class FileManagerDataCollector extends AbstractDataCollector
{
    public function __construct(
        private readonly ConfigProviderInterface $configProvider,
        private readonly ?ThumbnailManager $thumbnailManager = null,
        private readonly ?ZipArchiveService $zipArchiveService = null,
        private readonly ?IconSetRegistry $iconSetRegistry = null,
    ) {
    }

    public function collect(Request $request, Response $response, ?Throwable $exception = null): void
    {
        $profiles = [];
        $volumes = [];

        try {
            foreach ($this->configProvider->getProfileNames() as $name) {
                $cfg = $this->configProvider->getProfile($name);
                $rawIconSet = is_string($cfg->ui['icon_set'] ?? null) ? $cfg->ui['icon_set'] : 'classic';
                $safeIconSet = (str_contains($rawIconSet, '/') || str_contains($rawIconSet, '\\'))
                    ? 'custom:' . PathNormalizer::basenameUtf8(str_replace('\\', '/', rtrim($rawIconSet, '/\\')))
                    : $rawIconSet;
                $profiles[] = [
                    'name' => $cfg->name,
                    'theme' => $cfg->theme,
                    'locale' => $cfg->locale ?? 'en',
                    'iconSet' => $safeIconSet,
                    'csrf' => ($cfg->security['csrf_protection'] ?? true) === true,
                    'voter' => $cfg->isVoterEnabled(),
                    'remoteImport' => ($cfg->security['allow_remote_url_import'] ?? false) === true,
                    'cacheEnabled' => ($cfg->cache['enabled'] ?? true) === true,
                    'cacheTtl' => (int) ($cfg->cache['ttl'] ?? 3600),
                ];
            }

            foreach ($this->configProvider->getVolumes() as $vol) {
                $volumes[] = [
                    'name' => $vol->name,
                    'label' => $vol->label,
                    'group' => $vol->group,
                    'driver' => $vol->driver,
                    'private' => $vol->private,
                ];
            }
        } catch (Throwable) {
            // Never crash the Symfony Web Profiler or error page if a custom ConfigProvider fails.
        }

        $this->data = [
            'profiles' => $profiles,
            'volumes' => $volumes,
            'diagnostics' => [
                ...($this->thumbnailManager !== null ? $this->thumbnailManager->getDiagnostics() : self::detectThumbnailDiagnostics()),
                'zip' => $this->zipArchiveService !== null
                    ? $this->zipArchiveService->isZipArchiveAvailable()
                    : class_exists(ZipArchive::class),
            ],
            'iconSets' => $this->iconSetRegistry !== null
                ? $this->iconSetRegistry->getAvailableSets()
                : ['classic', 'windows11', 'macos', 'linux', 'minimal', 'vscode'],
        ];
    }

    public function getName(): string
    {
        return 'liveux_file_manager';
    }

    public static function getTemplate(): string
    {
        return '@LiveUXFileManager/data_collector/file_manager.html.twig';
    }

    public function getVersion(): string
    {
        return FileManagerBundle::VERSION;
    }

    /** @return list<array<string, mixed>> */
    public function getProfiles(): array
    {
        return is_array($this->data['profiles'] ?? null) ? array_values($this->data['profiles']) : [];
    }

    /** @return list<array<string, mixed>> */
    public function getVolumes(): array
    {
        return is_array($this->data['volumes'] ?? null) ? array_values($this->data['volumes']) : [];
    }

    /** @return array<string, mixed> */
    public function getDiagnostics(): array
    {
        return is_array($this->data['diagnostics'] ?? null) ? $this->data['diagnostics'] : [];
    }

    /** @return list<string> */
    public function getIconSets(): array
    {
        return is_array($this->data['iconSets'] ?? null) ? array_values($this->data['iconSets']) : [];
    }

    /**
     * @return array{
     *     label: string,
     *     shortLabel: string,
     *     version: string,
     *     count: int,
     *     badge: string,
     *     status: string,
     *     metrics: list<array{label: string, value: string}>,
     * }
     */
    public function getLiveuxProfilerSummary(): array
    {
        $profilesCount = count($this->getProfiles());
        $volumesCount = count($this->getVolumes());
        $diagnostics = $this->getDiagnostics();
        $activeDriver = is_string($diagnostics['activeDriver'] ?? null) ? $diagnostics['activeDriver'] : 'none';

        return [
            'label' => 'FileManager',
            'shortLabel' => 'FM',
            'version' => $this->getVersion(),
            'count' => $profilesCount,
            'badge' => (string) $profilesCount,
            'status' => 'normal',
            'metrics' => [
                ['label' => 'Profiles', 'value' => (string) $profilesCount],
                ['label' => 'Volumes', 'value' => (string) $volumesCount],
                ['label' => 'Thumb Driver', 'value' => $activeDriver],
            ],
        ];
    }

    /** @var array{activeDriver: string, imagick: bool, gd: bool, webp: bool}|null */
    private static ?array $cachedThumbnailDiagnostics = null;

    /**
     * Lightweight fallback avoiding eager ThumbnailManager + Flysystem service graph construction
     * on every Symfony dev/profiler request.
     *
     * @return array{activeDriver: string, imagick: bool, gd: bool, webp: bool}
     */
    private static function detectThumbnailDiagnostics(): array
    {
        if (self::$cachedThumbnailDiagnostics !== null) {
            return self::$cachedThumbnailDiagnostics;
        }

        $hasImagick = extension_loaded('imagick') && class_exists(Imagick::class);
        $hasGd = extension_loaded('gd') && function_exists('imagecreatetruecolor');
        $imagickWebp = false;
        if ($hasImagick) {
            try {
                $formats = Imagick::queryFormats('WEBP');
                $imagickWebp = $formats !== [];
            } catch (Throwable) {
                $imagickWebp = false;
            }
        }
        $gdWebp = $hasGd && function_exists('imagewebp') && ((imagetypes() & \IMG_WEBP) !== 0);

        return self::$cachedThumbnailDiagnostics = [
            'activeDriver' => $hasImagick ? 'imagick' : ($hasGd ? 'gd' : 'none'),
            'imagick' => $hasImagick,
            'gd' => $hasGd,
            'webp' => $imagickWebp || $gdWebp,
        ];
    }
}
