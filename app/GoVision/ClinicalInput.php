<?php

namespace App\GoVision;

use App\Models\GoVision\AnalysisRun;

// Impressão digital do conteúdo clínico que alimenta o plano (GV-01).
// Entra só o que muda o sentido clínico: exame, pergunta e achados (dente, região,
// categoria, texto, certeza, rejeitado ou não). Posição de seta/rótulo e o simples
// "aprovar como está" ficam de fora: mover uma marcação não desatualiza o plano.
final class ClinicalInput
{
    public const SCHEMA = 'gv_clinical_input_v1';

    public static function canonical(AnalysisRun $run): array
    {
        $visual = $run->effectiveVisual() ?? ['findings' => []];
        $case = $run->exam->caseFile;
        $findings = array_map(fn (array $f) => [
            'id' => (string) ($f['id'] ?? ''),
            'fdi' => (string) ($f['fdi'] ?? ''),
            'teeth' => (string) ($f['teeth'] ?? ''),
            'category' => (string) ($f['category'] ?? ''),
            'label' => trim((string) ($f['label'] ?? '')),
            'description' => trim((string) ($f['description'] ?? '')),
            'certainty' => (string) ($f['certainty'] ?? ''),
            'rejected' => ($f['review_status'] ?? null) === 'rejected',
        ], $visual['findings'] ?? []);
        usort($findings, fn ($a, $b) => strcmp($a['id'], $b['id']));

        return [
            'schema' => self::SCHEMA,
            'exam' => ['id' => $run->exam_id, 'sha256' => $run->exam->sha256],
            'clinical_question' => trim(NotesSanitizer::clean((string) $case->clinical_question, $case->patient->name)),
            'findings' => $findings,
        ];
    }

    public static function hash(AnalysisRun $run): string
    {
        return hash('sha256', json_encode(self::canonical($run), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Estado do plano frente às entradas atuais:
     * none (sem plano), current (gerado para estas entradas), stale (entradas mudaram),
     * unverified (plano anterior a este controle: não dá para provar a correspondência).
     */
    public static function planState(AnalysisRun $run): string
    {
        if (! $run->evidence || in_array($run->evidence_status, ['unavailable', 'no_relevant_sources', null], true)) {
            return 'none';
        }
        $stored = $run->provenance['evidence']['input_hash'] ?? null;
        if (! is_string($stored)) {
            return 'unverified';
        }

        return hash_equals($stored, self::hash($run)) ? 'current' : 'stale';
    }
}
