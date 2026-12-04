<?php

namespace App\GoVision\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Login com a conta DentalGO pelo portão próprio do GO Vision
// (go-vision-core-gate): identidade e chave exclusivas, e só três rotas do Core
// (POST /sessions/sign-in, GET /account/current-user, DELETE /sessions/sign-out).
// Só entra quem tem admin === true. O token do Core fica apenas na sessão do
// servidor (criptografada); o navegador recebe só o cookie da demo.
final class CoreAuthenticator implements Authenticator
{
    public function attempt(string $email, #[\SensitiveParameter] string $password, array &$session): Viewer
    {
        try {
            $signIn = $this->http()->asJson()->post('/sessions/sign-in', ['email' => trim($email), 'password' => $password]);
        } catch (ConnectionException) {
            throw new AuthFailed('unavailable');
        } finally {
            unset($password);
        }
        self::trace('sign-in', $signIn);
        if ($signIn->serverError() || $signIn->status() === 403 && $signIn->json('code') === null) {
            throw new AuthFailed('unavailable'); // 403 sem corpo do Core = recusa do portão
        }
        $token = $signIn->json('token');
        if (! $signIn->successful() || ! is_string($token) || $token === '' || strlen($token) > 8192) {
            throw new AuthFailed('invalid');
        }

        try {
            $viewer = $this->viewerFrom($this->currentUser($token));
        } catch (AuthFailed $e) {
            $this->signOut(['core_token' => $token]);
            throw $e;
        }
        $session = ['core_token' => $token];

        return $viewer;
    }

    public function revalidate(Viewer $viewer, array $session): void
    {
        $token = $session['core_token'] ?? null;
        if (! is_string($token) || $token === '') {
            throw new AuthFailed('invalid');
        }
        if ($this->viewerFrom($this->currentUser($token))->id !== $viewer->id) {
            throw new AuthFailed('invalid');
        }
    }

    public function signOut(array $session): void
    {
        $token = $session['core_token'] ?? null;
        if (! is_string($token) || $token === '') {
            return;
        }
        try {
            $this->http(4)->withToken($token)->delete('/sessions/sign-out');
        } catch (\Throwable) {
            // Melhor esforço: a sessão da demo é encerrada de qualquer forma.
        }
    }

    public function supportsDevLogin(): bool
    {
        return false;
    }

    private function currentUser(#[\SensitiveParameter] string $token): Response
    {
        try {
            $me = $this->http()->withToken($token)->get('/account/current-user');
        } catch (ConnectionException) {
            throw new AuthFailed('unavailable');
        }
        self::trace('current-user', $me);
        if ($me->status() === 401) {
            throw new AuthFailed('invalid');
        }
        if (! $me->successful()) {
            throw new AuthFailed('unavailable');
        }

        return $me;
    }

    private function viewerFrom(Response $me): Viewer
    {
        $profile = $me->json();
        $id = is_array($profile) ? ($profile['id'] ?? null) : null;
        if (! (is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id <= 0) {
            throw new AuthFailed('unavailable');
        }
        if (($profile['admin'] ?? null) !== true) {
            // Diagnóstico sem dados pessoais: só o tipo do campo e as chaves do perfil.
            Log::warning('govision.auth', ['stage' => 'admin-check', 'admin_type' => get_debug_type($profile['admin'] ?? null),
                'role_type' => get_debug_type($profile['role'] ?? null), 'keys' => array_slice(array_keys($profile), 0, 40)]);
            throw new AuthFailed('forbidden');
        }
        $allowed = config('govision.auth.allowed_person_ids');
        if ($allowed !== [] && ! in_array((int) $id, $allowed, true)) {
            throw new AuthFailed('forbidden');
        }
        $name = is_string($profile['fullName'] ?? null) ? trim($profile['fullName']) : '';

        return new Viewer((int) $id, mb_substr($name !== '' ? $name : 'Administrador', 0, 120));
    }

    // Registra só etapa, status HTTP e código do Core; nunca e-mail, senha ou token.
    private static function trace(string $stage, Response $res): void
    {
        if (! $res->successful()) {
            $code = $res->json('code');
            Log::warning('govision.auth', ['stage' => $stage, 'status' => $res->status(),
                'code' => is_string($code) ? mb_substr($code, 0, 40) : null]);
        }
    }

    private function http(int $timeout = 10): PendingRequest
    {
        $key = $this->gateKey();

        return Http::baseUrl(rtrim((string) config('govision.auth.core_url'), '/'))
            ->withHeaders(['X-GoVision-Gate' => $key])
            ->withOptions(['allow_redirects' => false])
            ->connectTimeout(4)->timeout($timeout)->acceptJson();
    }

    private function gateKey(): string
    {
        $file = config('govision.auth.gate_key_file');
        if (! is_string($file) || $file === '' || ! is_readable($file)) {
            throw new AuthFailed('unavailable');
        }
        $key = trim((string) file_get_contents($file));
        if (! preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $key)) {
            throw new AuthFailed('unavailable');
        }

        return $key;
    }
}
