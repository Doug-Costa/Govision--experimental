<?php

namespace App\Models\GoVision;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

// Revisão imutável de uma informação clínica do caso (etapa 2 do caso longitudinal).
class CaseNoteRevision extends Model
{
    protected $table = 'gv_case_note_revisions';

    public const UPDATED_AT = null;

    protected $fillable = ['owner_id', 'case_id', 'note_key', 'revision', 'previous_id', 'category', 'noted_on', 'body',
        'author_name', 'author_id', 'idempotency_key'];

    public const CATEGORIES = [
        'symptoms' => 'Sintomas',
        'oral_exam' => 'Exame em boca',
        'history' => 'Histórico',
        'procedure' => 'Procedimento realizado',
        'goal' => 'Objetivo da avaliação',
        'return' => 'Retorno',
        'other' => 'Outra informação',
    ];

    public const BODY_MAX = 4000;

    protected function casts(): array
    {
        return ['noted_on' => 'date', 'body' => 'encrypted', 'created_at' => 'datetime'];
    }

    public function caseFile(): BelongsTo
    {
        return $this->belongsTo(CaseFile::class, 'case_id');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? self::CATEGORIES['other'];
    }

    public function notedLabel(): string
    {
        return $this->noted_on ? $this->noted_on->format('d/m/Y') : 'Data não informada';
    }

    /** Valida categoria, data e texto. Retorna [dados, erros]. */
    public static function normalize(array $in): array
    {
        $errors = [];
        $cat = is_string($in['category'] ?? null) ? $in['category'] : '';
        if (! array_key_exists($cat, self::CATEGORIES)) {
            $errors['category'] = 'Escolha a categoria da informação.';
        }
        $body = trim(str_replace("\r\n", "\n", (string) ($in['body'] ?? '')));
        if ($body === '') {
            $errors['body'] = 'Escreva a informação clínica.';
        } elseif (mb_strlen($body) > self::BODY_MAX) {
            $errors['body'] = 'Texto com no máximo '.self::BODY_MAX.' caracteres.';
        }
        $noted = null;
        $date = trim((string) ($in['noted_on'] ?? ''));
        if ($date !== '') {
            $d = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? Carbon::createFromFormat('!Y-m-d', $date) : false;
            if (! $d || $d->format('Y-m-d') !== $date || $d->year < 1950 || $d->isAfter(Carbon::today()->addDay())) {
                $errors['noted_on'] = 'Data inválida.';
            } else {
                $noted = $date;
            }
        }

        return [['category' => $cat, 'body' => $body, 'noted_on' => $noted], $errors];
    }
}
