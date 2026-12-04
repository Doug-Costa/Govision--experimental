<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// "Case" é palavra reservada em PHP; o modelo se chama CaseFile.
class CaseFile extends Model
{
    protected $table = 'gv_cases';

    protected $fillable = ['owner_id', 'patient_id', 'title', 'clinical_question', 'status', 'reviewed_at'];

    protected function casts(): array
    {
        return ['clinical_question' => 'encrypted', 'reviewed_at' => 'datetime'];
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function exams(): HasMany
    {
        return $this->hasMany(Exam::class, 'case_id')->latest('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(CaseEvent::class, 'case_id')->latest('id');
    }

    // Exame da análise atual: o mais recente que tem análise. Arquivos anexados ao caso
    // (fotos, periapicais, panorâmicas de contexto) não substituem a avaliação em curso.
    public function latestExam(): ?Exam
    {
        return $this->exams()->whereHas('runs')->first();
    }

    // Galeria/linha do tempo: aquisição mais recente primeiro; sem data ficam por envio, ao final.
    public function gallery()
    {
        return $this->hasMany(Exam::class, 'case_id')->with('runs')
            ->orderByRaw('acquired_on IS NULL')->orderByDesc('acquired_on')->orderByDesc('id');
    }

    public function scopeOwnedBy($q, int $ownerId)
    {
        return $q->where('owner_id', $ownerId);
    }

    public function log(string $kind, array $data = []): void
    {
        $this->events()->create(['kind' => $kind, 'data' => $data]);
    }
}
