<?php

namespace App\GoVision\Auth;

// Somente APP_ENV=local/testing: entra como o usuário de desenvolvimento configurado.
final class LocalAuthenticator implements Authenticator
{
    public function attempt(string $email, #[\SensitiveParameter] string $password, array &$session): Viewer
    {
        if (! app()->environment('local', 'testing')) {
            throw new AuthFailed('unavailable');
        }
        $u = config('govision.auth.local_user');

        return new Viewer((int) $u['id'], (string) $u['name']);
    }

    public function revalidate(Viewer $viewer, array $session): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new AuthFailed('unavailable');
        }
    }

    public function signOut(array $session): void {}

    public function supportsDevLogin(): bool
    {
        return app()->environment('local', 'testing');
    }
}
