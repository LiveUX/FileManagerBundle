<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\DependencyInjection\Compiler;

use AllowDynamicProperties;
use LiveUX\FileManagerBundle\Config\ChainConfigProvider;
use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Config\YamlConfigProvider;
use LiveUX\FileManagerBundle\EventListener\AuditLogListener;
use LiveUX\FileManagerBundle\EventListener\CacheInvalidationListener;
use LiveUX\FileManagerBundle\EventListener\DeferredEnrichmentTerminateListener;
use LiveUX\FileManagerBundle\EventListener\MetadataSyncListener;
use LiveUX\FileManagerBundle\EventListener\ThumbnailCleanupListener;
use LiveUX\FileManagerBundle\Security\FileManagerAuthorizer;
use LiveUX\FileManagerBundle\Security\FileManagerPermissions;
use LiveUX\FileManagerBundle\Security\FileManagerSubject;
use LiveUX\FileManagerBundle\Security\FileManagerVoter;
use LiveUX\FileManagerBundle\Service\DirectoryLister;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\CacheableVoterInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Throwable;

/**
 * Detects whether any custom security voters or custom authorization checkers outside
 * Symfony core and FileManagerVoter are registered, allowing DirectoryLister to evaluate
 * profile-only permissions O(1) instead of per-folder only when safe.
 */
final class DetectExternalVotersPass implements CompilerPassInterface
{
    private const string ARG_NAME = 'hasExternalVoters';

    public function process(ContainerBuilder $container): void
    {
        if ($this->usesOnlyStaticYamlConfigProvider($container)) {
            $this->pruneDisabledAuditLogListener($container);
            $this->pruneMetadataAndAutoEnrichListeners($container);
            $this->pruneDisabledThumbnailCleanupListener($container);
            $this->pruneDisabledCacheInvalidationListener($container);
        }

        $hasLister = $container->hasDefinition(DirectoryLister::class);
        $hasAuthorizer = $container->hasDefinition(FileManagerAuthorizer::class);
        $hasCacheListener = $container->hasDefinition(CacheInvalidationListener::class);
        if (!$hasLister && !$hasAuthorizer && !$hasCacheListener) {
            return;
        }

        $hasExternalVoters = $this->hasCustomAuthorizationChecker($container);

        if (!$hasExternalVoters) {
            foreach (array_keys($container->findTaggedServiceIds('security.voter')) as $serviceId) {
                $definition = $container->getDefinition($serviceId);
                $visited = [$serviceId => true];
                if ($this->isCustomVoterOrDecorator($container, $definition, null, $serviceId, $visited)) {
                    $hasExternalVoters = true;
                    break;
                }
            }
        }

        if ($hasLister) {
            $this->applyHasExternalVotersArgument(
                $container->getDefinition(DirectoryLister::class),
                DirectoryLister::class,
                $hasExternalVoters,
            );
        }

        if ($hasAuthorizer) {
            $this->applyHasExternalVotersArgument(
                $container->getDefinition(FileManagerAuthorizer::class),
                FileManagerAuthorizer::class,
                $hasExternalVoters,
            );
        }

        if ($hasCacheListener) {
            $this->applyHasExternalVotersArgument(
                $container->getDefinition(CacheInvalidationListener::class),
                CacheInvalidationListener::class,
                $hasExternalVoters,
            );
        }
    }

    /**
     * Unsubscribes AuditLogListener from all 9 FileManager events when static YAML configuration is active
     * and audit logging is disabled globally and across every configured profile (avoiding eager Logger/Security/RequestStack DI).
     */
    private function pruneDisabledAuditLogListener(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(AuditLogListener::class)) {
            return;
        }
        if (!$container->hasParameter('liveux_file_manager.audit_log_enabled')) {
            return;
        }
        if ($container->getParameter('liveux_file_manager.audit_log_enabled') !== false) {
            return;
        }
        // Keep listener subscribed if host app replaced ConfigProviderInterface with a custom/DB provider
        // or registered additional config providers beyond the built-in YamlConfigProvider.
        if (!$container->hasParameter('liveux_file_manager.profiles')) {
            return;
        }
        $profiles = $this->readContainerArrayParameter($container, 'liveux_file_manager.profiles');
        foreach ($profiles as $profileCfg) {
            if (!is_array($profileCfg)) {
                continue;
            }
            $auditVal = $profileCfg['security']['audit_log'] ?? null;
            if ($auditVal !== null && $auditVal !== false) {
                return;
            }
        }

