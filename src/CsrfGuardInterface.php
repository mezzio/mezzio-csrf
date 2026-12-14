<?php

declare(strict_types=1);

namespace Mezzio\Csrf;

interface CsrfGuardInterface
{
    /**
     * Generate a CSRF token.
     *
     * Typically, implementations should generate a one-time CSRF token,
     * store it within the session, and return it so that developers may
     * then inject it in a form, a response header, etc.
     *
     * CSRF tokens should EXPIRE after the first hop.
     */
    public function generateToken(string $keyName = '__csrf'): string;

    /**
     * Validate whether a submitted CSRF token is the same as the one stored in
     * the session.
     *
     * CSRF tokens should EXPIRE after the first hop.
     *
     * Validation fails when no token, or an empty token, is stored for the
     * given key, so an empty submitted token is never considered valid.
     */
    public function validateToken(string $token, string $csrfKey = '__csrf'): bool;
}
