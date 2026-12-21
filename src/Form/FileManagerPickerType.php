<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Form;

use LiveUX\FileManagerBundle\Config\ConfigProviderInterface;
use LiveUX\FileManagerBundle\Security\FileSecurityGuard;
use LiveUX\FileManagerBundle\Security\PathNormalizer;
use LiveUX\FileManagerBundle\Service\MessageTranslator;
use LiveUX\FileManagerBundle\Service\RemoteUrlImporter;
use LiveUX\FileManagerBundle\Storage\VolumeRegistry;
use LiveUX\FileManagerBundle\Theme\FileManagerThemes;
use LiveUX\FileManagerBundle\Util\UnicodeHelper;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Exception\TransformationFailedException;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Symfony FormType for picking single or multiple (gallery) files via LiveUX FileManager.
 *
 * - multiple: false -> binds to ?string (URL or relative path)
 * - multiple: true  -> binds to list<string> (serialized as JSON in a hidden input)
 * - theme: null (inherits profile theme) | any built-in theme | 'unstyled' | any custom CSS theme name
 * - variant: 'compact' | 'card' | 'dropzone' | 'avatar' | 'input'
 * - template: optional custom Twig template path for 100% custom field markup
 */
final class FileManagerPickerType extends AbstractType implements ResetInterface
{
    public const array VARIANTS = ['compact', 'card', 'dropzone', 'avatar', 'input'];

    /** @var array<string, string> */
    private array $cachedThumbUrlByContext = [];

    /** @var array<string, string> */
    private array $previewUrlPrefixCache = [];

    /** @var array<string, list<string>> */
    private array $profileUrlPrefixesCache = [];

    /** @var array<string, array<string, string>> */
    private array $translatedLabelsCache = [];

    /** @var array<string, bool> */
    private array $emitThumbUrlCache = [];

    /** @var array<string, ?\LiveUX\FileManagerBundle\Config\ProfileConfig> */
    private array $profileConfigCache = [];

    private static ?PathNormalizer $sharedPathNormalizer = null;
    private static ?FileSecurityGuard $sharedSecurityGuard = null;

    public function __construct(
        private readonly ?ConfigProviderInterface $configProvider = null,
        private readonly ?MessageTranslator $messageTranslator = null,
        private readonly ?VolumeRegistry $volumeRegistry = null,
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    public function reset(): void
    {
        $this->cachedThumbUrlByContext = [];
        $this->previewUrlPrefixCache = [];
        $this->profileUrlPrefixesCache = [];
        $this->translatedLabelsCache = [];
        $this->emitThumbUrlCache = [];
        $this->profileConfigCache = [];
        self::$sharedPathNormalizer?->reset();
        self::$sharedSecurityGuard?->reset();
    }

    private static function sharedPathNormalizer(): PathNormalizer
    {
        return self::$sharedPathNormalizer ??= new PathNormalizer();
    }

    private static function sharedSecurityGuard(): FileSecurityGuard
    {
        return self::$sharedSecurityGuard ??= new FileSecurityGuard();
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $isMultiple = $options['multiple'] === true;
        $maxFiles = $isMultiple && is_int($options['max_files']) && $options['max_files'] > 0 ? $options['max_files'] : null;
        $hardItemCap = max(500, ($maxFiles ?? 0) + 1);

        // Symfony UX LiveCollectionTrait::addCollectionItem() initializes new items as `[]`.
        // Normalize empty arrays cleanly so FileManagerPickerType works directly as a LiveCollectionType entry_type.
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event) use ($isMultiple, $hardItemCap): void {
            $data = $event->getData();
            if ($data === []) {
                $event->setData($isMultiple ? '[]' : '');
            } elseif ($isMultiple && is_array($data)) {
                if (count($data) > $hardItemCap) {
                    $event->setData('__liveux_fm_invalid_payload__');

                    return;
                }
                $filtered = [];
                $totalBytes = 0;
                foreach ($data as $item) {
                    if ($item === null || $item === '') {
                        continue;
                    }
                    if (!is_string($item) || !mb_check_encoding($item, 'UTF-8')) {
                        // Preserve malformed/non-UTF-8 array submissions as invalid payload instead of silently wiping to `[]`.
                        $event->setData('__liveux_fm_invalid_payload__');

                        return;
                    }
                    $totalBytes += strlen($item);
                    if ($totalBytes > 262144) {
                        $event->setData('__liveux_fm_invalid_payload__');

                        return;
                    }
                    $filtered[] = $item;
                }
                $encoded = json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $event->setData(is_string($encoded) ? $encoded : '__liveux_fm_invalid_payload__');
            }
        });

        // Server-side value validation: a tampered POST must never persist `javascript:` / `data:` / `//host` / `..` / `%2e%2e` references.
        $translator = $this->messageTranslator;
        $returnType = is_string($options['return_type']) ? $options['return_type'] : 'url';
        $profileName = is_string($options['profile']) ? $options['profile'] : 'default';
        $explicitLocale = is_string($options['locale']) ? $options['locale'] : null;

