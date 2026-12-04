<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;

class CaseEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'gv_case_events';

    protected $fillable = ['case_id', 'kind', 'data'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }
}
