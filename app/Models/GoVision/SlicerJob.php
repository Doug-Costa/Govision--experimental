<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Tarefa executada no 3D Slicer (lista fechada no executor). Resultado e arquivos ficam no caso.
class SlicerJob extends Model
{
    protected $table = 'gv_slicer_jobs';

    protected $fillable = ['owner_id', 'case_id', 'volume_id', 'kind', 'params', 'status', 'remote_id', 'result', 'files', 'error', 'author_name', 'author_id', 'finished_at'];

    public const KINDS = ['volume_info' => 'Leitura do volume', 'threshold_surface' => 'Superfície por limiar'];

    public const STATUS_LABELS = ['queued' => 'Na fila', 'running' => 'Processando no Slicer', 'succeeded' => 'Concluída', 'failed' => 'Falhou'];

    protected function casts(): array
    {
        return ['params' => 'array', 'result' => 'encrypted:array', 'files' => 'array', 'finished_at' => 'datetime'];
    }

    public function volume(): BelongsTo
    {
        return $this->belongsTo(Volume::class, 'volume_id');
    }

    public function busy(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }

    public function dir(): string
    {
        return $this->volume->dir().'/jobs/'.$this->id;
    }

    public function label(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
