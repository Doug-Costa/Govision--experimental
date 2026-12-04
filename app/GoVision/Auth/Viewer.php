<?php

namespace App\GoVision\Auth;

use Illuminate\Http\Request;

// Usuário autenticado da demo. Só o ID e o nome ficam na sessão.
final readonly class Viewer
{
    public function __construct(public int $id, public string $name) {}

    public static function from(Request $request): ?self
    {
        $u = $request->session()->get('govision.user');

        return is_array($u) && is_int($u['id'] ?? null) ? new self($u['id'], (string) ($u['name'] ?? '')) : null;
    }

    public function store(Request $request): void
    {
        $request->session()->regenerate(true);
        $request->session()->put('govision.user', ['id' => $this->id, 'name' => $this->name]);
    }
}
