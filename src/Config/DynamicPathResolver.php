<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Config;

use DateTimeImmutable;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use LiveUX\FileManagerBundle\Exception\InvalidPathException;
use Stringable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

final readonly class DynamicPathResolver
{
    private const string HASH_MARKER = '--h-';

    private const array RESERVED_NAMESPACE_IDS = [
        'guest',
        'user',
    ];

    private const array WINDOWS_RESERVED_IDS = [
        'con', 'prn', 'aux', 'nul',
        'com1', 'com2', 'com3', 'com4', 'com5', 'com6', 'com7', 'com8', 'com9',
        'lpt1', 'lpt2', 'lpt3', 'lpt4', 'lpt5', 'lpt6', 'lpt7', 'lpt8', 'lpt9',
    ];

    public function __construct(
        private ?Security $security = null,
    ) {
    }

    public static function containsDynamicTokens(string $template): bool
    {
        return str_contains($template, '{user_id}')
            || str_contains($template, '{Y}')
            || str_contains($template, '{m}')
            || str_contains($template, '{d}');
    }

    public static function containsUserIdToken(string $template): bool
    {
        return str_contains($template, '{user_id}');
    }

    public static function containsDateTokens(string $template): bool
    {
        return str_contains($template, '{Y}')
            || str_contains($template, '{m}')
            || str_contains($template, '{d}');
    }

    public function resolve(
        string $template,
        ?DateTimeImmutable $now = null,
        ?string $overrideUserId = null,
    ): string {
        if (!str_contains($template, '{')) {
            return $template;
        }

        $replacements = [];
        if (self::containsDateTokens($template)) {
            $date = $now ?? new DateTimeImmutable();
            $replacements['{Y}'] = $date->format('Y');
            $replacements['{m}'] = $date->format('m');
            $replacements['{d}'] = $date->format('d');
        }
        if (str_contains($template, '{user_id}')) {
            $replacements['{user_id}'] = $overrideUserId !== null
                ? $this->sanitizeOverrideIdentifier($overrideUserId, 'guest')
                : $this->resolveUserId();
        }

        return $replacements === [] ? $template : strtr($template, $replacements);
    }

    public function getCurrentUserId(): string
    {
        return $this->resolveUserId();
    }

    public function canBypassUserScope(ProfileConfig $profile): bool
    {
        if (!$profile->isUserScopeEnabled() || $this->security === null) {
            return false;
        }

        $bypassRoles = $profile->userScope['bypass_roles'] ?? ['ROLE_ADMIN'];
        if (!is_array($bypassRoles) || $bypassRoles === []) {
            return false;
        }

        foreach ($bypassRoles as $role) {
            if (is_string($role) && trim($role) !== '' && $this->security->isGranted(trim($role))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolves the current user's isolated tenant key for a `user_scope`-enabled profile,
     * returning `null` when `user_scope` is disabled or bypassed by a configured admin role.
     */
    public function getCurrentUserKeyForProfile(ProfileConfig $profile): ?string
    {
        if (!$profile->isUserScopeEnabled() || $this->canBypassUserScope($profile)) {
            return null;
        }

        return $this->resolveScopedUserKey($profile, null);
    }

    /**
     * Sentinel override value used exclusively by HMAC-verified share links created by
     * an administrator bypassing `user_scope` isolation.
     */
    public const string USER_SCOPE_BYPASS_SENTINEL = '*';

    /**
     * Computes the isolated relative subdirectory (e.g. `uyeler/42` or `baski/uye-42`) for a
     * `user_scope`-enabled profile. Returns `null` when disabled or bypassed by `bypass_roles`.
     *
     * @throws AccessDeniedException When unauthenticated and `allow_anonymous` is false
     * @throws InvalidPathException  When `prefix` or `segment_prefix` contains unsafe path segments
     */
    public function resolveUserScopeSubpath(ProfileConfig $profile, ?string $overrideUserId = null): ?string
    {
        if (!$profile->isUserScopeEnabled()) {
            return null;
        }

        if ($overrideUserId === self::USER_SCOPE_BYPASS_SENTINEL) {
            return null;
        }

        if ($overrideUserId === null && $this->canBypassUserScope($profile)) {
            return null;
        }

        $userKey = $this->resolveScopedUserKey($profile, $overrideUserId);
        $cleanPrefix = $this->normalizeScopePrefix((string) ($profile->userScope['prefix'] ?? ''));
        $segmentPrefix = $this->normalizeScopeSegmentPrefix((string) ($profile->userScope['segment_prefix'] ?? ''));
        $leafSegment = $segmentPrefix . $userKey;

        return $cleanPrefix !== '' ? $cleanPrefix . '/' . $leafSegment : $leafSegment;
    }

    private function resolveScopedUserKey(ProfileConfig $profile, ?string $overrideUserId): string
    {
        if ($overrideUserId !== null) {
            return $this->sanitizeOverrideIdentifier($overrideUserId, 'guest');
        }

        $user = $this->security?->getUser();
        if ($user === null) {
            if (($profile->userScope['allow_anonymous'] ?? false) === true) {
                return 'guest';
            }

            throw new AccessDeniedException('Authentication is required for user-scoped storage.', 'errors.access_denied');
        }

        $strategy = is_string($profile->userScope['strategy'] ?? null)
            ? strtolower(trim($profile->userScope['strategy']))
            : 'id';

        return $this->resolveUserKeyByStrategy($user, $strategy);
    }

    private function resolveUserKeyByStrategy(UserInterface $user, string $strategy): string
    {
        if ($strategy === 'identifier') {
            return $this->sanitizeIdentifier($user->getUserIdentifier(), 'user');
        }

        $rawId = $this->extractRawUserId($user);
        $source = $rawId !== '' ? $rawId : $user->getUserIdentifier();

        if ($strategy === 'hash') {
            return 'u-' . substr(hash('sha256', $source), 0, 24);
        }

        return $this->sanitizeIdentifier($source, 'user');
    }

    private function extractRawUserId(UserInterface $user): string
    {
        if (!method_exists($user, 'getId')) {
            return '';
        }

        $id = $user->getId();
        if (is_int($id) || is_string($id) || $id instanceof Stringable) {
            return trim((string) $id);
        }

        return '';
    }

    private function normalizeScopePrefix(string $rawPrefix): string
    {
        $trimmed = trim(str_replace('\\', '/', $rawPrefix), '/');
        if ($trimmed === '') {
            return '';
        }

        $segments = [];
        foreach (explode('/', $trimmed) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidPathException('Invalid user_scope prefix configuration.', 'errors.invalid_path');
            }
            if (preg_match('/^[a-zA-Z0-9._-]{1,128}$/', $segment) !== 1 || in_array(strtolower($segment), self::WINDOWS_RESERVED_IDS, true)) {
                throw new InvalidPathException('Invalid user_scope prefix segment.', 'errors.invalid_path');
            }
            $segments[] = $segment;
        }

        return implode('/', $segments);
    }

    private function normalizeScopeSegmentPrefix(string $rawSegmentPrefix): string
    {
        $trimmed = trim($rawSegmentPrefix);
        if ($trimmed === '') {
            return '';
        }

        if (preg_match('/^[a-zA-Z0-9_-]{1,32}$/', $trimmed) !== 1) {
            throw new InvalidPathException('Invalid user_scope segment_prefix configuration.', 'errors.invalid_path');
        }

        return $trimmed;
    }

    private function resolveUserId(): string
    {
        $user = $this->security?->getUser();
        if ($user === null) {
            return 'guest';
        }

        $rawId = $this->extractRawUserId($user);
        if ($rawId !== '') {
            return $this->sanitizeIdentifier($rawId, 'user');
        }

        return $this->sanitizeIdentifier($user->getUserIdentifier(), 'user');
    }

    /**
     * Validates pre-resolved tenant identifiers (e.g. HMAC-signed ShareController `u` tokens)
     * idempotently without re-hashing values that already carry the reserved `--h-` marker.
     */
    private function sanitizeOverrideIdentifier(string $raw, string $fallback): string
    {
        if ($raw === '') {
            return $fallback;
        }

        if (
            preg_match('/^[a-z0-9_-]{1,128}$/', $raw) === 1
            && trim($raw, '_-') !== ''
            && !in_array($raw, self::WINDOWS_RESERVED_IDS, true)
        ) {
            return $raw;
        }

        return $this->sanitizeIdentifier($raw, $fallback);
    }

    /**
     * Maps live authenticated user identifiers into a collision-free filesystem segment.
     * The fast-path space (`[a-z0-9_-]` without `--h-` and excluding `'guest'`/`'user'`)
     * and the hashed space (`<prefix>--h-<16-hex>`) are strictly disjoint so an attacker
     * cannot register a pre-computed hash string to access another tenant's directory.
     */
    private function sanitizeIdentifier(string $raw, string $fallback): string
    {
        if ($raw === '') {
            return $fallback;
        }

        if (
            preg_match('/^[a-z0-9_-]{1,128}$/', $raw) === 1
            && trim($raw, '_-') !== ''
            && !str_contains($raw, self::HASH_MARKER)
            && !in_array($raw, self::RESERVED_NAMESPACE_IDS, true)
            && !in_array($raw, self::WINDOWS_RESERVED_IDS, true)
        ) {
            return $raw;
        }

        $slug = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', $raw), '_'));
        if (in_array($slug, self::WINDOWS_RESERVED_IDS, true)) {
            $slug = 'id_' . $slug;
        }
        $prefix = $slug !== '' ? substr($slug, 0, 64) : $fallback;

        return $prefix . self::HASH_MARKER . substr(hash('sha256', $raw), 0, 16);
    }
}
