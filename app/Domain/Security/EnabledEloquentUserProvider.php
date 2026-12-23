<?php

namespace App\Domain\Security;

use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Eloquent provider that will not restore a disabled account from a session or
 * remember-me cookie.
 *
 * Security: login endpoints already refuse disabled admins and customers, but a
 * session opened before the account was disabled kept working until it expired.
 * Session guards re-load the user through retrieveById()/retrieveByToken() on every
 * request, so refusing here logs the account out on its next request.
 * retrieveByCredentials() is untouched so login screens and password resets keep
 * their own "account disabled" handling.
 */
class EnabledEloquentUserProvider extends EloquentUserProvider
{
    public function retrieveById($identifier)
    {
        return $this->enabledOrNull(parent::retrieveById($identifier));
    }

    public function retrieveByToken($identifier, #[\SensitiveParameter] $token)
    {
        return $this->enabledOrNull(parent::retrieveByToken($identifier, $token));
    }

    protected function enabledOrNull(?Authenticatable $user): ?Authenticatable
    {
        if ($user === null) {
            return null;
        }
        $attributes = method_exists($user, 'getAttributes') ? $user->getAttributes() : [];
        if (array_key_exists('is_enabled', $attributes) && ! $user->is_enabled) {
            return null;
        }

        return $user;
    }
}
