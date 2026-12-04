<?php

namespace App\Http\Controllers\GoVision\Concerns;

use App\GoVision\Auth\Viewer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

// Todo acesso passa pelo dono da sessão: registro de outra conta = 404 (§7).
trait OwnsRecords
{
    protected function viewer(Request $request): Viewer
    {
        return $request->attributes->get('viewer');
    }

    /**
     * @template T of Model
     * @param  class-string<T>  $class
     * @return T
     */
    protected function owned(Request $request, string $class, int|string $id): Model
    {
        return $class::query()->where('owner_id', $this->viewer($request)->id)->findOrFail((int) $id);
    }
}
