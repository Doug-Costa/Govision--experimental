<?php

namespace Tests\Feature\GoVision;

use App\GoVision\AnalysisPipeline;
use App\GoVision\Upload\ImageInspector;
use App\GoVision\Upload\UploadRejected;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PipelineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.evidence.driver' => 'fixture']);
    }

    public static function png(int $w = 1200, int $h = 600, string $fmt = 'png'): string
    {
        $im = imagecreatetruecolor($w, $h);
        for ($x = 0; $x < $w; $x += 40) {
            imagefilledrectangle($im, $x, 0, $x + 20, $h, imagecolorallocate($im, 90, 90, 90));
        }
        ob_start();
        $fmt === 'jpeg' ? imagejpeg($im) : ($fmt === 'webp' ? imagewebp($im) : imagepng($im));

        return (string) ob_get_clean();
    }

    private function caseWith(string $notes = 'dor no 36'): CaseFile
    {
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);

        return CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Avaliação', 'clinical_question' => $notes]);
    }

    private function analyze(CaseFile $case, ?string $key = null, bool $sample = false): AnalysisRun
    {
        [, $run] = app(AnalysisPipeline::class)->intake($case, app(ImageInspector::class)->inspectBytes(self::png()), $key, $sample);

        return $run->fresh();
    }

    public function test_audit_operation_idempotency_reconcile_exclusive_and_refresh(): void
    {
        $pipeline = app(AnalysisPipeline::class);
        $case = $this->caseWith();
        // G17: mesma chave com outro conteúdo = conflito; mesmo conteúdo = mesmo exame.
        $first = $this->analyze($case, 'chave-idempotente-0001');
        $this->assertSame($first->id, $this->analyze($case, 'chave-idempotente-0001')->id);
        try {
            $pipeline->intake($case, app(ImageInspector::class)->inspectBytes(self::png(1300, 650)), 'chave-idempotente-0001');
            $this->fail('conteúdo diferente aceito');
        } catch (UploadRejected $e) {
            $this->assertSame('UPLOAD_CONFLICT', $e->errorCode);
        }

        // G15: com a busca já em andamento, não há segundo despacho.
        AnalysisRun::whereKey($first->id)->update(['status' => AnalysisRun::EVIDENCE]);
        $this->assertFalse($pipeline->queueEvidence($first->id));

        // Execução presa na busca vira READY com plano indisponível (visual preservado).
        AnalysisRun::whereKey($first->id)->update(['updated_at' => now()->subMinutes(30)]);
        $r = $pipeline->reconcile(AnalysisRun::find($first->id));
        $this->assertSame([AnalysisRun::READY, 'unavailable', 'EVIDENCE_UNAVAILABLE'], [$r->status, $r->evidence_status, $r->code]);
        $this->assertNotEmpty($r->visual);

        // Presa na etapa visual: estado recuperável, não carregamento infinito.
        AnalysisRun::whereKey($first->id)->update(['status' => AnalysisRun::VISUAL, 'updated_at' => now()->subMinutes(30)]);
        $this->assertSame(AnalysisRun::RETRYABLE, $pipeline->reconcile(AnalysisRun::find($first->id))->status);

        // Refazer o plano depois da revisão; caso selado não aceita.
        $second = $this->analyze($this->caseWith());
        $this->assertTrue($pipeline->retry($second, refreshPlan: true));
        $this->assertSame(AnalysisRun::READY, $second->fresh()->status);
        $second->exam->caseFile->update(['status' => 'reviewed']);
        $this->assertFalse($pipeline->retry($second->fresh(), refreshPlan: true));
    }

    public function test_happy_path_reaches_ready_with_artifacts(): void
    {
        $case = $this->caseWith();
        $run = $this->analyze($case, sample: true);
        $this->assertSame(AnalysisRun::READY, $run->status);
        $this->assertSame('partial', $run->evidence_status);
        $this->assertSame('reviewed', $run->annotations[0]['review_status']);
        $this->assertSame('in_review', $case->fresh()->status);
        $dir = $run->exam->runDir($run->id);
        foreach (['working.png', 'visual.json', 'annotations.json', 'evidence.json'] as $f) {
            Storage::disk('govision')->assertExists($dir.'/'.$f);
        }
        Storage::disk('govision')->assertExists($run->exam->originalPath());
        // Caminho só com IDs, sem dados do paciente.
        $this->assertStringNotContainsString('Paciente', $run->exam->originalPath());
    }

    public function test_model_marker_becomes_suggestion_and_case_still_reaches_ready(): void
    {
        $run = $this->analyze($this->caseWith());
        $this->assertSame(AnalysisRun::READY, $run->status);
        $this->assertCount(1, $run->annotations);
        $a = $run->annotations[0];
        $this->assertSame(['f1', 'suggested', 'model', '36'], [$a['finding_id'], $a['review_status'], $a['source'], $a['label']]);
        // Raio da camada = 2·r·menor lado, então r guardado = raio sugerido / 2.
        $this->assertSame(['x' => 0.655, 'y' => 0.7, 'r' => 0.035], $a['coords']);
        // Sugestão não entra no PNG anotado nem no relatório.
        $this->assertNull(\App\GoVision\AnnotationRenderer::render($run));
    }

    public function test_category_teeth_and_structured_report_are_sanitized(): void
    {
        $v = (new \App\GoVision\Visual\FakeVisualProvider)->analyze('', 'image/png', '');
        $v['findings'][0]['category'] = 'diagnostico';
        $v['findings'][0]['teeth'] = '<script>';
        $v['report']['teeth_present'] = ['11', '99', 'x', '11', 12];
        $v['report']['adjacent_structures'][] = ['structure' => '', 'observation' => 'sem nome'];
        $v['report']['dental_periapical'] = str_repeat('a', 5000);
        $out = (new \App\GoVision\Visual\VisualResultValidator)->validate($v);
        $this->assertSame('other', $out['findings'][0]['category']);
        $this->assertSame('36', $out['findings'][0]['teeth']); // cai para o FDI
        $this->assertSame(['11', '12'], $out['report']['teeth_present']);
        $this->assertCount(1, $out['report']['adjacent_structures']);
        $this->assertSame(1500, mb_strlen($out['report']['dental_periapical']));
        $this->assertSame('34–36', \App\GoVision\Visual\VisualResultValidator::teeth(' 34–36 ', null));

        // Rejeição: report sempre null.
        $rej = (new \App\GoVision\Visual\FakeVisualProvider)->analyze('', 'image/png', '[fake:not_radiograph]');
        $rej['report'] = ['teeth_present' => ['11']];
        $this->assertNull((new \App\GoVision\Visual\VisualResultValidator)->validate($rej)['report']);
    }

    public function test_audit_g01_g02_quality_gate_fdi_sets_and_inventory_conflicts(): void
    {
        $validator = new \App\GoVision\Visual\VisualResultValidator;
        $fake = new \App\GoVision\Visual\FakeVisualProvider;
        // G01: rascunho com qualidade insuficiente vira rejeição, sem achados.
        $v = $fake->analyze('', 'image/png', '');
        $v['quality'] = 'insufficient';
        $out = $validator->validate($v);
        $this->assertSame(['INSUFFICIENT_QUALITY', [], null], [$out['code'], $out['findings'], $out['report']]);
        $v['quality'] = 'unknown';
        $this->assertSame('UNDETERMINED_INPUT', $validator->validate($v)['code']);
        // G02: permanentes 11–48, decíduos 51–85; 19, 58, 86, 88 e 90 são inválidos.
        foreach (['11', '18', '48', '51', '55', '85'] as $ok) {
            $this->assertTrue(\App\GoVision\Fdi::valid($ok), $ok);
        }
        foreach (['19', '58', '86', '88', '90', '09', '1', '111'] as $bad) {
            $this->assertFalse(\App\GoVision\Fdi::valid($bad), $bad);
        }
        // Inventário: dente nas duas listas sai de presentes e gera conflito; achado em dente ausente idem.
        $v = $fake->analyze('', 'image/png', '');
        $v['report']['teeth_present'] = ['16', '36', '58'];
        $v['report']['teeth_not_identified'] = ['36', '48'];
        $out = $validator->validate($v);
        $this->assertSame(['16'], $out['report']['teeth_present']);
        $this->assertCount(2, $out['report']['conflicts']);
    }

    public function test_invalid_marker_is_dropped_without_rejecting_output(): void
    {
        $m = \App\GoVision\Visual\VisualResultValidator::class;
        $this->assertNull($m::marker(['x' => 1.4, 'y' => 0.5, 'r' => 0.05]));
        $this->assertNull($m::marker(['x' => 0.5, 'y' => 0.5]));
        $this->assertNull($m::marker('0.5,0.5'));
        $this->assertSame(['x' => 0.5, 'y' => 0.5, 'r' => 0.15], $m::marker(['x' => 0.5, 'y' => 0.5, 'r' => 3]));
        $base = (new \App\GoVision\Visual\FakeVisualProvider)->analyze('', 'image/png', '');
        $base['findings'][0]['fdi'] = '48/38';
        $this->assertNull((new $m)->validate($base)['findings'][0]['fdi']);
        $this->assertSame([], \App\GoVision\AnalysisPipeline::suggested(['findings' => [['id' => 'f1', 'fdi' => null, 'marker' => null]]], new \App\Models\GoVision\Exam));
    }

    public function test_rejections_keep_case_open_for_replacement(): void
    {
        foreach (['not_radiograph' => 'NOT_RADIOGRAPH', 'wrong_modality' => 'WRONG_MODALITY', 'insufficient' => 'INSUFFICIENT_QUALITY', 'undetermined' => 'UNDETERMINED_INPUT'] as $trigger => $code) {
            $case = $this->caseWith("[fake:$trigger]");
            $run = $this->analyze($case);
            $this->assertSame(AnalysisRun::REJECTED, $run->status, $trigger);
            $this->assertSame($code, $run->code);
            $this->assertSame('draft', $case->fresh()->status);
            // Nova imagem: novo exame no mesmo caso, anterior preservado.
            $case->update(['clinical_question' => 'ok']);
            $second = $this->analyze($case);
            $this->assertSame(AnalysisRun::READY, $second->status);
            $this->assertSame(2, $case->exams()->count());
        }
    }

    public function test_provider_failures_are_retryable_and_never_classify_image(): void
    {
        foreach (['timeout' => 'ANALYSIS_UNAVAILABLE', 'refusal' => 'ANALYSIS_UNAVAILABLE', 'invalid' => 'ANALYSIS_INVALID_OUTPUT'] as $trigger => $code) {
            $case = $this->caseWith("[fake:$trigger]");
            $run = $this->analyze($case);
            $this->assertSame(AnalysisRun::RETRYABLE, $run->status);
            $this->assertSame('visual', $run->failed_stage);
            $this->assertSame($code, $run->code);
            $this->assertNull($run->visual);

            $case->update(['clinical_question' => 'ok']);
            $this->assertTrue(app(AnalysisPipeline::class)->retry($run));
            $run = $run->fresh();
            $this->assertSame(AnalysisRun::READY, $run->status);
            $this->assertSame(2, $run->attempt);
            $this->assertSame(1, $run->exam->runs()->count(), 'retry reaproveita a execução');
        }
    }

    public function test_evidence_failure_keeps_visual_and_retries_only_search(): void
    {
        config(['govision.evidence.driver' => 'fixture']);
        $case = $this->caseWith();
        $run = $this->analyze($case);
        $visualBefore = $run->visual;
        // Força indisponibilidade na próxima busca.
        $v = $run->visual;
        $v['query_topics'][0]['query'] .= ' [fake:evidence_down]';
        $run->update(['visual' => $v, 'status' => AnalysisRun::EVIDENCE]);
        app(AnalysisPipeline::class)->runEvidence($run->id);
        $run = $run->fresh();
        $this->assertSame(AnalysisRun::READY, $run->status);
        $this->assertSame('unavailable', $run->evidence_status);
        $this->assertSame('EVIDENCE_UNAVAILABLE', $run->code);

        $v['query_topics'][0]['query'] = $visualBefore['query_topics'][0]['query'];
        $run->update(['visual' => $v]);
        $prov = $run->provenance['visual'];
        $this->assertTrue(app(AnalysisPipeline::class)->retry($run));
        $run = $run->fresh();
        $this->assertSame('partial', $run->evidence_status);
        $this->assertSame($prov, $run->provenance['visual'], 'retry de evidência não refaz a análise visual');
    }

    public function test_idempotent_upload(): void
    {
        $case = $this->caseWith();
        $a = $this->analyze($case, 'k1');
        $b = $this->analyze($case, 'k1');
        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, $case->exams()->count());
    }

    public function test_upload_validation_codes(): void
    {
        $i = app(ImageInspector::class);
        $expect = function (string $bytes, string $code) use ($i) {
            try {
                $i->inspectBytes($bytes);
                $this->fail($code);
            } catch (UploadRejected $e) {
                $this->assertSame($code, $e->errorCode);
            }
        };
        $expect('%PDF-1.4 not an image', 'UPLOAD_UNSUPPORTED_FORMAT');
        $expect(substr(self::png(), 0, 60), 'UPLOAD_UNREADABLE');
        $expect('', 'UPLOAD_INTERRUPTED');
        config(['govision.upload.max_pixels' => 100_000]);
        $expect(self::png(1200, 600), 'UPLOAD_DIMENSIONS_TOO_LARGE');
        config(['govision.upload.max_pixels' => 40_000_000, 'govision.upload.max_bytes' => 100]);
        $expect(self::png(), 'UPLOAD_TOO_LARGE');
        config(['govision.upload.max_bytes' => 10 * 1024 * 1024]);
        foreach (['png' => 'image/png', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp'] as $fmt => $mime) {
            $this->assertSame($mime, $i->inspectBytes(self::png(800, 400, $fmt))->mime);
        }
    }
}
