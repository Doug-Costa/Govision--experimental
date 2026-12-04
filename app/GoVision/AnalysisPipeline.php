<?php

namespace App\GoVision;

use App\GoVision\Evidence\EvidenceConnector;
use App\GoVision\Evidence\EvidenceUnavailable;
use App\GoVision\Evidence\EvidenceValidator;
use App\GoVision\Upload\InspectedImage;
use App\GoVision\Upload\WorkingCopy;
use App\GoVision\Visual\InvalidVisualOutput;
use App\GoVision\Visual\ProviderFailure;
use App\GoVision\Visual\VisualProvider;
use App\GoVision\Visual\VisualResultValidator;
use App\Jobs\GoVision\RunEvidenceSearch;
use App\Jobs\GoVision\RunVisualAnalysis;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Exam;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Máquina de estados do contrato §2. Cada transição é um UPDATE condicional
// (status esperado -> novo), então um job repetido não processa duas vezes.
final class AnalysisPipeline
{
    public function __construct(
        private VisualProvider $visual,
        private VisualResultValidator $visualValidator,
        private EvidenceConnector $evidence,
        private EvidenceValidator $evidenceValidator,
    ) {}

    /** @return array{0: Exam, 1: AnalysisRun, 2: bool} exame, execução, criado agora */
    public function intake(CaseFile $case, InspectedImage $img, ?string $idempotencyKey, bool $sample = false): array
    {
        $disk = Storage::disk(config('govision.disk'));
        $result = DB::transaction(function () use ($case, $img, $idempotencyKey, $sample, $disk) {
            if ($idempotencyKey !== null) {
                $existing = Exam::where('owner_id', $case->owner_id)->where('case_id', $case->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if (! hash_equals($existing->sha256, $img->sha256)) {
                        throw new Upload\UploadRejected('UPLOAD_CONFLICT');
                    }

                    return [$existing, $existing->latestRun(), false];
                }
            }
            $exam = Exam::create([
                'owner_id' => $case->owner_id, 'case_id' => $case->id, 'sha256' => $img->sha256, 'mime' => $img->mime,
                'bytes' => strlen($img->bytes), 'width' => $img->width, 'height' => $img->height,
                'is_sample' => $sample, 'idempotency_key' => $idempotencyKey,
            ]);
            $disk->put($exam->originalPath(), $img->bytes);
            $run = AnalysisRun::create(['exam_id' => $exam->id, 'owner_id' => $case->owner_id, 'status' => AnalysisRun::QUEUED]);
            $case->update(['status' => 'processing']);
            $case->log('exam_uploaded', ['exam_id' => $exam->id, 'sample' => $sample]);

            return [$exam, $run, true];
        });
        if ($result[2]) {
            // Despacho só depois do commit (§2).
            RunVisualAnalysis::dispatch($result[1]->id)->afterCommit();
        }

        return $result;
    }

