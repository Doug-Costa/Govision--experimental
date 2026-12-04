<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

// Fase consolidada de um caso. Selada, é imutável: as fases anteriores ficam
// preservadas para a pesquisa temporal e a memória avança só pela fase nova.
class CasePhase extends Model
{
    public const DRAFT = 'draft';
    public const CONSOLIDATING = 'consolidating';
    public const SEARCHING = 'searching';
    public const READY = 'ready';
    public const SEALED = 'sealed';
    public const FAILED = 'failed';

    public const STATUS_LABELS = [
        self::DRAFT => 'Rascunho', self::CONSOLIDATING => 'Integrando exames e informações',
        self::SEARCHING => 'Buscando no acervo', self::READY => 'Pronta para revisão',
        self::SEALED => 'Selada', self::FAILED => 'Interrompida',
    ];

    protected $table = 'gv_case_phases';

    protected $fillable = ['owner_id', 'case_id', 'number', 'title', 'status', 'failed_stage', 'question', 'inputs', 'input_hash',
        'previous_phase_id', 'memory_before', 'proposal', 'evidence', 'evidence_status', 'memory_after', 'provenance',
        'idempotency_key', 'author_name', 'author_id', 'sealed_at', 'sealed_by_name'];

    protected function casts(): array
    {
        return [
            'question' => 'encrypted', 'inputs' => 'encrypted:array', 'memory_before' => 'encrypted:array',
            'proposal' => 'encrypted:array', 'evidence' => 'encrypted:array', 'memory_after' => 'encrypted:array',
            'provenance' => 'array', 'sealed_at' => 'datetime',
        ];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_phase_id');
    }

    public function sealed(): bool
    {
        return $this->status === self::SEALED;
    }

    public function busy(): bool
    {
        return in_array($this->status, [self::CONSOLIDATING, self::SEARCHING], true);
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }
}