        if ($maxFiles !== null) {
            $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($maxFiles, $translator, $profileName, $explicitLocale): void {
                $data = $event->getForm()->getData();
                if (is_array($data) && count($data) > $maxFiles) {
                    $profileConfig = $this->tryGetProfileConfig($profileName);
                    $locale = $this->resolveLocale($profileName, $explicitLocale, $profileConfig);
                    $message = $translator !== null
                        ? $translator->trans('errors.picker_max_files', ['%limit%' => $maxFiles], $locale, sprintf('You may select at most %d file(s).', $maxFiles))
                        : sprintf('You may select at most %d file(s).', $maxFiles);
                    $event->getForm()->addError(new FormError(
                        $message,
                        'errors.picker_max_files',
                        ['%limit%' => $maxFiles],
                    ));
                }
            });
        }

        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($translator, $profileName, $explicitLocale, $returnType, $maxFiles): void {
            $data = $event->getForm()->getData();
            if ($maxFiles !== null && is_array($data) && count($data) > $maxFiles) {
                return;
            }
            $profileConfig = $this->tryGetProfileConfig($profileName);
            $missingConfiguredProfile = $this->configProvider !== null && $profileConfig === null;
            $volumeUrlPrefixes = null;
            $seen = [];
            foreach (is_array($data) ? $data : [$data] as $value) {
                if (!is_string($value) || $value === '' || isset($seen[$value])) {
                    continue;
                }
                $seen[$value] = true;
                $volumeUrlPrefixes ??= $this->collectProfileUrlPrefixes($profileConfig);
                if (!$missingConfiguredProfile && self::isSafePickerValueForProfile($value, $returnType, $profileConfig, $volumeUrlPrefixes)) {
                    continue;
                }

                $validationLocale = $this->resolveLocale($profileName, $explicitLocale, $profileConfig);
                $message = $translator !== null
                    ? $translator->trans('errors.picker_invalid_value', [], $validationLocale, 'The selected file reference is not valid.')
                    : 'The selected file reference is not valid.';
                $event->getForm()->addError(new FormError($message, 'errors.picker_invalid_value'));

                return;
            }
        });

        if ($isMultiple) {
            $builder->addModelTransformer(new CallbackTransformer(
                static function (mixed $value): string {
                    if (is_array($value)) {
                        $filtered = array_values(array_filter($value, static fn (mixed $v): bool => is_string($v) && $v !== ''));

                        return json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
                    }

                    if (is_string($value) && $value !== '') {
                        $decoded = json_decode($value, true, 8);
                        if (is_array($decoded)) {
                            $filtered = array_values(array_filter($decoded, static fn (mixed $v): bool => is_string($v) && $v !== ''));

                            return json_encode($filtered, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
                        }

                        return json_encode([$value], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '[]';
                    }

                    return '[]';
                },
                static function (mixed $value) use ($hardItemCap): array {
                    if (is_array($value)) {
                        if (count($value) > $hardItemCap) {
                            throw new TransformationFailedException('Multiple picker payload exceeds maximum allowed item count.');
                        }

                        return array_values(array_filter($value, static fn (mixed $v): bool => is_string($v) && $v !== ''));
                    }

                    if (!is_string($value) || trim($value) === '') {
                        return [];
                    }

                    if (strlen($value) > 262144) {
                        throw new TransformationFailedException('Multiple picker JSON payload exceeds maximum allowed size.');
                    }

                    $decoded = json_decode($value, true, 8);
                    if (!is_array($decoded)) {
                        throw new TransformationFailedException('Malformed JSON payload submitted to multiple file picker.');
                    }

                    if (count($decoded) > $hardItemCap) {
                        throw new TransformationFailedException('Multiple picker JSON payload exceeds maximum allowed item count.');
                    }

                    foreach ($decoded as $item) {
                        if (!is_string($item) && $item !== null) {
                            throw new TransformationFailedException('Invalid item type inside multiple file picker payload.');
                        }
                    }

                    return array_values(array_filter($decoded, static fn (mixed $v): bool => is_string($v) && $v !== ''));
                },
            ));
        }
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $profileName = (string) $options['profile'];
        $profileConfig = $this->tryGetProfileConfig($profileName);
        $resolvedTheme = $this->resolveTheme($options['theme'], $profileName, $profileConfig);

        $view->vars['profile'] = $options['profile'];
        $view->vars['volume'] = $options['volume'];
        $view->vars['multiple'] = $options['multiple'];
        $view->vars['max_files'] = $options['max_files'];
        $view->vars['mode'] = $options['mode'];
        $view->vars['position'] = $options['position'];
        $view->vars['mobile_mode'] = $this->resolveMobileDialogMode(
            is_string($options['mobile_mode']) ? $options['mobile_mode'] : null,
            $profileName,
            $profileConfig,
        );
        $view->vars['return_type'] = $options['return_type'];
        $view->vars['preview'] = $options['preview'];
        $view->vars['button_label'] = $options['button_label'];
        $view->vars['placeholder'] = $options['placeholder'];
        $view->vars['theme'] = $resolvedTheme;
        $view->vars['color_scheme'] = $this->resolveColorScheme(
            is_string($options['color_scheme']) ? $options['color_scheme'] : null,
            $profileName,
            $profileConfig,
        );
        $view->vars['variant'] = $options['variant'];
        $view->vars['template'] = $options['template'];
        $resolvedLocale = $this->resolveLocale(
            $profileName,
            is_string($options['locale']) ? $options['locale'] : null,
            $profileConfig,
        );
        $view->vars['locale'] = $resolvedLocale;
        $view->vars['bcp47_locale'] = MessageTranslator::toBcp47($resolvedLocale);
        $view->vars['is_rtl'] = MessageTranslator::isRtlLocale($resolvedLocale);
        $previewEnabled = $options['preview'] === true;
        $hasCustomTemplate = $options['template'] !== null && $options['template'] !== '';
        $needsPreviewEndpoints = $previewEnabled && ($hasCustomTemplate || $options['variant'] !== 'input');
        $volumeName = is_string($options['volume']) ? $options['volume'] : null;
        $previewUrlPrefix = $needsPreviewEndpoints
            ? $this->resolvePreviewUrlPrefix($profileName, $volumeName, $profileConfig)
            : '';
        $view->vars['preview_url_prefix'] = $previewUrlPrefix;
        $view->vars['thumb_url'] = $needsPreviewEndpoints && $this->shouldEmitThumbEndpointUrl($profileName, $volumeName, $previewUrlPrefix, (string) $options['return_type'], $profileConfig)
            ? $this->resolveThumbEndpointUrl()
            : '';

        if ($this->messageTranslator !== null) {
            $isMultiple = $options['multiple'] === true;
            $needsFileLabel = $hasCustomTemplate || (string) $options['variant'] !== 'input';
            $needsBtnLabel = $options['button_label'] === null || $options['button_label'] === '';
            $needsPlaceholder = $options['placeholder'] === null || $options['placeholder'] === '';
            $localeKey = $resolvedLocale ?? '';
            if (!isset($this->translatedLabelsCache[$localeKey])) {
                $this->translatedLabelsCache[$localeKey] = $this->messageTranslator->transMany([
                    'picker.select',
                    'picker.placeholder',
                    'picker.clear',
                    'picker.remove',
                    'pagination.prev',
                    'pagination.next',
                    'ui.file_label',
                ], $resolvedLocale);
            }
            $translated = $this->translatedLabelsCache[$localeKey];

            $view->vars['resolved_button_label'] = !$needsBtnLabel
                ? (string) $options['button_label']
                : ($translated['picker.select'] ?? 'Select');
            $view->vars['resolved_placeholder'] = !$needsPlaceholder
                ? (string) $options['placeholder']
                : ($translated['picker.placeholder'] ?? 'No file selected…');
            $view->vars['resolved_clear_label'] = !$isMultiple ? ($translated['picker.clear'] ?? 'Clear') : '';
            $view->vars['resolved_remove_label'] = $isMultiple ? ($translated['picker.remove'] ?? 'Remove') : '';
            $view->vars['resolved_file_label'] = $needsFileLabel
                ? ($translated['ui.file_label'] ?? 'FILE')
                : 'FILE';
            $view->vars['resolved_move_prev_label'] = $isMultiple ? ($translated['pagination.prev'] ?? 'Previous') : 'Previous';
            $view->vars['resolved_move_next_label'] = $isMultiple ? ($translated['pagination.next'] ?? 'Next') : 'Next';
            $maxFiles = is_int($options['max_files']) && $options['max_files'] > 0 ? $options['max_files'] : null;
            $view->vars['resolved_max_label'] = ($isMultiple && $maxFiles !== null)
                ? $this->messageTranslator->trans('picker.max', ['%max%' => $maxFiles], $resolvedLocale, sprintf('Max %d', $maxFiles))
                : '';
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'profile' => 'default',
            'volume' => null,
            'locale' => null,
            'multiple' => false,
            'max_files' => null,
            'mode' => 'modal',
            'position' => 'end',
            'mobile_mode' => null,
            'return_type' => 'url',
            'preview' => true,
            'button_label' => null,
            'placeholder' => null,
            'theme' => null,
            'color_scheme' => null,
            'variant' => 'compact',
            'template' => null,
            'required' => false,
        ]);

        $resolver->setAllowedTypes('profile', 'string');
        $resolver->setAllowedTypes('volume', ['null', 'string']);
        $resolver->setAllowedTypes('locale', ['null', 'string']);
        $resolver->setAllowedTypes('multiple', 'bool');
        $resolver->setAllowedTypes('max_files', ['null', 'int']);
        $resolver->setNormalizer('max_files', static fn (mixed $options, mixed $value): ?int => is_int($value) && $value > 0 ? $value : null);
        $resolver->setAllowedValues('mode', ['modal', 'offcanvas']);
        $resolver->setAllowedValues('position', ['start', 'end', 'top', 'bottom']);
        $resolver->setAllowedValues('mobile_mode', [null, 'auto', 'fullscreen', 'sheet']);
        $resolver->setAllowedValues('return_type', ['url', 'path']);
        $resolver->setAllowedTypes('preview', 'bool');
        $resolver->setAllowedTypes('button_label', ['null', 'string']);
        $resolver->setAllowedTypes('placeholder', ['null', 'string']);
        $resolver->setAllowedTypes('template', ['null', 'string']);
        $resolver->setAllowedValues('theme', static fn (mixed $v): bool => $v === null || (is_string($v) && FileManagerThemes::isSafeThemeToken($v)));
        $resolver->setAllowedValues('color_scheme', [null, 'auto', 'light', 'dark']);
        $resolver->setAllowedValues('variant', self::VARIANTS);
    }

    public function getParent(): string
    {
        return TextType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'liveux_file_manager_picker';
    }

    /**
     * Collects all configured public URL prefixes (profile + attached named volumes) so custom
     * single-segment trash directories under named volume prefixes cannot bypass validation.
     *
     * @return list<string>
     */
    private function collectProfileUrlPrefixes(?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile): array
    {
        if ($profile === null) {
            return [];
        }

        $scopeKey = $profile->name . "\0" . ($this->volumeRegistry?->getDynamicScopeKey($profile) ?? '');
        if (isset($this->profileUrlPrefixesCache[$scopeKey])) {
            return $this->profileUrlPrefixesCache[$scopeKey];
        }

        $prefixes = [];
        $addPrefix = static function (?string $raw) use (&$prefixes): void {
            if (!is_string($raw) || trim($raw) === '') {
                return;
            }
            $trimmed = trim($raw);
            $prefixPath = preg_match('#^https?://#i', $trimmed) === 1
                ? (string) (parse_url($trimmed, PHP_URL_PATH) ?? '')
                : $trimmed;
            $clean = trim($prefixPath, '/');
            if ($clean !== '' && !in_array($clean, $prefixes, true)) {
                $prefixes[] = $clean;
            }
        };

        $addPrefix($profile->urlPrefix);

        if ($this->volumeRegistry !== null) {
            try {
                foreach ($this->volumeRegistry->getVolumesForProfile($profile) as $vol) {
                    $addPrefix($vol->urlPrefix);
                }
            } catch (Throwable) {
            }
        } elseif ($this->configProvider !== null) {
            foreach ($profile->volumes as $volName) {
                try {
                    if ($this->configProvider->hasVolume($volName)) {
                        $addPrefix($this->configProvider->getVolume($volName)->urlPrefix);
                    }
                } catch (Throwable) {
                }
            }
        }

        if (count($this->profileUrlPrefixesCache) >= 64) {
            $this->profileUrlPrefixesCache = array_slice($this->profileUrlPrefixesCache, -32, null, true);
        }

        return $this->profileUrlPrefixesCache[$scopeKey] = $prefixes;
    }

    /**
     * @param list<string> $volumeUrlPrefixes
     */
    private static function isSafePickerValueForProfile(
        string $value,
        string $returnType,
        ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
        array $volumeUrlPrefixes = [],
    ): bool {
        if (!self::isSafePickerValue($value, $returnType)) {
            return false;
        }

        if ($profile === null) {
            return true;
        }

        $normalizer = self::sharedPathNormalizer();
        $guard = self::sharedSecurityGuard();

        if ($returnType === 'path') {
            try {
                $cleanPath = $normalizer->normalize($value);
                $guard->assertAccessiblePath($cleanPath, $profile);
            } catch (Throwable) {
                return false;
            }

            return true;
        }

        return self::isUrlAccessibleForProfile($value, $profile, $normalizer, $guard, $volumeUrlPrefixes);
    }

    /**
     * @param list<string> $volumeUrlPrefixes
     */
    private static function isUrlAccessibleForProfile(
        string $value,
        \LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
        PathNormalizer $normalizer,
        FileSecurityGuard $guard,
        array $volumeUrlPrefixes = [],
    ): bool {
        $withoutFragment = explode('#', $value, 2)[0];
        $parts = explode('?', $withoutFragment, 2);
        $rawQuery = $parts[1] ?? '';

        if ($rawQuery !== '') {
            $qPaths = self::extractQueryPathParams($rawQuery);
            if ($qPaths === null) {
                return false;
            }
            foreach ($qPaths as $qPath) {
                $candidatesQ = self::decodeUrlCandidates(str_replace('+', ' ', $qPath));
                if ($candidatesQ === null) {
                    return false;
                }
                foreach ($candidatesQ as $candidateQ) {
                    $trimmedQ = trim($candidateQ);
                    if ($trimmedQ === '') {
                        continue;
                    }
                    try {
                        $cleanQ = $normalizer->normalize($trimmedQ);
                        if ($cleanQ !== '') {
                            if (!self::areUrlPathSegmentsSafe($cleanQ)) {
                                return false;
                            }
                            $guard->assertAccessiblePath($cleanQ, $profile);
                            $leafQ = PathNormalizer::basenameUtf8($cleanQ);
                            if ($leafQ !== '') {
                                $guard->assertSafeFilename($leafQ);
                            }
                        }
                    } catch (Throwable) {
                        return false;
                    }
                }
            }
        }

        $rawBase = $parts[0];
        if (preg_match('#^https?://#i', $rawBase) === 1) {
            $urlPath = parse_url($rawBase, PHP_URL_PATH);
            if ($urlPath === false) {
                return false;
            }
        } else {
            $urlPath = $rawBase;
        }
        if (is_string($urlPath) && $urlPath !== '') {
            $candidatePrefixes = self::collectCandidatePrefixes($profile, $volumeUrlPrefixes);
            $decodedPathCandidates = self::decodeUrlCandidates($urlPath);
            if ($decodedPathCandidates === null) {
                return false;
            }
            $hasSinglePrefix = true;
            foreach ($candidatePrefixes as $outerPrefix) {
                $outerSlash = $outerPrefix . '/';
                foreach ($candidatePrefixes as $innerPrefix) {
                    if ($innerPrefix !== $outerPrefix && str_starts_with($innerPrefix, $outerSlash)) {
                        $hasSinglePrefix = false;
                        break 2;
                    }
                }
            }
            foreach ($decodedPathCandidates as $candidatePath) {
                $decodedPath = trim($candidatePath, '/');
                if ($decodedPath === '') {
                    continue;
                }
                try {
                    $cleanUrlPath = $normalizer->normalize($decodedPath);
                    if ($cleanUrlPath !== '') {
                        $guard->assertAccessiblePath($cleanUrlPath, $profile);
                        $matchedConfiguredPrefix = false;
                        foreach ($candidatePrefixes as $cleanPrefix) {
                            $stripped = self::stripKnownPrefixPath($cleanUrlPath, $cleanPrefix);
                            if ($stripped !== null) {
                                $matchedConfiguredPrefix = true;
                                if ($stripped !== '' && $stripped !== $cleanUrlPath) {
                                    $guard->assertAccessiblePath($stripped, $profile);
                                }
                            }
                        }
                        self::assertNoNestedTrashInUrlPath($cleanUrlPath, $profile, $guard, $matchedConfiguredPrefix && $hasSinglePrefix);
                    }
                } catch (Throwable) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Produces unique percent-decoded candidates up to a bounded fixpoint (6 rounds).
     * Returns null when the input still mutates after 6 rounds (deep nested encoding attack).
     *
     * @return list<string>|null
     */
    private static function decodeUrlCandidates(string $raw, int $maxRounds = 6): ?array
    {
        $seen = [$raw => true];
        $current = $raw;
        for ($round = 0; $round < $maxRounds; ++$round) {
            if (!str_contains($current, '%')) {
                break;
            }
            $next = rawurldecode($current);
            if ($next === $current) {
                break;
            }
            $seen[$next] = true;
            $current = $next;
        }
        if (str_contains($current, '%') && rawurldecode($current) !== $current) {
            return null;
        }

        return array_keys($seen);
    }

    /**
     * @param list<string> $volumeUrlPrefixes
     *
     * @return list<string>
     */
    private static function collectCandidatePrefixes(
        \LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
        array $volumeUrlPrefixes,
    ): array {
        $prefixes = $volumeUrlPrefixes;
        $rawPrefix = $profile->urlPrefix;
        if (is_string($rawPrefix) && trim($rawPrefix) !== '') {
            $trimmed = trim($rawPrefix);
            $prefixPath = preg_match('#^https?://#i', $trimmed) === 1
                ? (string) (parse_url($trimmed, PHP_URL_PATH) ?? '')
                : $trimmed;
            $cleanPrefix = trim($prefixPath, '/');
            if ($cleanPrefix !== '' && !in_array($cleanPrefix, $prefixes, true)) {
                $prefixes[] = $cleanPrefix;
            }
        }

        return $prefixes;
    }

    private static function stripKnownPrefixPath(string $cleanUrlPath, string $cleanPrefix): ?string
    {
        if ($cleanPrefix === '') {
            return null;
        }
        if ($cleanUrlPath === $cleanPrefix) {
            return '';
        }
        if (str_starts_with($cleanUrlPath, $cleanPrefix . '/')) {
            return substr($cleanUrlPath, strlen($cleanPrefix) + 1);
        }

        return null;
    }

    private static function assertNoNestedTrashInUrlPath(
        string $cleanUrlPath,
        \LiveUX\FileManagerBundle\Config\ProfileConfig $profile,
        FileSecurityGuard $guard,
        bool $matchedConfiguredPrefix = false,
    ): void {
        $rawTrash = is_string($profile->trash['directory'] ?? null) ? $profile->trash['directory'] : '.trash';
        $trashClean = trim(str_replace('\\', '/', UnicodeHelper::trimSpaces($rawTrash)), '/');
        if ($trashClean === '') {
            return;
        }

        // If a known profile/volume URL prefix already matched and trash is a single-segment directory,
        // the exact volume-relative path was already validated above (avoiding false positives on nested user folders).
        if (!str_contains($trashClean, '/') && $matchedConfiguredPrefix) {
            return;
        }

        // For nested custom trash directories (e.g. `system/trash`) or unmatched volume URL prefixes
        // (e.g. `/media/recycle/secret.jpg`), verify every suffix subpath against assertAccessiblePath().
        $segments = explode('/', $cleanUrlPath);
        $count = count($segments);
        for ($i = 1; $i < $count; ++$i) {
            $suffix = implode('/', array_slice($segments, $i));
            if ($suffix !== '') {
                $guard->assertAccessiblePath($suffix, $profile);
            }
        }
    }

    private static function isSafePickerValue(
        string $value,
        string $returnType = 'url',
    ): bool {
        $normalizer = self::sharedPathNormalizer();
        $guard = self::sharedSecurityGuard();
        $isPureAscii = UnicodeHelper::isPrintableAscii($value);
        if ($isPureAscii) {
            if (strlen($value) > 2048) {
                return false;
            }
        } elseif (UnicodeHelper::hasForbiddenControls($value) || mb_strlen($value, 'UTF-8') > 2048) {
            return false;
        }

        if (str_contains($value, '%')) {
            $decodedCandidates = self::decodeUrlCandidates($value);
            if ($decodedCandidates === null) {
                return false;
            }
            foreach ($decodedCandidates as $decodedCandidate) {
                if (
                    (mb_check_encoding($decodedCandidate, 'UTF-8') && UnicodeHelper::hasForbiddenControls($decodedCandidate))
                    || preg_match('/[\x00-\x1F\x7F]/', $decodedCandidate) === 1
                ) {
                    return false;
                }
            }
        }

        $normalized = ($isPureAscii && !str_contains($value, ' '))
            ? $value
            : preg_replace('/[\x00-\x20\x7F\p{Z}\p{Cf}]+/u', '', $value);
        if ($normalized === null || $normalized === '') {
            return false;
        }

        if (str_starts_with($normalized, '//') || str_starts_with($normalized, '\\') || str_starts_with($normalized, '/\\')) {
            return false;
        }

        if ($returnType === 'path') {
            if (
                str_starts_with($normalized, '/')
                || str_contains($value, '?')
                || str_contains($value, '#')
                || preg_match('/[\x{FF0F}\x{2215}\x{2044}\x{FF3C}]/u', $value) === 1
                || preg_match('/%(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|2e)|%25(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|2e)/i', $value) === 1
                || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $normalized) === 1
            ) {
                return false;
            }

            try {
                $cleanPath = $normalizer->normalize($value);
                if ($cleanPath === '') {
                    return false;
                }
                foreach (explode('/', $cleanPath) as $seg) {
                    $foldedLower = mb_strtolower(
                        UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($seg))),
                        'UTF-8',
                    );
                    if ($foldedLower === '' || $foldedLower === '.trash' || str_starts_with($foldedLower, '.')) {
                        return false;
                    }
                }
                $guard->assertSafeFilename(PathNormalizer::basenameUtf8($cleanPath));

                return true;
            } catch (Throwable) {
                return false;
            }
        }

        // Any explicit scheme must be plain http(s) without leading Unicode/invisible filler smuggling;
        // javascript:, data:, vbscript:, file:, etc. are rejected.
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $normalized) === 1) {
            if (preg_match('#^https?://#i', $normalized) !== 1 || preg_match('#^https?://#i', ltrim($value)) !== 1) {
                return false;
            }
            if (!self::isSafeHttpPickerUrl($value)) {
                return false;
            }
        }

        if (preg_match('/%25(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|2e)/i', $value) === 1) {
            return false;
        }

        $rawNoHash = explode('#', $value, 2)[0];
        $rawParts = explode('?', $rawNoHash, 2);
        $rawBase = $rawParts[0];
        $rawQuery = $rawParts[1] ?? '';

        if (preg_match('#^https?://#i', $rawBase) === 1) {
            $parsedRawPath = parse_url($rawBase, PHP_URL_PATH);
            if ($parsedRawPath === false) {
                return false;
            }
            $rawUrlPath = is_string($parsedRawPath) ? $parsedRawPath : '';
        } else {
            $rawUrlPath = $rawBase;
        }

        if ($rawUrlPath !== '' && !self::areUrlPathSegmentsSafe($rawUrlPath)) {
            return false;
        }

        $decodedPathAll = self::decodeUrlCandidates($rawUrlPath);
        if ($decodedPathAll === null) {
            return false;
        }
        $pathCandidates = count($decodedPathAll) > 1 ? array_slice($decodedPathAll, 1) : $decodedPathAll;

        foreach ($pathCandidates as $candidatePath) {
            // Allow encoded %23 ('#') in filenames, but reject encoded query delimiter '?' (%3F).
            if (str_contains($candidatePath, '?')) {
                return false;
            }
            $normalizedPath = preg_replace('/[\x00-\x20\x7F\p{Z}\p{Cf}]+/u', '', $candidatePath);
            if ($normalizedPath === null) {
                return false;
            }
            if ($rawUrlPath !== '' && $normalizedPath === '') {
                return false;
            }
            if (
                str_starts_with($normalizedPath, '//')
                || str_starts_with($normalizedPath, '/\\')
                || str_starts_with($normalizedPath, '\\')
                || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $normalizedPath) === 1
            ) {
                return false;
            }
            if (!self::isSafeUrlPathCandidate($candidatePath, $guard, $candidatePath === $rawUrlPath && $rawUrlPath !== '')) {
                return false;
            }
        }

        if ($rawQuery !== '' && !self::isSafeUrlQueryCandidate($rawQuery, $guard)) {
            return false;
        }

        return true;
    }

    private static function isSafeUrlPathCandidate(
        string $urlPath,
        FileSecurityGuard $guard,
        bool $segmentsAlreadyChecked = false,
    ): bool {
        if (!$segmentsAlreadyChecked && !self::areUrlPathSegmentsSafe($urlPath)) {
            return false;
        }

        $baseLeaf = PathNormalizer::basenameUtf8($urlPath);
        $foldedLeaf = UnicodeHelper::foldDotEquivalents($baseLeaf);
        $leafExt = PathNormalizer::extensionUtf8($foldedLeaf);
        if ($leafExt !== '' && in_array($leafExt, FileSecurityGuard::BLOCKED_EXTENSIONS, true)) {
            return false;
        }

        if ($baseLeaf !== '') {
            try {
                $guard->assertSafeFilename($baseLeaf);
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }

    private static function isSafeUrlQueryCandidate(
        string $rawQuery,
        FileSecurityGuard $guard,
    ): bool {
        $pathValues = self::extractQueryPathParams($rawQuery);
        if ($pathValues === null || count($pathValues) > 1) {
            // Reject array-syntax path[]=... and HTTP Parameter Pollution (duplicate path= / %70ath= parameters).
            return false;
        }

        foreach ($pathValues as $rawQPath) {
            $spaceNormalizedQPath = str_replace('+', ' ', $rawQPath);
            if (!self::areUrlPathSegmentsSafe($rawQPath) || !self::areUrlPathSegmentsSafe($spaceNormalizedQPath)) {
                return false;
            }
            $qPath = rawurldecode($spaceNormalizedQPath);
            if (trim($qPath) === '') {
                continue;
            }

            $candidatesQ = self::decodeUrlCandidates($spaceNormalizedQPath);
            if ($candidatesQ === null) {
                return false;
            }
            $seenQ = [];
            foreach ($candidatesQ as $candidateQPath) {
                if (isset($seenQ[$candidateQPath])) {
                    continue;
                }
                $seenQ[$candidateQPath] = true;
                if (!self::areUrlPathSegmentsSafe($candidateQPath)) {
                    return false;
                }
                $leaf = PathNormalizer::basenameUtf8($candidateQPath);
                if ($leaf !== '') {
                    try {
                        $guard->assertSafeFilename($leaf);
                    } catch (Throwable) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @return ?list<string> Null when array syntax (`path[]=...` / `+path[]=...`) or PHP key-mangling HPP is present.
     */
    private static function extractQueryPathParams(string $rawQuery): ?array
    {
        return PathNormalizer::extractQueryPathValues($rawQuery);
    }

    private static function areUrlPathSegmentsSafe(string $path): bool
    {
        foreach (preg_split('#[/\\\\]#', $path) ?: [] as $segment) {
            $trimmedSeg = trim($segment);
            if ($trimmedSeg === '') {
                continue;
            }
            if (UnicodeHelper::isPrintableAscii($trimmedSeg)) {
                $foldedSeg = strtolower(str_replace(' ', '', $trimmedSeg));
                if (
                    $foldedSeg === ''
                    || $foldedSeg[0] === '.'
                    || FileSecurityGuard::isBlockedFilenameSegment(rtrim($foldedSeg, '. '))
                ) {
                    return false;
                }
                continue;
            }
            if (
                !mb_check_encoding($trimmedSeg, 'UTF-8')
                || $trimmedSeg === '.'
                || $trimmedSeg === '..'
                || preg_match('/[\x{FF0F}\x{2215}\x{2044}\x{FF3C}]/u', $trimmedSeg) !== 0
            ) {
                return false;
            }
            $foldedSeg = mb_strtolower(UnicodeHelper::foldDotEquivalents(UnicodeHelper::visibleSkeleton(UnicodeHelper::toNfkc($trimmedSeg))), 'UTF-8');
            if (
                $foldedSeg === ''
                || $foldedSeg === '.'
                || $foldedSeg === '..'
                || $foldedSeg === '.trash'
                || str_starts_with($foldedSeg, '.')
                || FileSecurityGuard::isBlockedFilenameSegment(rtrim($foldedSeg, '. '))
            ) {
                return false;
            }
        }

        return true;
    }

    private static function isSafeHttpPickerUrl(string $url): bool
    {
        $beforeQuery = explode('?', explode('#', $url, 2)[0], 2)[0];
        if (str_contains($beforeQuery, '\\')) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower(rtrim((string) ($parts['host'] ?? ''), '.'));

        return RemoteUrlImporter::isSafeRemoteHostLiteral($host);
    }

    private function tryGetProfileConfig(string $profileName): ?\LiveUX\FileManagerBundle\Config\ProfileConfig
    {
        if ($this->configProvider === null) {
            return null;
        }
        if (array_key_exists($profileName, $this->profileConfigCache)) {
            return $this->profileConfigCache[$profileName];
        }

        try {
            return $this->profileConfigCache[$profileName] = $this->configProvider->getProfile($profileName);
        } catch (Throwable) {
            return $this->profileConfigCache[$profileName] = null;
        }
    }

    private function resolveTheme(mixed $explicitTheme, string $profileName, ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null): string
    {
        if (is_string($explicitTheme) && FileManagerThemes::isSafeThemeToken($explicitTheme)) {
            return trim($explicitTheme);
        }

        $profile ??= $this->tryGetProfileConfig($profileName);
        if ($profile !== null && FileManagerThemes::isSafeThemeToken($profile->theme)) {
            return trim($profile->theme);
        }

        return 'bootstrap5';
    }

    private function resolveColorScheme(?string $explicitScheme, string $profileName, ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null): string
    {
        if (is_string($explicitScheme) && in_array($explicitScheme, ['auto', 'light', 'dark'], true)) {
            return $explicitScheme;
        }

        $profile ??= $this->tryGetProfileConfig($profileName);
        $scheme = $profile?->ui['color_scheme'] ?? null;
        if (is_string($scheme) && in_array($scheme, ['auto', 'light', 'dark'], true)) {
            return $scheme;
        }

        return 'auto';
    }

    private function resolveMobileDialogMode(?string $explicitMode, string $profileName, ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null): string
    {
        if (is_string($explicitMode) && in_array($explicitMode, ['auto', 'fullscreen', 'sheet'], true)) {
            return $explicitMode;
        }

        $profile ??= $this->tryGetProfileConfig($profileName);
        $mode = $profile?->ui['mobile_dialog_mode'] ?? 'auto';
        if (is_string($mode) && in_array($mode, ['auto', 'fullscreen', 'sheet'], true)) {
            return $mode;
        }

        return 'auto';
    }

    private function resolveLocale(string $profileName, ?string $explicitLocale = null, ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null): ?string
    {
        if ($explicitLocale !== null && MessageTranslator::isValidLocaleString($explicitLocale)) {
            return trim($explicitLocale);
        }

        $profile ??= $this->tryGetProfileConfig($profileName);
        $locale = $profile?->locale;
        if (is_string($locale) && MessageTranslator::isValidLocaleString($locale)) {
            return trim($locale);
        }

        $translatorLocale = $this->translator?->getLocale();
        if (is_string($translatorLocale) && MessageTranslator::isValidLocaleString($translatorLocale)) {
            return trim($translatorLocale);
        }

        return null;
    }

    private function shouldEmitThumbEndpointUrl(
        string $profileName,
        ?string $volumeName,
        string $previewUrlPrefix,
        string $returnType,
        ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null,
    ): bool {
        if ($previewUrlPrefix === '' || $this->configProvider === null) {
            return true;
        }

        $cacheKey = $profileName . '|' . ($volumeName ?? '') . '|' . $returnType;
        if (isset($this->emitThumbUrlCache[$cacheKey])) {
            return $this->emitThumbUrlCache[$cacheKey];
        }

        try {
            $profile ??= $this->configProvider->getProfile($profileName);
            if ($profile->isThumbnailEnabled()) {
                return $this->emitThumbUrlCache[$cacheKey] = true;
            }
            // Keep thumb_url when return_type is 'path' (relative .svg previews still sanitize via /thumb)
            // or when a multi-volume profile with unspecified volume also attaches a private volume.
            if ($returnType === 'path') {
                return $this->emitThumbUrlCache[$cacheKey] = true;
            }
            if (($volumeName === null || $volumeName === '') && count($profile->volumes) > 1) {
                foreach ($profile->volumes as $volName) {
                    if ($this->configProvider->hasVolume($volName) && $this->configProvider->getVolume($volName)->private) {
                        return $this->emitThumbUrlCache[$cacheKey] = true;
                    }
                }
            }

            return $this->emitThumbUrlCache[$cacheKey] = false;
        } catch (Throwable) {
            return $this->emitThumbUrlCache[$cacheKey] = true;
        }
    }

    private function resolveThumbEndpointUrl(): string
    {
        if ($this->urlGenerator === null) {
            return '';
        }

        $ctxKey = $this->resolveRequestContextKey();
        if (isset($this->cachedThumbUrlByContext[$ctxKey])) {
            return $this->cachedThumbUrlByContext[$ctxKey];
        }

        if (count($this->cachedThumbUrlByContext) >= 32) {
            $this->cachedThumbUrlByContext = array_slice($this->cachedThumbUrlByContext, -16, null, true);
        }

        try {
            return $this->cachedThumbUrlByContext[$ctxKey] = $this->urlGenerator->generate('liveux_file_manager_thumb');
        } catch (Throwable) {
            return $this->cachedThumbUrlByContext[$ctxKey] = '';
        }
    }

    private function resolveRequestContextKey(): string
    {
        if ($this->urlGenerator === null) {
            return '';
        }

        try {
            $ctx = $this->urlGenerator->getContext();

            return $ctx->getScheme() . '|' . $ctx->getHost() . '|' . $ctx->getHttpPort() . '|' . $ctx->getHttpsPort() . '|' . $ctx->getBaseUrl() . '|' . (string) ($ctx->getParameter('_locale') ?? '');
        } catch (Throwable) {
            return '';
        }
    }

    private function resolvePreviewUrlPrefix(string $profileName, ?string $volumeName, ?\LiveUX\FileManagerBundle\Config\ProfileConfig $profile = null): string
    {
        if ($this->configProvider === null) {
            return '';
        }

        $cacheKey = $profileName . '|' . ($volumeName ?? '') . '|' . ($this->volumeRegistry?->getDynamicScopeKey($profile) ?? '');
        if (isset($this->previewUrlPrefixCache[$cacheKey])) {
            return $this->previewUrlPrefixCache[$cacheKey];
        }
        if (count($this->previewUrlPrefixCache) >= 64) {
            $this->previewUrlPrefixCache = array_slice($this->previewUrlPrefixCache, -32, null, true);
        }

        try {
            $profile ??= $this->configProvider->getProfile($profileName);
            $prefix = null;
            if ($this->volumeRegistry !== null) {
                $vol = $this->volumeRegistry->getVolumeForProfile($profile, $volumeName !== null && $volumeName !== '' ? $volumeName : null);
                $prefix = $vol->private ? null : $vol->urlPrefix;
            } else {
                $targetVolume = $volumeName !== null && $volumeName !== '' ? $volumeName : ($profile->volumes[0] ?? null);
                if (is_string($targetVolume) && $targetVolume !== '' && in_array($targetVolume, $profile->volumes, true) && $this->configProvider->hasVolume($targetVolume)) {
                    $vol = $this->configProvider->getVolume($targetVolume);
                    $prefix = $vol->private ? null : $vol->urlPrefix;
                } elseif (!$profile->private) {
                    $prefix = $profile->urlPrefix;
                }
            }

            if (!is_string($prefix) || trim($prefix) === '' || str_contains($prefix, '{')) {
                return $this->previewUrlPrefixCache[$cacheKey] = '';
            }

            $clean = rtrim(trim($prefix), '/');
            if (!self::isSafePickerValue($clean, 'url')) {
                return $this->previewUrlPrefixCache[$cacheKey] = '';
            }

            // When volume is omitted on a multi-volume profile, suppress preview_url_prefix if another
            // attached public volume uses a nested longer prefix (e.g. '/uploads' vs '/uploads/avatars')
            // so picker_controller.js does not misroute Volume 2 URLs to Volume 1's /thumb endpoint.
            if (($volumeName === null || $volumeName === '') && count($profile->volumes) > 1) {
                $nestedNeedle = $clean . '/';
                $siblingVolumes = [];
                if ($this->volumeRegistry !== null) {
                    $siblingVolumes = $this->volumeRegistry->getVolumesForProfile($profile);
                } else {
                    foreach ($profile->volumes as $otherVolName) {
                        if ($this->configProvider->hasVolume($otherVolName)) {
                            $siblingVolumes[] = $this->configProvider->getVolume($otherVolName);
                        }
                    }
                }
                foreach ($siblingVolumes as $otherVol) {
                    if ($otherVol->private || !is_string($otherVol->urlPrefix) || trim($otherVol->urlPrefix) === '') {
                        continue;
                    }
                    $otherClean = rtrim(trim($otherVol->urlPrefix), '/');
                    if ($otherClean !== $clean && str_starts_with($otherClean, $nestedNeedle)) {
                        return $this->previewUrlPrefixCache[$cacheKey] = '';
                    }
                }
            }

            return $this->previewUrlPrefixCache[$cacheKey] = $clean;
        } catch (Throwable) {
            return $this->previewUrlPrefixCache[$cacheKey] = '';
        }
    }
}
