<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

// O Laravel guarda como "página anterior" qualquer GET, inclusive a imagem
// carregada por <img> e o polling de status. Depois de um POST, back() e o
// redirecionamento de validação levavam o usuário ao arquivo PNG cru.
// Aqui só navegação de documento conta como página anterior.
final class StartSessionForPages extends StartSession
{
    private const NOT_PAGES = ['gv.files.', 'gv.asset', 'gv.analyses.show', 'gv.robots'];

    protected function storeCurrentUrl(Request $request, $session)
    {
        $dest = (string) $request->headers->get('Sec-Fetch-Dest', '');
        $name = (string) $request->route()?->getName();
        if (($dest !== '' && $dest !== 'document') || $request->expectsJson() || str_starts_with($name, 'gv.files.')) {
            return;
        }
        foreach (self::NOT_PAGES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return;
            }
        }
        parent::storeCurrentUrl($request, $session);
    }
}