    public function runVisual(int $runId): void
    {
        if (! $this->transition($runId, [AnalysisRun::QUEUED], AnalysisRun::VISUAL)) {
            return;
        }
        $run = AnalysisRun::with('exam.caseFile.patient')->findOrFail($runId);
        $exam = $run->exam;
        $case = $exam->caseFile;
        $disk = Storage::disk(config('govision.disk'));
        $dir = $exam->runDir($run->id);
        $started = microtime(true);

        try {
            $copy = WorkingCopy::make($disk->get($exam->originalPath()));
            $disk->put($dir.'/working.png', $copy['bytes']);
            $raw = $this->visual->analyze($copy['bytes'], $copy['mime'], NotesSanitizer::clean((string) $case->clinical_question, $case->patient->name));
            $visual = $this->visualValidator->validate($raw);
        } catch (ProviderFailure $e) {
            $this->fail($run, 'visual', $e->errorCode, ['reason' => $e->reason]);

            return;
        } catch (InvalidVisualOutput $e) {
            $this->fail($run, 'visual', 'ANALYSIS_INVALID_OUTPUT', ['reason' => 'invalid:'.$e->getMessage()]);

            return;
        }

        $provenance = ['visual' => $this->visual->describe() + [
            'working_sha256' => $copy['sha256'], 'geometry' => $copy['geometry'],
            'seconds' => round(microtime(true) - $started, 2), 'at' => now()->toIso8601String(),
        ]];
        $disk->put($dir.'/visual.json', json_encode($visual, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if ($visual['code'] !== 'VISUAL_DRAFT_READY') {
            $run->update(['status' => AnalysisRun::REJECTED, 'code' => $visual['code'], 'visual' => $visual, 'provenance' => $provenance]);
            $case->update(['status' => 'draft']);
            $case->log('input_rejected', ['exam_id' => $exam->id, 'code' => $visual['code']]);

            return;
        }

        $annotations = $exam->is_sample ? SampleFixture::annotations($visual, $exam) : [];
        // Sugestões do modelo para os achados ainda sem marcação: o revisor confirma ou reposiciona.
        $annotations = array_merge($annotations, self::suggested($visual, $exam, array_column($annotations, 'finding_id')));
        if ($annotations !== []) {
            $disk->put($dir.'/annotations.json', json_encode($annotations, JSON_PRETTY_PRINT));
        }
        // annotation_review; a busca segue mesmo assim (§2). Só queueEvidence passa a EVIDENCE.
        $run->update([
            'status' => AnalysisRun::ANNOTATION,
            'visual' => $visual, 'annotations' => $annotations, 'provenance' => $provenance, 'code' => null, 'failed_stage' => null,
        ]);
        $this->queueEvidence($run->id);
    }

    // A geometria do marker é normalizada sobre a cópia de trabalho, que só é
    // reduzida (sem corte), então vale igual para o original. Na camada, o raio
    // exibido é 2·r·menor lado; por isso r = raio sugerido / 2.
    public static function suggested(array $visual, Exam $exam, array $skip = []): array
    {
        $out = [];
        foreach ($visual['findings'] as $f) {
            $m = $f['marker'] ?? null;
            if (! is_array($m) || in_array($f['id'], $skip, true)) {
                continue;
            }
            $out[] = [
                'finding_id' => $f['id'],
                'image_revision_id' => 'exam-'.$exam->id.'-original',
                'base_width' => $exam->width,
                'base_height' => $exam->height,
                'shape' => 'circle',
                'coords' => ['x' => $m['x'], 'y' => $m['y'], 'r' => round($m['r'] / 2, 4)],
                'color' => '#ffffff',
                'label' => ($f['teeth'] ?? '') !== '' ? $f['teeth'] : ($f['fdi'] ?? $f['id']),
                'category' => $f['category'] ?? 'other',
                'review_status' => 'suggested',
                'source' => 'model',
            ];
        }

        return $out;
    }

    // Uma única busca por vez (G15): a transição para EVIDENCE é atômica e não
    // aceita a própria origem, e o job ainda toma um lock exclusivo.
    public function queueEvidence(int $runId): bool
    {
        if ($this->transition($runId, [AnalysisRun::ANNOTATION, AnalysisRun::READY, AnalysisRun::RETRYABLE], AnalysisRun::EVIDENCE)) {
            RunEvidenceSearch::dispatch($runId)->afterCommit();

            return true;
        }

        return false;
    }

    public function runEvidence(int $runId): void
    {
        $lock = Cache::lock('gv-evidence-'.$runId, 330);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->runEvidenceLocked($runId);
        } finally {
            $lock->release();
        }
    }

    private function runEvidenceLocked(int $runId): void
    {
        $run = AnalysisRun::with('exam.caseFile')->find($runId);
        if (! $run || $run->status !== AnalysisRun::EVIDENCE || ! $run->visual) {
            return;
        }
        $visual = $run->effectiveVisual();
        $findingIds = array_column($visual['findings'], 'id');
        $request = [
            'schema_version' => '1',
            'analysis_ref' => hash_hmac('sha256', 'run:'.$run->id, (string) config('app.key')),
            'modality' => $visual['modality'],
            'limitations' => $visual['limitations'],
            'reviewed' => $run->visual_reviewed !== null,
            'summary' => (string) ($visual['summary'] ?? ''),
            // Plano de tratamento: achados descritos + pergunta já sem identificadores.
            'clinical_question' => NotesSanitizer::clean((string) $run->exam->caseFile->clinical_question, $run->exam->caseFile->patient->name),
            'quality' => $visual['quality'] ?? '',
            'laterality' => $visual['laterality'] ?? '',
            'findings' => array_map(fn ($f) => array_intersect_key($f, array_flip([
                'id', 'fdi', 'teeth', 'category', 'label', 'description', 'certainty', 'review_question', 'review_status',
            ])), $visual['findings']),
            'topics' => array_map(fn ($t) => $t + ['descriptions' => array_values(array_map(
                fn ($f) => $f['label'].': '.$f['description'],
                array_filter($visual['findings'], fn ($f) => in_array($f['id'], $t['finding_ids'], true)),
            ))], $visual['query_topics']),
        ];
        $prov = $run->provenance ?? [];
        // Calculado sobre o mesmo estado usado na consulta: se o revisor mudar algo
        // durante a busca, o plano já nasce marcado como desatualizado.
        $inputHash = ClinicalInput::hash($run);
        $inputVersion = (int) $run->review_version;
        try {
            $ev = $this->evidenceValidator->validate($this->evidence->search($request, $run->owner_id), $findingIds);
            $status = $ev['status'];
        } catch (EvidenceUnavailable) {
            $ev = null;
            $status = 'unavailable';
        }
        if ($ev !== null && $ev['figures'] !== []) {
            $ev = $this->storeFigures($run, $ev);
        }
        if ($ev !== null) {
            Storage::disk(config('govision.disk'))->put($run->exam->runDir($run->id).'/evidence.json', json_encode($ev, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $prov['evidence'] = $this->evidence->describe() + ['at' => now()->toIso8601String()];
        // Só um plano efetivamente obtido herda a impressão digital; falha mantém a do plano anterior.
        if ($ev !== null) {
            $prov['evidence'] += ['input_hash' => $inputHash, 'input_schema' => ClinicalInput::SCHEMA, 'input_review_version' => $inputVersion];
        } elseif (isset($run->provenance['evidence']['input_hash'])) {
            $prov['evidence'] += array_intersect_key($run->provenance['evidence'], array_flip(['input_hash', 'input_schema', 'input_review_version']));
        }
        // Visual e caso continuam disponíveis mesmo sem fontes (§7).
        $run->update([
            'status' => AnalysisRun::READY,
            'evidence_status' => $status,
            'evidence' => $ev ?? $run->evidence,
            'code' => match ($status) { 'unavailable' => 'EVIDENCE_UNAVAILABLE', 'no_relevant_sources' => 'NO_RELEVANT_SOURCES', default => null },
            'failed_stage' => $status === 'unavailable' ? 'evidence' : null,
            'provenance' => $prov,
        ]);
        // Job de exame antigo não mexe no estado do caso (G15).
        $case = $run->exam->caseFile;
        if ($case->status !== 'reviewed' && $case->latestExam()?->id === $run->exam_id) {
            $case->update(['status' => 'in_review']);
        }
    }

    // Figuras do plano ficam guardadas com a análise (nome = hash do recorte,
    // então um plano regerado não troca a imagem de uma revisão selada).
    // Figura que não baixa sai do texto em vez de virar imagem quebrada.
    private function storeFigures(AnalysisRun $run, array $ev): array
    {
        $disk = Storage::disk(config('govision.disk'));
        $kept = [];
        foreach ($ev['figures'] as $fig) {
            $hash = substr((string) ($fig['asset_id'] ?? ''), -64);
            $path = $run->exam->runDir($run->id).'/figures/'.$hash.'.png';
            $ok = preg_match('/^[a-f0-9]{64}$/D', $hash) && ($disk->exists($path)
                || (method_exists($this->evidence, 'figure') && ($png = $this->evidence->figure($fig['asset_id'])) !== null && $disk->put($path, $png)));
            if ($ok) {
                $kept[] = $fig;
            } else {
                foreach ($ev['items'] as $i => $item) {
                    $ev['items'][$i]['text'] = str_replace('[[figura:'.substr((string) ($fig['id'] ?? ''), 1).']]', '', $item['text']);
                }
            }
        }
        $ev['figures'] = $kept;

        return $ev;
    }

    // Execução presa (worker morto, timeout, despacho perdido) vira estado
    // recuperável em vez de carregamento infinito (G14–G16).
    public function reconcile(AnalysisRun $run): AnalysisRun
    {
        $limits = [AnalysisRun::QUEUED => 600, AnalysisRun::VISUAL => 360, AnalysisRun::ANNOTATION => 600, AnalysisRun::EVIDENCE => 420];
        $limit = $limits[$run->status] ?? null;
        if ($limit === null || $run->updated_at === null || $run->updated_at->gt(now()->subSeconds($limit))) {
            return $run;
        }
        $evidenceStage = in_array($run->status, [AnalysisRun::ANNOTATION, AnalysisRun::EVIDENCE], true) && $run->visual;
        $q = AnalysisRun::whereKey($run->id)->where('status', $run->status)->where('updated_at', $run->updated_at);
        $ok = $evidenceStage
            ? $q->update(['status' => AnalysisRun::READY, 'evidence_status' => 'unavailable', 'code' => 'EVIDENCE_UNAVAILABLE', 'failed_stage' => 'evidence', 'updated_at' => now()])
            : $q->update(['status' => AnalysisRun::RETRYABLE, 'code' => 'ANALYSIS_UNAVAILABLE', 'failed_stage' => 'visual', 'updated_at' => now()]);
        if ($ok === 1) {
            $case = $run->exam->caseFile;
            $case->log('analysis_reconciled', ['analysis_id' => $run->id, 'from' => $run->status]);
            if ($case->latestExam()?->id === $run->exam_id && $case->status !== 'reviewed') {
                $case->update(['status' => $evidenceStage ? 'in_review' : 'draft']);
            }
        }

        return $run->fresh();
    }

    // Retry reaproveita o que foi salvo: visual só se a etapa visual falhou;
    // evidência só refaz a busca, nunca a análise visual.
    public function retry(AnalysisRun $run, bool $refreshPlan = false): bool
    {
        if ($run->status === AnalysisRun::RETRYABLE && $run->failed_stage === 'visual') {
            if ($this->transition($run->id, [AnalysisRun::RETRYABLE], AnalysisRun::QUEUED, extra: ['attempt' => $run->attempt + 1])) {
                RunVisualAnalysis::dispatch($run->id);

                return true;
            }
        }
        if ($run->status === AnalysisRun::READY && ($run->evidence_status === 'unavailable' || $refreshPlan)
            && $run->exam->caseFile->status !== 'reviewed') {
            return $this->queueEvidence($run->id);
        }

        return false;
    }

    private function fail(AnalysisRun $run, string $stage, string $code, array $info): void
    {
        $prov = $run->provenance ?? [];
        $prov['failures'][] = ['stage' => $stage, 'attempt' => $run->attempt, 'at' => now()->toIso8601String()] + $info;
        $run->update(['status' => AnalysisRun::RETRYABLE, 'failed_stage' => $stage, 'code' => $code, 'provenance' => $prov]);
        $run->exam->caseFile->update(['status' => 'draft']);
    }

    private function transition(int $runId, array $from, string $to, array $extra = []): bool
    {
        $q = AnalysisRun::whereKey($runId)->whereIn('status', $from)->where('status', '!=', $to);

        return $q->update(['status' => $to, 'updated_at' => now()] + $extra) === 1;
    }
}
