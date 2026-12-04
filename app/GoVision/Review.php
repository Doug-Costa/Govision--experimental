<?php

namespace App\GoVision;

use App\GoVision\Auth\Viewer;
use App\Models\GoVision\AnalysisRun;

// Revisão profissional (auditoria G04–G06, G22).
// - Cada achado termina aceito, corrigido, rejeitado ou incluído pelo revisor.
// - Toda alteração exige a versão esperada (CAS): duas abas não se sobrescrevem.
// - Concluir exige zero pendências e grava um snapshot imutável; reabrir cria
//   uma versão sucessora sem apagar a anterior.
final class Review
{
    public const DONE = ['accepted', 'corrected', 'rejected', 'added', 'reviewed'];
    public const LABELS = ['accepted' => 'Aceito', 'reviewed' => 'Aceito', 'corrected' => 'Corrigido', 'rejected' => 'Rejeitado', 'added' => 'Incluído pelo revisor'];

    public static function done(array $f): bool
    {
        return in_array($f['review_status'] ?? null, self::DONE, true);
    }

    /** @return string[] IDs de achados ainda sem decisão */
    public static function pending(AnalysisRun $run): array
    {
        return array_values(array_map(fn ($f) => $f['id'], array_filter($run->effectiveVisual()['findings'] ?? [], fn ($f) => ! self::done($f))));
    }

    public static function sealed(AnalysisRun $run): bool
    {
        return $run->exam->caseFile->status === 'reviewed';
    }

    /**
     * Aplica $change(visual, annotations) com comparação atômica da versão.
     *
     * @throws ReviewConflict
     */
    public static function mutate(AnalysisRun $run, int $expected, callable $change): AnalysisRun
    {
        if ($run->status !== AnalysisRun::READY) {
            throw new ReviewConflict('not_ready');
        }
        if (self::sealed($run)) {
            throw new ReviewConflict('sealed');
        }
        if ($expected !== (int) $run->review_version) {
            throw new ReviewConflict('version');
        }
        $visual = $run->effectiveVisual();
        $annotations = $run->annotations ?? [];
        $change($visual, $annotations);
        $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        $ok = AnalysisRun::whereKey($run->id)->where('review_version', $expected)->where('status', AnalysisRun::READY)->update([
            'visual_reviewed' => json_encode($visual, $flags),
            'annotations' => json_encode(array_values($annotations), $flags),
            'review_version' => $expected + 1,
            'updated_at' => now(),
        ]) === 1;
        if (! $ok) {
            throw new ReviewConflict('version');
        }

        return $run->fresh();
    }

    /** @throws ReviewConflict */
    public static function conclude(AnalysisRun $run, int $expected, Viewer $viewer): array
    {
        if ($pending = self::pending($run)) {
            throw new ReviewConflict('pending', count($pending));
        }
        $snapshot = null;
        $run = self::mutate($run, $expected, function (array &$visual, array &$annotations) use (&$snapshot, $run, $viewer, $expected) {
            $exam = $run->exam;
            $snapshot = [
                'version' => $expected + 1,
                'sealed_at' => now()->toIso8601String(),
                'reviewer' => ['id' => $viewer->id, 'name' => $viewer->name],
                'exam' => ['id' => $exam->id, 'sha256' => $exam->sha256, 'width' => $exam->width, 'height' => $exam->height],
                'visual' => $visual,
                // Só marcações revisadas de achados não rejeitados entram no documento.
                'annotations' => array_values(array_filter($annotations, fn ($a) => ($a['review_status'] ?? null) === 'reviewed')),
                'evidence' => $run->evidence,
                'evidence_status' => $run->evidence_status,
                'provenance' => $run->provenance,
                'renderer' => AnnotationRenderer::VERSION,
            ];
        });
        $snapshots = $run->snapshots ?? [];
        $snapshots[] = $snapshot;
        $run->update(['snapshots' => $snapshots, 'reviewed_at' => now()]);
        $case = $run->exam->caseFile;
        $case->update(['status' => 'reviewed', 'reviewed_at' => now()]);
        $case->log('review_concluded', ['analysis_id' => $run->id, 'version' => $snapshot['version'], 'reviewer' => $viewer->id]);

        return $snapshot;
    }

    public static function latestSnapshot(AnalysisRun $run, ?int $version = null): ?array
    {
        $all = $run->snapshots ?? [];
        if ($version !== null) {
            foreach ($all as $s) {
                if ((int) $s['version'] === $version) {
                    return $s;
                }
            }

            return null;
        }

        return $all ? end($all) : null;
    }
}
