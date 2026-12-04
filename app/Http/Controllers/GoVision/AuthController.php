<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Auth\AuthFailed;
use App\GoVision\Auth\Authenticator;
use App\GoVision\Auth\Viewer;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function show(Request $request, Authenticator $auth)
    {
        if (Viewer::from($request)) {
            return redirect()->route('gv.home');
        }

        return view('govision.login', ['devLogin' => $auth->supportsDevLogin()]);
    }

    public function login(Request $request, Authenticator $auth)
    {
        $key = 'gv-login:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, 8)) {
            return back()->withErrors(['email' => 'Muitas tentativas. Aguarde um minuto.']);
        }
        $data = $auth->supportsDevLogin()
            ? ['email' => (string) $request->input('email'), 'password' => (string) $request->input('password')]
            : $request->validate(['email' => ['required', 'email', 'max:190'], 'password' => ['required', 'string', 'max:200']]);
        $provider = [];
        try {
            $viewer = $auth->attempt($data['email'], $data['password'], $provider);
        } catch (AuthFailed $e) {
            RateLimiter::hit($key, 60);

            return back()->withInput($request->only('email'))->withErrors(['email' => match ($e->reason) {
                'forbidden' => 'Sua conta não tem acesso a este demonstrador.',
                'unavailable' => 'Login indisponível no momento.',
                default => 'E-mail ou senha incorretos.',
            }]);
        }
        RateLimiter::clear($key);
        $viewer->store($request);
        // Dados do provedor (token do Core) só na sessão do servidor, criptografada.
        $request->session()->put('govision.provider', $provider);
        $request->session()->put('govision.checked_at', time());

        return redirect()->intended(route('gv.home'));
    }

    public function logout(Request $request, Authenticator $auth)
    {
        $auth->signOut((array) $request->session()->get('govision.provider', []));
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('gv.login');
    }
}
