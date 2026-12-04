<?php

namespace App\Http\Middleware;

use App\GoVision\Auth\Authenticator;
use App\GoVision\Auth\AuthFailed;
use App\GoVision\Auth\Viewer;
use Closure;
use Illuminate\Http\Request;

// Exige sessão da demo e reconfere o acesso no provedor: antes de toda ação
// que altera dados e, nas leituras, a cada `recheck_seconds`. Admin removido ou
// token revogado encerra a sessão na hora.
final class GoVisionAuth
{
    public function __construct(private Authenticator $auth) {}

    public function handle(Request $request, Closure $next)
    {
        $viewer = Viewer::from($request);
        if (! $viewer) {
            return $this->deny($request);
        }
        $session = $request->session();
        $stale = time() - (int) $session->get('govision.checked_at', 0) >= (int) config('govision.auth.recheck_seconds');
        if ($stale || ! $request->isMethodSafe()) {
            try {
                $this->auth->revalidate($viewer, (array) $session->get('govision.provider', []));
                $session->put('govision.checked_at', time());
            } catch (AuthFailed $e) {
                $age = time() - (int) $session->get('govision.checked_at', 0);
                if ($e->reason === 'unavailable' && $request->isMethodSafe() && $age < (int) config('govision.auth.offline_grace_seconds')) {
                    // Core fora do ar: leitura segue com a última conferência, por prazo limitado.
                } elseif ($e->reason === 'unavailable') {
                    $session->invalidate();
                    $session->regenerateToken();

                    return $this->deny($request, 'Não foi possível confirmar seu acesso agora. Tente novamente em instantes.');
                } else {
                    $session->invalidate();
                    $session->regenerateToken();

                    return $this->deny($request, 'Sua sessão foi encerrada. Entre novamente.');
                }
            }
        }
        $request->attributes->set('viewer', $viewer);
        view()->share('viewer', $viewer);

        return $next($request);
    }

    private function deny(Request $request, ?string $message = null)
    {
        if ($request->expectsJson()) {
            return response()->json(['code' => 'unauthenticated'], 401);
        }
        $to = redirect()->route('gv.login');

        return $message ? $to->withErrors(['email' => $message]) : $to;
    }
}
