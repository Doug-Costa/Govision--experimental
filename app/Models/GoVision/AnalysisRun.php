<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AnalysisRun extends Model
{
    public const QUEUED = 'queued';
    public const VISUAL = 'visual_processing';
    public const ANNOTATION = 'annotation_review';
    public const EVIDENCE = 'evidence_search';
    public const READY = 'ready_for_review';
    public const REJECTED = 'input_rejected';
    public const RETRYABLE = 'retryable_error';

    public const TERMINAL = [self::READY, self::REJECTED, self::RETRYABLE];

    protected $table = 'gv_analysis_runs';

    protected $fillable = ['exam_id', 'owner_id', 'attempt', 'status', 'failed_stage', 'code', 'visual', 'visual_reviewed', 'annotations', 'evidence_status', 'evidence', 'provenance', 'review_version', 'reviewed_at', 'snapshots'];

    protected function casts(): array
    {
        return ['visual' => 'array', 'visual_reviewed' => 'array', 'annotations' => 'array', 'evidence' => 'array', 'provenance' => 'array', 'snapshots' => 'array', 'reviewed_at' => 'datetime'];
    }

    public function exam(): BelongsTo
    {
        return $this->belongsTo(Exam::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL, true);
    }

    // Versão exibida: a revisada, se houver; senão o rascunho visual.
    public function effectiveVisual(): ?array
    {
        return $this->visual_reviewed ?? $this->visual;
    }

    public function scopeOwnedBy($q, int $ownerId)
    {
        return $q->where('owner_id', $ownerId);
    }
}
