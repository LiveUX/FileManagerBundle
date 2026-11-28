<?php

declare(strict_types=1);

namespace LiveUX\FileManagerBundle\Util;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Throwable;

/**
 * Releases PHP's exclusive session file lock once authentication, CSRF, and authorization
 * checks have completed so concurrent thumbnail requests, directory listings, and long file/ZIP
 * streams do not serialize behind one another for the same logged-in user.
 */
final class SessionLockReleaser
{
    public static function release(Request $request, ?TokenStorageInterface $tokenStorage = null): void
    {
        if (!$request->hasSession()) {
            return;
        }

        // Under Symfony's default `lazy: true` firewall, ContextListener only reads `_security_*`
        // from the session on the first `TokenStorage::getToken()` call. Warm it BEFORE closing
        // the session so downstream authorization checks do not silently restart & re-lock PHP's session.
        if ($tokenStorage !== null) {
            try {
                $tokenStorage->getToken();
            } catch (Throwable) {
                // Ignore uninitialized or custom token storage errors.
            }
        }

        try {
            $session = $request->getSession();
            if ($session->isStarted()) {
                $session->save();
            }
        } catch (Throwable) {
            // Stateless, mock, or already-closed sessions can safely skip lock release.
        }
    }
}
