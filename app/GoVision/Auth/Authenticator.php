<?php

namespace App\GoVision\Auth;

interface Authenticator
{
    /**
     * Confere a credencial e devolve o usuário. Em $session ficam dados que o
     * driver precisa guardar no servidor (ex.: token do Core); nunca no cookie.
     *
     * @throws AuthFailed
     */
    public function attempt(string $email, #[\SensitiveParameter] string $password, array &$session): Viewer;

    /** Reconfere o acesso (admin ainda ativo). @throws AuthFailed */
    public function revalidate(Viewer $viewer, array $session): void;

    /** Encerra a sessão no provedor (melhor esforço). */
    public function signOut(array $session): void;

    /** Login sem senha (somente desenvolvimento local). */
    public function supportsDevLogin(): bool;
}