        $container->getDefinition(AuditLogListener::class)->clearTag('kernel.event_subscriber');
    }

    /**
     * Unsubscribes `DeferredEnrichmentTerminateListener` whenever no static profile enables
     * `ai.enabled` + `ai.auto_enrich_on_upload`, and unsubscribes `MetadataSyncListener` entirely
     * when both metadata storage and AI auto-enrichment are inactive across all static profiles.
     */
    private function pruneMetadataAndAutoEnrichListeners(ContainerBuilder $container): void
    {
        $hasMetadataListener = $container->hasDefinition(MetadataSyncListener::class);
        $hasTerminateListener = $container->hasDefinition(DeferredEnrichmentTerminateListener::class);
        if (!$hasMetadataListener && !$hasTerminateListener) {
            return;
        }
        if (
            !$container->hasParameter('liveux_file_manager.defaults')
            && !$container->hasParameter('liveux_file_manager.profiles')
        ) {
            return;
        }

        $defaults = $this->readContainerArrayParameter($container, 'liveux_file_manager.defaults');
        if (!$container->hasParameter('liveux_file_manager.profiles')) {
            return;
        }
        $profiles = $this->readContainerArrayParameter($container, 'liveux_file_manager.profiles');

        $defaultsMeta = is_array($defaults['metadata'] ?? null) ? $defaults['metadata'] : [];
        $metadataEnabled = ($defaultsMeta['enabled'] ?? true) !== false
            && ($defaultsMeta['driver'] ?? 'json_file') !== 'none';

        $autoEnrichActive = $metadataEnabled && $this->hasAnyProfileWithAutoEnrichActive($profiles);

        if (!$autoEnrichActive && $hasTerminateListener) {
            $container->getDefinition(DeferredEnrichmentTerminateListener::class)->clearTag('kernel.event_subscriber');
        }

        if (!$metadataEnabled && !$autoEnrichActive && $hasMetadataListener) {
            $container->getDefinition(MetadataSyncListener::class)->clearTag('kernel.event_subscriber');
        }
    }

    /**
     * Unsubscribes `ThumbnailCleanupListener` when effective `thumbnail.enabled === false` or
     * `thumbnail.driver === 'none'` across every static profile.
     */
    private function pruneDisabledThumbnailCleanupListener(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(ThumbnailCleanupListener::class)) {
            return;
        }
        if (!$container->hasParameter('liveux_file_manager.profiles')) {
            return;
        }
        $profiles = $this->readContainerArrayParameter($container, 'liveux_file_manager.profiles');
        if ($profiles === []) {
            return;
        }

        foreach ($profiles as $profileCfg) {
            if (!is_array($profileCfg)) {
                continue;
            }
            $profileThumb = is_array($profileCfg['thumbnail'] ?? null) ? $profileCfg['thumbnail'] : [];
            $effEnabled = $profileThumb['enabled'] ?? true;
            $effDriver = $profileThumb['driver'] ?? 'auto';
            if ($effEnabled !== false && $effDriver !== 'none') {
                return;
            }
        }

        $container->getDefinition(ThumbnailCleanupListener::class)->clearTag('kernel.event_subscriber');
    }

    /**
     * Unsubscribes `CacheInvalidationListener` when effective `cache.enabled === false`
     * across all static YAML profiles (or `defaults.cache.enabled === false` when no profiles are defined).
     */
    private function pruneDisabledCacheInvalidationListener(ContainerBuilder $container): void
    {
        if (
            !$container->hasDefinition(CacheInvalidationListener::class)
            || !$container->hasParameter('liveux_file_manager.defaults')
        ) {
            return;
        }

        $defaults = $this->readContainerArrayParameter($container, 'liveux_file_manager.defaults');
        $defaultsCache = is_array($defaults['cache'] ?? null) ? $defaults['cache'] : [];
        if (!$container->hasParameter('liveux_file_manager.profiles')) {
            return;
        }
        $profiles = $this->readContainerArrayParameter($container, 'liveux_file_manager.profiles');
        $volumes = $this->readContainerArrayParameter($container, 'liveux_file_manager.volumes');

        if ($this->hasAnyNonLocalDriver($profiles, $volumes)) {
            return;
        }

        if ($profiles === []) {
            if (($defaultsCache['enabled'] ?? true) !== false) {
                return;
            }
        } else {
            foreach ($profiles as $profileCfg) {
                $profileCache = is_array($profileCfg) && is_array($profileCfg['cache'] ?? null)
                    ? $profileCfg['cache']
                    : [];
                $effectiveEnabled = ($profileCache['enabled'] ?? null) !== null
                    ? $profileCache['enabled']
                    : ($defaultsCache['enabled'] ?? true);
                if ($effectiveEnabled !== false) {
                    return;
                }
            }
        }

        $container->getDefinition(CacheInvalidationListener::class)->clearTag('kernel.event_subscriber');
    }

    /**
     * @param array<mixed, mixed> $profiles
     * @param array<mixed, mixed> $volumes
     */
    private function hasAnyNonLocalDriver(array $profiles, array $volumes): bool
    {
        foreach ([$volumes, $profiles] as $entries) {
            foreach ($entries as $entryCfg) {
                $driver = is_array($entryCfg) ? ($entryCfg['driver'] ?? null) : null;
                if (is_string($driver) && trim($driver) !== '' && strtolower(trim($driver)) !== 'localfilesystem') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<mixed, mixed> $profiles
     */
    private function hasAnyProfileWithAutoEnrichActive(array $profiles): bool
    {
        foreach ($profiles as $profileCfg) {
            if (!is_array($profileCfg)) {
                continue;
            }
            $profileAi = is_array($profileCfg['ai'] ?? null) ? $profileCfg['ai'] : [];
            if (($profileAi['enabled'] ?? false) !== false && ($profileAi['auto_enrich_on_upload'] ?? false) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<mixed, mixed>
     */
    private function readContainerArrayParameter(ContainerBuilder $container, string $name): array
    {
        if (!$container->hasParameter($name)) {
            return [];
        }
        $value = $container->getParameter($name);

        return is_array($value) ? $value : [];
    }

    private function usesOnlyStaticYamlConfigProvider(ContainerBuilder $container): bool
    {
        if (!$container->hasAlias(ConfigProviderInterface::class)) {
            return false;
        }

        $aliasTarget = (string) $container->getAlias(ConfigProviderInterface::class);
        if ($aliasTarget === YamlConfigProvider::class) {
            return $this->isPlainServiceDefinition($container, YamlConfigProvider::class, YamlConfigProvider::class);
        }

        if ($aliasTarget !== ChainConfigProvider::class) {
            return false;
        }

        if (!$this->isPlainServiceDefinition($container, ChainConfigProvider::class, ChainConfigProvider::class)) {
            return false;
        }

        $taggedIds = array_keys($container->findTaggedServiceIds('liveux_file_manager.config_provider'));
        if ($taggedIds !== [YamlConfigProvider::class]) {
            return false;
        }

        return $this->isPlainServiceDefinition($container, YamlConfigProvider::class, YamlConfigProvider::class);
    }

    private function isPlainServiceDefinition(ContainerBuilder $container, string $serviceId, string $expectedClass): bool
    {
        if (!$container->hasDefinition($serviceId)) {
            return false;
        }

        $def = $container->getDefinition($serviceId);
        $resolvedClass = $this->resolveDefinitionClass($container, $def, $expectedClass);

        return $resolvedClass === $expectedClass && $def->getFactory() === null && !$def->isSynthetic();
    }

    /**
     * Writes the boolean argument using a PhpDumper-safe key because this pass runs at
     * TYPE_BEFORE_REMOVING (after ResolveNamedArgumentsPass has already executed).
     * Never writes a leading '$' key, which PhpDumper would emit as invalid PHP `$arg: true`.
     *
     * @param class-string $className
     */
    private function applyHasExternalVotersArgument(Definition $definition, string $className, bool $hasExternalVoters): void
    {
        $arguments = $definition->getArguments();
        $dollarKey = '$' . self::ARG_NAME;
        if (array_key_exists($dollarKey, $arguments)) {
            unset($arguments[$dollarKey]);
            $definition->setArguments($arguments);
        }

        $paramIndex = $this->resolveHasExternalVotersParameterIndex($className);
        if (
            array_key_exists($paramIndex, $arguments)
            || $this->hasAllPrecedingPositionalArguments($arguments, $paramIndex)
        ) {
            unset($arguments[self::ARG_NAME]);
            $arguments[$paramIndex] = $hasExternalVoters;
            $definition->setArguments($arguments);

            return;
        }

        $definition->setArgument(self::ARG_NAME, $hasExternalVoters);
    }

    /**
     * @param class-string $className
     */
    private function resolveHasExternalVotersParameterIndex(string $className): int
    {
        $ctor = new ReflectionMethod($className, '__construct');
        foreach ($ctor->getParameters() as $index => $parameter) {
            if ($parameter->getName() === self::ARG_NAME) {
                return $index;
            }
        }

        return $className === FileManagerAuthorizer::class ? 1 : 6;
    }

    /**
     * @param array<int|string, mixed> $arguments
     */
    private function hasAllPrecedingPositionalArguments(array $arguments, int $paramIndex): bool
    {
        for ($i = 0; $i < $paramIndex; ++$i) {
            if (!array_key_exists($i, $arguments)) {
                return false;
            }
        }

        return true;
    }

    private function hasCustomAuthorizationChecker(ContainerBuilder $container): bool
    {
        $targets = [
            'security.authorization_checker' => true,
            AuthorizationCheckerInterface::class => true,
            'security.access.decision_manager' => true,
            AccessDecisionManagerInterface::class => true,
        ];

        $wiredAuthCheckers = [];
        if ($container->hasDefinition(DirectoryLister::class)) {
            $wiredAuthCheckers[] = $this->resolveWiredAuthCheckerArgument($container->getDefinition(DirectoryLister::class), DirectoryLister::class, 5);
        }
        if ($container->hasDefinition(FileManagerAuthorizer::class)) {
            $wiredAuthCheckers[] = $this->resolveWiredAuthCheckerArgument($container->getDefinition(FileManagerAuthorizer::class), FileManagerAuthorizer::class, 0);
        }
        foreach ($wiredAuthCheckers as $wiredAuthChecker) {
            if ($wiredAuthChecker instanceof Reference) {
                $targets[(string) $wiredAuthChecker] = true;
            } elseif ($wiredAuthChecker instanceof Definition) {
                $visited = [];
                if (
                    $this->isCustomVoterOrDecorator($container, $wiredAuthChecker, 'Symfony\\Component\\Security\\', '', $visited)
                    || $this->hasCustomDecisionManagerOnAuthChecker($container, $wiredAuthChecker)
                ) {
                    return true;
                }
            } elseif ($wiredAuthChecker !== null) {
                return true;
            }
        }

        $this->expandTargetAliases($container, $targets);

        foreach (array_keys($targets) as $serviceId) {
            if (!$container->hasAlias($serviceId) && !$container->hasDefinition($serviceId)) {
                continue;
            }
            try {
                $definition = $container->findDefinition($serviceId);
            } catch (Throwable) {
                return true;
            }
            $visited = [$serviceId => true];
            if ($this->isCustomVoterOrDecorator($container, $definition, 'Symfony\\Component\\Security\\', $serviceId, $visited)) {
                return true;
            }
            if ($this->hasCustomDecisionManagerOnAuthChecker($container, $definition)) {
                return true;
            }
            if (
                $this->isDecisionManagerTarget($serviceId, $container, $definition)
                && $this->hasUntaggedCustomVotersInDecisionManager($container, $definition)
            ) {
                return true;
            }
        }

        foreach ($container->getDefinitions() as $defId => $def) {
            if ($this->decoratesAnyTarget($def, $targets)) {
                $visited = [$defId => true];
                if ($this->isCustomVoterOrDecorator($container, $def, 'Symfony\\Component\\Security\\', $defId, $visited)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Expands target service IDs through alias chains so decorators attached to
     * an aliased target (e.g. security.authorization_checker -> app.real_checker)
     * are detected reliably.
     *
     * @param array<string, bool> $targets
     */
    private function expandTargetAliases(ContainerBuilder $container, array &$targets): void
    {
        $queue = array_keys($targets);
        while ($queue !== []) {
            $current = array_shift($queue);
            if (!$container->hasAlias($current)) {
                continue;
            }
            $aliasTarget = (string) $container->getAlias($current);
            if ($aliasTarget !== '' && !isset($targets[$aliasTarget])) {
                $targets[$aliasTarget] = true;
                $queue[] = $aliasTarget;
            }
        }
    }

    /**
     * @param class-string $className
     */
    private function resolveWiredAuthCheckerArgument(Definition $definition, string $className, int $fallbackIndex): mixed
    {
        $arguments = $definition->getArguments();
        $paramIndex = $this->resolveParameterIndex($className, 'authChecker', $fallbackIndex);
        foreach (['$authChecker', 'authChecker', $paramIndex] as $key) {
            if (array_key_exists($key, $arguments)) {
                return $arguments[$key];
            }
        }

        return null;
    }

    /**
     * @param class-string $className
     */
    private function resolveParameterIndex(string $className, string $paramName, int $fallback): int
    {
        $ctor = new ReflectionMethod($className, '__construct');
        foreach ($ctor->getParameters() as $index => $parameter) {
            if ($parameter->getName() === $paramName) {
                return $index;
            }
        }

        return $fallback;
    }

    private function isDecisionManagerTarget(string $serviceId, ContainerBuilder $container, Definition $definition): bool
    {
        if ($serviceId === 'security.access.decision_manager' || $serviceId === AccessDecisionManagerInterface::class) {
            return true;
        }

        $resolvedClass = $this->resolveDefinitionClass($container, $definition, $serviceId);
        if ($resolvedClass === null) {
            return false;
        }

        return str_contains($resolvedClass, 'AccessDecisionManager');
    }

    /**
     * Inspects Symfony AuthorizationChecker's `$accessDecisionManager` argument (arg 1) so custom
     * or untagged AccessDecisionManager services wired under non-default IDs or inline Definitions
     * cannot bypass external voter detection.
     */
    private function hasCustomDecisionManagerOnAuthChecker(ContainerBuilder $container, Definition $checkerDef): bool
    {
        $resolvedClass = $this->resolveDefinitionClass($container, $checkerDef, '');
        if ($resolvedClass === null || !str_contains($resolvedClass, 'AuthorizationChecker')) {
            return false;
        }

        $args = $checkerDef->getArguments();
        $dmArg = $args[1] ?? $args['$accessDecisionManager'] ?? $args['accessDecisionManager'] ?? null;
        if ($dmArg === null) {
            return false;
        }

        if ($dmArg instanceof Reference) {
            $dmId = (string) $dmArg;
            if (!$container->hasDefinition($dmId) && !$container->hasAlias($dmId)) {
                return true;
            }
            try {
                $dmDef = $container->findDefinition($dmId);
            } catch (Throwable) {
                return true;
            }
            $visited = [$dmId => true];
            if ($this->isCustomVoterOrDecorator($container, $dmDef, 'Symfony\\Component\\Security\\', $dmId, $visited)) {
                return true;
            }
            $visitedManagers = [$dmId => true];

            return $this->hasUntaggedCustomVotersInDecisionManager($container, $dmDef, $visitedManagers);
        }

        if ($dmArg instanceof Definition) {
            $visited = [];
            if ($this->isCustomVoterOrDecorator($container, $dmArg, 'Symfony\\Component\\Security\\', '', $visited)) {
                return true;
            }
            $visitedManagers = [];

            return $this->hasUntaggedCustomVotersInDecisionManager($container, $dmArg, $visitedManagers);
        }

        return true;
    }

    /**
     * Recursively inspects an AccessDecisionManager (and any inner decorated instances such as
     * Symfony debug TraceableAccessDecisionManager) for untagged custom voters or inline definitions.
     *
     * @param array<string, bool> $visitedManagers
     */
    private function hasUntaggedCustomVotersInDecisionManager(
        ContainerBuilder $container,
        Definition $decisionManagerDef,
        array &$visitedManagers = [],
    ): bool {
        if (
            $decisionManagerDef->getFactory() !== null
            || $decisionManagerDef->isSynthetic()
            || $decisionManagerDef->getMethodCalls() !== []
            || $decisionManagerDef->getConfigurator() !== null
            || $decisionManagerDef->getProperties() !== []
        ) {
            return true;
        }

        $args = $decisionManagerDef->getArguments();
        $votersArg = $args[0] ?? $args['$voters'] ?? $args['voters'] ?? null;
        $values = [];
        if ($votersArg instanceof TaggedIteratorArgument) {
            if ($votersArg->getTag() !== 'security.voter') {
                return true;
            }
        } elseif ($votersArg instanceof IteratorArgument) {
            $values = $votersArg->getValues();
        } elseif (is_array($votersArg)) {
            $values = $votersArg;
        } elseif ($votersArg instanceof Reference) {
            $innerRefId = (string) $votersArg;
            if (!isset($visitedManagers[$innerRefId])) {
                $visitedManagers[$innerRefId] = true;
                if ($this->inspectInnerDecisionManagerById($container, $innerRefId, $visitedManagers)) {
                    return true;
                }
            }
        } elseif ($votersArg !== null) {
            // Fail closed on inline voter iterator Definitions (e.g. RewindableGenerator) or unknown argument types.
            return true;
        }

        foreach ($values as $entry) {
            if ($this->isCustomVoterEntry($container, $entry)) {
                return true;
            }
        }

        foreach ($this->collectInnerServiceIds($decisionManagerDef) as $innerId) {
            if (isset($visitedManagers[$innerId])) {
                continue;
            }
            $visitedManagers[$innerId] = true;
            if ($this->inspectInnerDecisionManagerById($container, $innerId, $visitedManagers)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $visitedManagers
     */
    private function inspectInnerDecisionManagerById(
        ContainerBuilder $container,
        string $serviceId,
        array &$visitedManagers,
    ): bool {
        if (!$container->hasDefinition($serviceId) && !$container->hasAlias($serviceId)) {
            return false;
        }
        try {
            $innerDef = $container->findDefinition($serviceId);
        } catch (Throwable) {
            return true;
        }

        $visited = [$serviceId => true];
        if ($this->isCustomVoterOrDecorator($container, $innerDef, 'Symfony\\Component\\Security\\', $serviceId, $visited)) {
            return true;
        }

        return $this->hasUntaggedCustomVotersInDecisionManager($container, $innerDef, $visitedManagers);
    }

    private function isCustomVoterEntry(ContainerBuilder $container, mixed $entry): bool
    {
        if ($entry instanceof Reference) {
            $voterId = (string) $entry;
            if (!$container->hasDefinition($voterId) && !$container->hasAlias($voterId)) {
                return false;
            }
            try {
                $voterDef = $container->findDefinition($voterId);
            } catch (Throwable) {
                return true;
            }
            $visited = [$voterId => true];

            return $this->isCustomVoterOrDecorator($container, $voterDef, null, $voterId, $visited);
        }

        if ($entry instanceof Definition) {
            $visited = [];

            return $this->isCustomVoterOrDecorator($container, $entry, null, '', $visited);
        }

        // Fail closed on unrecognized voter entry types.
        return true;
    }

    /**
     * @param array<string, bool> $targets
     */
    private function decoratesAnyTarget(Definition $definition, array $targets): bool
    {
        $decorated = $definition->getDecoratedService();
        if (is_array($decorated) && is_string($decorated[0] ?? null) && isset($targets[$decorated[0]])) {
            return true;
        }

        foreach ($definition->getTag('container.decorator') as $tagAttrs) {
            if (is_array($tagAttrs) && is_string($tagAttrs['id'] ?? null) && isset($targets[$tagAttrs['id']])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, bool> $visited
     */
    private function isCustomVoterOrDecorator(
        ContainerBuilder $container,
        Definition $definition,
        ?string $expectedCorePrefix,
        string $serviceId,
        array &$visited,
    ): bool {
        if (
            $definition->getFactory() !== null
            || $definition->isSynthetic()
            || $definition->getMethodCalls() !== []
            || $definition->getConfigurator() !== null
            || $definition->getProperties() !== []
        ) {
            return true;
        }

        $resolvedClass = $this->resolveDefinitionClass($container, $definition, $serviceId);
        if ($resolvedClass === null) {
            return true;
        }

        $isAnonymous = str_contains($resolvedClass, "\0") || str_contains($resolvedClass, '@anonymous');
        $isCore = !$isAnonymous && ($expectedCorePrefix !== null
            ? (str_starts_with($resolvedClass, $expectedCorePrefix) || str_starts_with($resolvedClass, 'Symfony\\Bundle\\SecurityBundle\\'))
            : $this->isBuiltinVoterClass($resolvedClass));

        if (!$isCore) {
            if ($expectedCorePrefix === null && !$this->canCustomVoterSupportFileManager($resolvedClass, $definition)) {
                return false;
            }

            return true;
        }

        if (
            $expectedCorePrefix === null
            && $resolvedClass === 'Symfony\\Component\\Security\\Core\\Authorization\\Voter\\TraceableVoter'
            && $this->isWrappedTraceableVoterCustom($container, $definition, $visited)
        ) {
            return true;
        }

        foreach ($this->collectInnerServiceIds($definition) as $innerId) {
            if (isset($visited[$innerId])) {
                continue;
            }
            $visited[$innerId] = true;
            if (!$container->hasDefinition($innerId) && !$container->hasAlias($innerId)) {
                continue;
            }
            try {
                $innerDefinition = $container->findDefinition($innerId);
            } catch (Throwable) {
                return true;
            }
            if ($this->isCustomVoterOrDecorator($container, $innerDefinition, $expectedCorePrefix, $innerId, $visited)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unwraps Symfony's TraceableVoter to inspect the underlying voter Reference or inline Definition.
     *
     * @param array<string, bool> $visited
     */
    private function isWrappedTraceableVoterCustom(ContainerBuilder $container, Definition $definition, array &$visited): bool
    {
        $args = $definition->getArguments();
        $wrapped = $args[0] ?? $args['$voter'] ?? $args['voter'] ?? null;
        if ($wrapped instanceof Reference) {
            $wrappedId = (string) $wrapped;
            if (isset($visited[$wrappedId])) {
                return false;
            }
            $visited[$wrappedId] = true;
            if (!$container->hasDefinition($wrappedId) && !$container->hasAlias($wrappedId)) {
                return false;
            }
            try {
                $wrappedDef = $container->findDefinition($wrappedId);
            } catch (Throwable) {
                return true;
            }

            return $this->isCustomVoterOrDecorator($container, $wrappedDef, null, $wrappedId, $visited);
        }

        if ($wrapped instanceof Definition) {
            return $this->isCustomVoterOrDecorator($container, $wrapped, null, '', $visited);
        }

        return true;
    }

    private function resolveDefinitionClass(ContainerBuilder $container, Definition $definition, string $serviceId): ?string
    {
        $rawClass = $definition->getClass();
        $resolvedClass = is_string($rawClass) ? $container->getParameterBag()->resolveValue($rawClass) : null;
        if ((!is_string($resolvedClass) || $resolvedClass === '') && class_exists($serviceId)) {
            $resolvedClass = $serviceId;
        }

        if (!is_string($resolvedClass) || $resolvedClass === '') {
            return null;
        }

        return $resolvedClass;
    }

    /**
     * Collects inner service IDs both pre-DecoratorServicePass (getDecoratedService)
     * and post-DecoratorServicePass (innerServiceId / container.decorator tag).
     *
     * @return list<string>
     */
    private function collectInnerServiceIds(Definition $definition): array
    {
        $innerIds = [];

        $decorated = $definition->getDecoratedService();
        if (is_array($decorated) && is_string($decorated[0] ?? null) && $decorated[0] !== '') {
            $innerIds[$decorated[0]] = true;
        }

        if (is_string($definition->innerServiceId) && $definition->innerServiceId !== '') {
            $innerIds[$definition->innerServiceId] = true;
        }

        foreach ($definition->getTag('container.decorator') as $tagAttrs) {
            if (is_array($tagAttrs) && is_string($tagAttrs['inner'] ?? null) && $tagAttrs['inner'] !== '') {
                $innerIds[$tagAttrs['inner']] = true;
            }
        }

        return array_keys($innerIds);
    }

    private function isBuiltinVoterClass(string $className): bool
    {
        if (str_contains($className, "\0") || str_contains($className, '@anonymous')) {
            return false;
        }

        return $className === FileManagerVoter::class
            || str_starts_with($className, 'Symfony\\Component\\Security\\')
            || str_starts_with($className, 'Symfony\\Bundle\\SecurityBundle\\');
    }

    /**
     * Provably excludes unrelated application voters (e.g. entity/domain voters implementing
     * Symfony's `CacheableVoterInterface::supportsType()` or `supportsAttribute()`) that can
     * never vote on `FileManagerSubject` or any `FILE_MANAGER_*` attribute.
     *
     * Strictly fail-closed: returns `true` for unknown classes, non-cacheable voters, decorated/
     * argument-configured voters, voters with instance/static/dynamic properties, magic accessors,
     * constructor parameters, or any thrown Error/Exception.
     */
    private function canCustomVoterSupportFileManager(string $className, ?Definition $definition = null): bool
    {
        if (!class_exists($className) || !is_subclass_of($className, CacheableVoterInterface::class)) {
            return true;
        }

        if ($definition !== null && ($definition->getArguments() !== [] || $this->collectInnerServiceIds($definition) !== [])) {
            return true;
        }

        try {
            $reflection = new ReflectionClass($className);
            if ($reflection->isAbstract() || $reflection->isInterface() || !$this->isStatelessCacheableVoter($reflection)) {
                return true;
            }

            /** @var CacheableVoterInterface $probe */
            $probe = $reflection->newInstanceWithoutConstructor();
            if ($this->isExplicitlyDeclared($reflection, 'supportsType') && !$probe->supportsType(FileManagerSubject::class)) {
                return false;
            }

            if ($this->isExplicitlyDeclared($reflection, 'supportsAttribute')) {
                return $this->supportsAnyFileManagerAttribute($probe);
            }
        } catch (Throwable) {
            return true;
        }

        return true;
    }

    /**
     * Ensures the voter class hierarchy is completely stateless (no constructor parameters,
     * no magic property handlers, no static/instance properties, and no `#[AllowDynamicProperties]`),
     * so `newInstanceWithoutConstructor()` cannot skip injected configuration or state.
     *
     * @param ReflectionClass<CacheableVoterInterface> $reflection
     */
    private function isStatelessCacheableVoter(ReflectionClass $reflection): bool
    {
        $ctor = $reflection->getConstructor();
        if ($ctor !== null && $ctor->getNumberOfParameters() > 0) {
            return false;
        }
        if ($reflection->hasMethod('__get') || $reflection->hasMethod('__isset')) {
            return false;
        }

        $current = $reflection;
        while ($current !== false) {
            if ($current->getProperties() !== [] || $current->getAttributes(AllowDynamicProperties::class) !== []) {
                return false;
            }
            $current = $current->getParentClass();
        }

        return true;
    }

    /**
     * @param ReflectionClass<CacheableVoterInterface> $reflection
     */
    private function isExplicitlyDeclared(ReflectionClass $reflection, string $methodName): bool
    {
        if (!$reflection->hasMethod($methodName)) {
            return false;
        }

        return $reflection->getMethod($methodName)->getDeclaringClass()->getName() !== Voter::class;
    }

    private function supportsAnyFileManagerAttribute(CacheableVoterInterface $probe): bool
    {
        foreach (FileManagerPermissions::all() as $permission) {
            if ($probe->supportsAttribute($permission)) {
                return true;
            }
        }

        return false;
    }
}
