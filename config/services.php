<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use LiveUX\FileManagerBundle\AI\AssetEnricherInterface;
use LiveUX\FileManagerBundle\AI\NullAssetEnricher;
use LiveUX\FileManagerBundle\Command\CacheClearCommand;
use LiveUX\FileManagerBundle\Command\DoctorCommand;
use LiveUX\FileManagerBundle\Command\DuplicatesCommand;
use LiveUX\FileManagerBundle\Command\EnrichMetadataCommand;
use LiveUX\FileManagerBundle\Command\InstallSkillsCommand;
use LiveUX\FileManagerBundle\Command\OptimizeImagesCommand;
use LiveUX\FileManagerBundle\Command\StorageStatsCommand;
use LiveUX\FileManagerBundle\Command\ThumbnailClearCommand;
use LiveUX\FileManagerBundle\Command\ThumbnailWarmupCommand;
use LiveUX\FileManagerBundle\Command\TrashPurgeCommand;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\DynamicPathResolver;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\Controller\ApiController;
use LiveUX\FileManagerBundle\Controller\DownloadController;
use LiveUX\FileManagerBundle\Controller\ImageEditorController;
use LiveUX\FileManagerBundle\Controller\PresignedUploadController;
use LiveUX\FileManagerBundle\Controller\ShareController;
use LiveUX\FileManagerBundle\Controller\ThumbnailController;
use LiveUX\FileManagerBundle\Controller\UploadController;
use LiveUX\FileManagerBundle\Controller\ZipDownloadController;
use LiveUX\FileManagerBundle\DataCollector\FileManagerDataCollector;
use LiveUX\FileManagerBundle\EventListener\AuditLogListener;
use LiveUX\FileManagerBundle\EventListener\AutoInjectDialogHostSubscriber;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\DeferredEnrichmentTerminateListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\Form\FileManagerPickerType;
use LiveUX\FileManagerBundle\Icon\IconSetRegistry;
use LiveUX\FileManagerBundle\Metadata\FolderMetadataStorageInterface;
use LiveUX\FileManagerBundle\Metadata\JsonFileMetadataStorage;
use LiveUX\FileManagerBundle\Metadata\NullMetadataStorage;
use LiveUX\FileManagerBundle\Security\CsrfRequestValidator;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerVoter;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Security\SvgSanitizer;
use LiveUX\FileManagerBundle\Service\AssetEnrichmentService;
use LiveUX\FileManagerBundle\Service\AssetUsageGuardService;
use LiveUX\FileManagerBundle\Service\CloudErrorClassifier;
use LiveUX\FileManagerBundle\Service\DirectoryCacheManager;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use LiveUX\FileManagerBundle\Service\DuplicateDetector;
use LiveUX\FileManagerBundle\Service\FilenameNormalizer;
use LiveUX\FileManagerBundle\Service\FileOperationsService;
use LiveUX\FileManagerBundle\Service\ImageOptimizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\PresignedUploadService;
use LiveUX\FileManagerBundle\Service\ProfileFileScanner;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Service\ShareLinkService;
use LiveUX\FileManagerBundle\Service\StorageQuotaChecker;
use LiveUX\FileManagerBundle\Service\TrashManager;
use LiveUX\FileManagerBundle\Service\UploadManager;
use LiveUX\FileManagerBundle\Service\UploadRollbackService;
use LiveUX\FileManagerBundle\Service\ZipArchiveService;
use LiveUX\FileManagerBundle\Storage\FlysystemStorageFactory;
use LiveUX\FileManagerBundle\Storage\StorageFactoryInterface;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Thumbnail\Driver\GdThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\Driver\ImagickThumbnailDriver;
use LiveUX\FileManagerBundle\Thumbnail\ThumbnailManager;
use LiveUX\FileManagerBundle\Twig\Components\BrowserComponent;
use LiveUX\FileManagerBundle\Twig\Components\DropzoneComponent;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigExtension;
use LiveUX\FileManagerBundle\Twig\Extension\FileManagerTwigRuntime;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    // Config & Storage
    $services->set(DynamicPathResolver::class);
    $services->set(PathNormalizer::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(FileSecurityGuard::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(SvgSanitizer::class);
    $services->set(CsrfRequestValidator::class)
        ->args([
            '$failClosedWhenUnavailable' => true,
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(FileManagerAuthorizer::class)
        ->arg('$hasExternalVoters', true)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(MessageTranslator::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(FilenameNormalizer::class);

    $services->set(YamlConfigProvider::class)
        ->args([
            '$defaults' => param('liveux_file_manager.defaults'),
            '$volumes' => param('liveux_file_manager.volumes'),
            '$profiles' => param('liveux_file_manager.profiles'),
        ])
        ->tag('liveux_file_manager.config_provider', ['priority' => 0])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(ChainConfigProvider::class)
        ->args([
            '$providers' => tagged_iterator('liveux_file_manager.config_provider'),
        ]);

    $services->alias(ConfigProviderInterface::class, ChainConfigProvider::class);

    $services->set(FlysystemStorageFactory::class)
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->alias(StorageFactoryInterface::class, FlysystemStorageFactory::class);
    $services->set(VolumeRegistry::class)
        ->tag('kernel.reset', ['method' => 'reset']);

    // Metadata Storage & Icon Sets
    $services->set(IconSetRegistry::class)
        ->args([
            '$bundleIconsDir' => \dirname(__DIR__) . '/resources/icons',
            '$cachePool' => service('cache.app')->nullOnInvalid(),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(JsonFileMetadataStorage::class)
        ->args([
            '$filePath' => param('liveux_file_manager.metadata_file'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(NullMetadataStorage::class);
    $services->alias(FolderMetadataStorageInterface::class, JsonFileMetadataStorage::class);

    // Cache, Listing, Trash & ZIP
    $services->set(DirectoryCacheManager::class)
        ->args([
            '$cachePool' => service('cache.app')->nullOnInvalid(),
            '$tagAwareCache' => service('cache.app.taggable')->nullOnInvalid(),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);

    $services->set(DirectoryLister::class)
        ->arg('$hasExternalVoters', true)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(FileOperationsService::class)
        ->arg('$thumbnailManager', null);
    $services->set(ImageOptimizer::class);
    $services->set(StorageQuotaChecker::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(DuplicateDetector::class)
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(ProfileFileScanner::class);
    $services->set(UploadManager::class);
    $services->set(UploadRollbackService::class)
        ->arg('$signingSecret', param('kernel.secret'))
        ->arg('$replayCache', service('cache.app')->nullOnInvalid());
    $services->set(PresignedUploadService::class)
        ->arg('$signingSecret', param('kernel.secret'))
        ->arg('$replayCache', service('cache.app')->nullOnInvalid())
        ->arg('$logger', service('logger')->nullOnInvalid());
    $services->set(RemoteUrlImporter::class);
    $services->set(TrashManager::class)
        ->args([
            '$localMetaFallbackFile' => param('liveux_file_manager.metadata_file'),
        ])
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(ZipArchiveService::class);
    $services->set(ShareLinkService::class)
        ->args([
            '$uriSigner' => service('uri_signer')->nullOnInvalid(),
        ]);
    $services->set(NullAssetEnricher::class);
    $services->alias(AssetEnricherInterface::class, NullAssetEnricher::class);
    $services->set(AssetEnrichmentService::class)
        ->args([
            '$enricher' => service(AssetEnricherInterface::class)->nullOnInvalid(),
        ]);
    $services->set(AssetUsageGuardService::class)
        ->args([
            '$checkers' => tagged_iterator('liveux_file_manager.usage_checker'),
        ]);

    // Cloud Error Classification & Diagnostics
    $services->set(CloudErrorClassifier::class)
        ->args([
            '$logger' => service('logger')->nullOnInvalid(),
            '$debug' => param('kernel.debug'),
        ]);

    // HTTP Controllers
    $services->set(ApiController::class)
        ->args([
            '$directoryLister' => null,
            '$operations' => null,
            '$remoteUrlImporter' => null,
            '$trashManager' => null,
            '$thumbnailManager' => null,
            '$urlGenerator' => null,
            '$twig' => null,
            '$security' => null,
            '$iconSetRegistry' => null,
            '$quotaChecker' => null,
            '$zipArchiveService' => null,
            '$shareLinkService' => null,
            '$aiEnrichmentService' => null,
            '$usageGuardService' => null,
            '$uploadManager' => null,
            '$profileFileScanner' => null,
            '$cloudErrorClassifier' => null,
            '$cacheInvalidationListener' => null,
            '$storageFactory' => null,
            '$metadataSyncListener' => null,
            '$lazyServices' => service_locator([
                'directoryLister' => service(DirectoryLister::class),
                'urlGenerator' => service('router'),
                'security' => service('security.helper')->nullOnInvalid(),
                'cloudErrorClassifier' => service(CloudErrorClassifier::class),
                'storageFactory' => service(FlysystemStorageFactory::class)->nullOnInvalid(),
                'operations' => service(FileOperationsService::class),
                'remoteUrlImporter' => service(RemoteUrlImporter::class),
                'trashManager' => service(TrashManager::class),
                'thumbnailManager' => service(ThumbnailManager::class),
                'twig' => service('twig'),
                'iconSetRegistry' => service(IconSetRegistry::class)->nullOnInvalid(),
                'quotaChecker' => service(StorageQuotaChecker::class)->nullOnInvalid(),
                'zipArchiveService' => service(ZipArchiveService::class)->nullOnInvalid(),
                'shareLinkService' => service(ShareLinkService::class)->nullOnInvalid(),
                'aiEnrichmentService' => service(AssetEnrichmentService::class)->nullOnInvalid(),
                'usageGuardService' => service(AssetUsageGuardService::class)->nullOnInvalid(),
                'uploadManager' => service(UploadManager::class)->nullOnInvalid(),
                'profileFileScanner' => service(ProfileFileScanner::class)->nullOnInvalid(),
                'cacheInvalidationListener' => service(CacheInvalidationListener::class)->nullOnInvalid(),
                'metadataSyncListener' => service(MetadataSyncListener::class)->nullOnInvalid(),
            ]),
            '$cachePool' => service('cache.app')->nullOnInvalid(),
        ])
        ->tag('controller.service_arguments')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(UploadController::class)->tag('controller.service_arguments');
    $services->set(PresignedUploadController::class)->tag('controller.service_arguments');
    $services->set(ImageEditorController::class)->tag('controller.service_arguments');
    $services->set(DownloadController::class)->tag('controller.service_arguments');
    $services->set(ShareController::class)->tag('controller.service_arguments');
    $services->set(ZipDownloadController::class)->tag('controller.service_arguments');
    $services->set(ThumbnailController::class)
        ->args([
            '$security' => null,
        ])
        ->tag('controller.service_arguments');

    // Twig Components, Extension & Form Types
    $services->set(BrowserComponent::class)
        ->share(false)
        ->args([
            '$trashManager' => null,
            '$thumbnailManager' => null,
            '$zipArchiveService' => null,
            '$quotaChecker' => null,
            '$shareLinkService' => null,
            '$aiEnrichmentService' => null,
            '$usageGuardService' => null,
            '$cloudErrorClassifier' => null,
            '$lazyServices' => service_locator([
                'thumbnailManager' => service(ThumbnailManager::class)->nullOnInvalid(),
                'quotaChecker' => service(StorageQuotaChecker::class)->nullOnInvalid(),
                'shareLinkService' => service(ShareLinkService::class)->nullOnInvalid(),
                'aiEnrichmentService' => service(AssetEnrichmentService::class)->nullOnInvalid(),
                'usageGuardService' => service(AssetUsageGuardService::class)->nullOnInvalid(),
                'cloudErrorClassifier' => service(CloudErrorClassifier::class)->nullOnInvalid(),
            ]),
        ]);
    $services->set(DropzoneComponent::class)
        ->share(false);
    $services->set(FileManagerTwigRuntime::class)
        ->args([
            '$iconSetRegistry' => null,
            '$messageTranslator' => null,
            '$configProvider' => null,
            '$volumeRegistry' => null,
            '$lazyServices' => service_locator([
                'iconSetRegistry' => service(IconSetRegistry::class)->nullOnInvalid(),
                'messageTranslator' => service(MessageTranslator::class)->nullOnInvalid(),
                'configProvider' => service(ConfigProviderInterface::class)->nullOnInvalid(),
                'volumeRegistry' => service(VolumeRegistry::class)->nullOnInvalid(),
            ]),
        ])
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(FileManagerTwigExtension::class)
        ->args([
            '$urlGenerator' => null,
            '$iconSetRegistry' => null,
            '$messageTranslator' => null,
            '$configProvider' => null,
            '$volumeRegistry' => null,
            '$pathNormalizer' => null,
        ])
        ->tag('twig.extension');
    $services->set(FileManagerPickerType::class)
        ->tag('form.type')
        ->tag('kernel.reset', ['method' => 'reset']);

    // Thumbnails
    $services->set(GdThumbnailDriver::class);
    $services->set(ImagickThumbnailDriver::class);
    $services->set(ThumbnailManager::class)
        ->arg('$cacheSecret', param('kernel.secret'))
        ->tag('kernel.reset', ['method' => 'reset']);

    // Security & Event Listeners
    $services->set(FileManagerVoter::class)
        ->tag('security.voter')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(AutoInjectDialogHostSubscriber::class)
        ->args([
            '$twig' => null,
            '$enabled' => param('liveux_file_manager.auto_inject_dialog_host'),
            '$defaultProfile' => param('liveux_file_manager.dialog_host_profile'),
            '$defaultZIndex' => param('liveux_file_manager.default_z_index'),
            '$configProvider' => null,
            '$authChecker' => null,
            '$lazyServices' => service_locator([
                'twig' => service('twig')->nullOnInvalid(),
                'configProvider' => service(ConfigProviderInterface::class)->nullOnInvalid(),
                'authChecker' => service('security.authorization_checker')->nullOnInvalid(),
                'authorizer' => service(FileManagerAuthorizer::class)->nullOnInvalid(),
                'messageTranslator' => service(MessageTranslator::class)->nullOnInvalid(),
            ]),
            '$includePaths' => param('liveux_file_manager.auto_inject_paths'),
            '$excludePaths' => param('liveux_file_manager.auto_inject_exclude_paths'),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(AuditLogListener::class)
        ->args([
            '$enabled' => param('liveux_file_manager.audit_log_enabled'),
            '$level' => param('liveux_file_manager.audit_log_level'),
            '$logger' => service('logger')->nullOnInvalid(),
        ])
        ->tag('kernel.event_subscriber');
    $services->set(CacheInvalidationListener::class)
        ->args([
            '$quotaChecker' => null,
            '$duplicateDetector' => null,
            '$lazyServices' => service_locator([
                'quotaChecker' => service(StorageQuotaChecker::class)->nullOnInvalid(),
                'duplicateDetector' => service(DuplicateDetector::class)->nullOnInvalid(),
            ]),
        ])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(MetadataSyncListener::class)
        ->args([
            '$metadataStorage' => null,
            '$enrichmentService' => null,
            '$volumeRegistry' => null,
            '$requestStack' => service('request_stack')->nullOnInvalid(),
            '$lazyServices' => service_locator([
                'metadataStorage' => service(FolderMetadataStorageInterface::class),
                'enrichmentService' => service(AssetEnrichmentService::class)->nullOnInvalid(),
                'volumeRegistry' => service(VolumeRegistry::class)->nullOnInvalid(),
                'configProvider' => service(ConfigProviderInterface::class)->nullOnInvalid(),
            ]),
            '$configProvider' => null,
        ])
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);
    $services->set(DeferredEnrichmentTerminateListener::class)
        ->args([
            '$metadataSyncListener' => service(MetadataSyncListener::class),
        ])
        ->tag('kernel.event_subscriber');
    $services->set(ThumbnailCleanupListener::class)
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);

    // CLI Commands (optional symfony/console; autoconfigure registers #[AsCommand] automatically)
    if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
        $services->set(DoctorCommand::class);
        $services->set(CacheClearCommand::class);
        $services->set(ThumbnailClearCommand::class);
        $services->set(ThumbnailWarmupCommand::class);
        $services->set(OptimizeImagesCommand::class);
        $services->set(DuplicatesCommand::class);
        $services->set(EnrichMetadataCommand::class);
        $services->set(StorageStatsCommand::class);
        $services->set(TrashPurgeCommand::class);
        $services->set(InstallSkillsCommand::class)
            ->args([
                '$bundleSkillsDir' => \dirname(__DIR__) . '/skills',
                '$projectDir' => param('kernel.project_dir'),
            ]);
    }

    // Profiler DataCollector
    $services->set(FileManagerDataCollector::class)
        ->args([
            '$thumbnailManager' => null,
            '$zipArchiveService' => null,
            '$iconSetRegistry' => null,
        ])
        ->tag('data_collector', [
            'id' => 'liveux_file_manager',
            'template' => '@LiveUXFileManager/data_collector/file_manager.html.twig',
        ])
        ->tag('liveux.profiler_panel', [
            'id' => 'liveux_file_manager',
            'label' => 'FileManager',
            'template' => '@LiveUXFileManager/data_collector/file_manager.html.twig',
            'priority' => 40,
        ]);
};
