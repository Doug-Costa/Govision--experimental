<?php

namespace App\GoVision\Phase;

use App\GoVision\ClinicalInput;
use App\GoVision\NotesSanitizer;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\CasePhase;
use App\Models\GoVision\Exam;

// Entradas de uma fase: o que o profissional escolheu, com o conteúdo clínico
// exato no momento da consolidação. O hash detecta qualquer mudança posterior
// (achado corrigido, nota revisada, memória avançada por outra fase).
final class PhaseInputs
{
    public const SCHEMA = 'gv_phase_inputs_v1';

    public const MAX_EXAMS = 8;

    /**
     * @param  int[]  $examIds
     * @param  string[]  $noteKeys
     */
    public static function collect(CaseFile $c, array $examIds, array $noteKeys, string $question): array
    {
        $patient = $c->patient->name;
        $exams = Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->whereIn('id', $examIds)->get()
            ->sortBy(fn (Exam $e) => [$e->acquired_on?->format('Y-m-d') ?? '9999', $e->id])->values()
            ->map(function (Exam $e) {
                $run = $e->runs()->where('status', AnalysisRun::READY)->first();

                return [
                    'id' => $e->id, 'sha256' => $e->sha256, 'modality' => $e->modality,
                    'acquired_on' => $e->acquired_on?->format('Y-m-d'), 'region' => $e->region,
                    'laterality' => $e->laterality, 'view' => $e->view,
                    'description' => $e->description ? mb_substr(NotesSanitizer::clean($e->description), 0, 600) : null,
                    'analysis' => $run ? self::analysis($run) : null,
                    // Traçado cefalométrico salvo pelo profissional (só medidas, sem coordenadas).
                    'cephalometry' => ($t = \App\Models\GoVision\CephTracing::latestFor($e->id)) && $t->measures
                        ? \App\GoVision\Ceph\CephAnalysis::forPhase($t->measures, $t->version, count($t->points)) : null,
                ];
            })->all();

        // Revisão atual de cada nota escolhida (as anteriores ficam no histórico da nota).
        $notes = CaseNoteRevision::where('case_id', $c->id)->whereIn('note_key', $noteKeys)->orderByDesc('revision')->get()
            ->groupBy('note_key')->map->first()->sortBy(fn ($n) => [$n->noted_on?->format('Y-m-d') ?? '9999', $n->id])->values()
            ->map(fn (CaseNoteRevision $n) => [
                'note_key' => $n->note_key, 'revision' => $n->revision, 'id' => $n->id, 'category' => $n->category,
                'noted_on' => $n->noted_on?->format('Y-m-d'), 'body' => NotesSanitizer::clean($n->body, $patient),
            ])->all();

        $prev = $c->lastSealedPhase();

        return [
            'schema' => self::SCHEMA,
            'question' => mb_substr(NotesSanitizer::clean($question, $patient), 0, 600),
            'previous' => $prev ? ['id' => $prev->id, 'number' => $prev->number, 'memory_hash' => self::hash($prev->memory_after ?? [])] : null,
            'exams' => $exams,
            'notes' => $notes,
        ];
    }

    private static function analysis(AnalysisRun $run): array
    {
        $canon = ClinicalInput::canonical($run);

        return [
            'id' => $run->id, 'review_version' => (int) $run->review_version, 'sealed' => (bool) $run->snapshots,
            'clinical_hash' => ClinicalInput::hash($run),
            'findings' => array_values(array_map(fn ($f) => array_diff_key($f, ['rejected' => 1]), array_filter($canon['findings'], fn ($f) => ! $f['rejected']))),
            'summary' => mb_substr((string) ($run->effectiveVisual()['summary'] ?? ''), 0, 1200),
        ];
    }

    public static function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    // Recalcula com a mesma seleção: diferente do hash guardado = fase desatualizada.
    // review_version e "sealed" não mudam o conteúdo clínico e ficam fora da comparação.
    public static function stale(CasePhase $phase): bool
    {
        $sel = $phase->inputs;
        $now = self::collect($phase->caseFile, array_column($sel['exams'], 'id'), array_column($sel['notes'], 'note_key'), $phase->question ?? '');

        return ! hash_equals(self::hash(self::clinical($sel)), self::hash(self::clinical($now)));
    }

    public static function clinical(array $inputs): array
    {
        foreach ($inputs['exams'] as $i => $e) {
            if ($e['analysis']) {
                unset($inputs['exams'][$i]['analysis']['review_version'], $inputs['exams'][$i]['analysis']['sealed']);
            }
        }

        return $inputs;
    }
}
