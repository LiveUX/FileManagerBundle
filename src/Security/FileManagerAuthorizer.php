<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Security;

use LiveUX\FileManagerBundle\Config\ProfileConfig;
use LiveUX\FileManagerBundle\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;

/**
 * Centralized fail-closed authorization gate for FileManager operations.
 *
 * - When `security.voter_enabled` is true (default) and Symfony Security is installed, delegates
 *   to `AuthorizationCheckerInterface` (supporting both FileManagerVoter and custom voters).
 * - When `security.voter_enabled` is true and Symfony Security is ABSENT (`authChecker === null`),
 *   ALWAYS fails closed (denies all operations) so boolean `true` rules never expose anonymous access.
 * - Only when a profile explicitly opts out via `security.voter_enabled: false`, static boolean
 *   `permissions.<key>: true` rules grant access while `false` and role rules still fail closed.
 *
 * Voter decisions are memoized per request (keyed by profile instance, attribute, path, volume and
 * target) so ancestor walks repeated across listing, upload and quota code paths hit the voter chain
 * once; the memo is cleared on `kernel.reset`.
 */
final class FileManagerAuthorizer implements ResetInterface
{
    private const int MAX_MEMO_ENTRIES_PER_PROFILE = 16384;

    /** @var WeakMap<ProfileConfig, array<string, bool>> */
    private WeakMap $decisionMemo;

    /** @var WeakMap<TokenInterface, int> */
    private WeakMap $tokenIds;

    private int $nextTokenId = 0;

    public function __construct(
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly bool $hasExternalVoters = true,
        private readonly ?TokenStorageInterface $tokenStorage = null,
    ) {
        $this->decisionMemo = new WeakMap();
        $this->tokenIds = new WeakMap();
    }

    public function reset(): void
    {
        $this->decisionMemo = new WeakMap();
        $this->tokenIds = new WeakMap();
        $this->nextTokenId = 0;
    }

    public function hasExternalVoters(): bool
    {
        return $this->hasExternalVoters;
    }

    public function hasAuthChecker(): bool
    {
        return $this->authChecker !== null;
    }

    public function isGranted(
        ProfileConfig $profile,
        string $attribute,
        string $path = '',
        ?string $volumeName = null,
        ?string $targetPath = null,
    ): bool {
        if ($attribute === FileManagerPermissions::EXTRACT_ZIP && ($profile->zip['allow_extract'] ?? false) !== true) {
            return false;
        }

        if ($profile->isVoterEnabled()) {
            if ($this->authChecker === null) {
                return false;
            }

            return $this->isGrantedByVoterMemoized($this->authChecker, $profile, $attribute, $path, $volumeName, $targetPath);
        }

        $configKey = FileManagerPermissions::toConfigKey($attribute);
        if ($configKey === null) {
            return false;
        }

        if ($configKey !== 'view' && $profile->getPermissionRule('view') !== true) {
            return false;
        }

        // Only explicit boolean `true` grants access without a security voter; `false` and role rules fail closed.
        return $profile->getPermissionRule($configKey) === true;
    }

    private function isGrantedByVoterMemoized(
        AuthorizationCheckerInterface $authChecker,
        ProfileConfig $profile,
        string $attribute,
        string $path,
        ?string $volumeName,
        ?string $targetPath,
    ): bool {
        $memoKey = $this->resolveTokenMemoPrefix() . "\0" . $attribute . "\0" . $path . "\0" . ($volumeName ?? "\1") . "\0" . ($targetPath ?? "\1");
        $profileMemo = $this->decisionMemo[$profile] ?? [];
        if (isset($profileMemo[$memoKey])) {
            return $profileMemo[$memoKey];
        }

        $granted = $authChecker->isGranted($attribute, new FileManagerSubject($profile, $path, $volumeName, $targetPath));
        if (count($profileMemo) >= self::MAX_MEMO_ENTRIES_PER_PROFILE) {
            $profileMemo = [];
        }
        $profileMemo[$memoKey] = $granted;
        $this->decisionMemo[$profile] = $profileMemo;

        return $granted;
    }

    public function getTokenMemoKey(): string
    {
        return $this->resolveTokenMemoPrefix();
    }

    private function resolveTokenMemoPrefix(): string
    {
        if ($this->tokenStorage === null) {
            return 'no-ts';
        }
        $token = $this->tokenStorage->getToken();
        if ($token === null) {
            return 'anon';
        }

        $tokenId = $this->tokenIds[$token] ??= ++$this->nextTokenId;

        return $tokenId . ':' . $token->getUserIdentifier() . ':' . implode("\0", $token->getRoleNames());
    }

    /**
     * Evaluates authorization on the target path AND every intermediate ancestor directory so
     * folder-level custom voters denying an ancestor (e.g. `projects/secret`) cannot be bypassed
     * via direct descendant file paths (especially on object stores omitting directory markers).
     */
    public function isPathAndAncestorsGranted(
        ProfileConfig $profile,
        string $attribute,
        string $path = '',
        ?string $volumeName = null,
        ?string $targetPath = null,
    ): bool {
        if ($path === '' || !$profile->isVoterEnabled() || $this->authChecker === null) {
            return $this->isGranted($profile, $attribute, $path, $volumeName, $targetPath);
        }

        // Built-in FileManagerVoter evaluates profile-level rules only; skip O(depth * 2) ancestor checks when no custom voter is installed.
        if (!$this->hasExternalVoters) {
            return $this->isGranted($profile, $attribute, '', $volumeName, $targetPath);
        }

        $segments = array_values(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            return $this->isGranted($profile, $attribute, '', $volumeName, $targetPath);
        }

        $prefix = '';
        $lastIdx = count($segments) - 1;
        foreach ($segments as $idx => $segment) {
            $prefix = $prefix === '' ? $segment : $prefix . '/' . $segment;
            $checkTarget = $idx === $lastIdx ? $targetPath : null;
            if ($idx < $lastIdx && $attribute !== FileManagerPermissions::VIEW) {
                if (!$this->isGranted($profile, FileManagerPermissions::VIEW, $prefix, $volumeName)) {
                    return false;
                }
            }
            if (!$this->isGranted($profile, $attribute, $prefix, $volumeName, $checkTarget)) {
                return false;
            }
        }

        return true;
    }

    public function assertPathAndAncestorsGranted(
        ProfileConfig $profile,
        string $attribute,
        string $path = '',
        ?string $volumeName = null,
        ?string $targetPath = null,
    ): void {
        if (!$this->isPathAndAncestorsGranted($profile, $attribute, $path, $volumeName, $targetPath)) {
            throw new AccessDeniedException(sprintf('Access denied for "%s".', $attribute), 'errors.access_denied');
        }
    }

    public function assertGranted(
        ProfileConfig $profile,
        string $attribute,
        string $path = '',
        ?string $volumeName = null,
        ?string $targetPath = null,
    ): void {
        if (!$this->isGranted($profile, $attribute, $path, $volumeName, $targetPath)) {
            throw new AccessDeniedException(sprintf('Access denied for "%s".', $attribute), 'errors.access_denied');
        }
    }
}
