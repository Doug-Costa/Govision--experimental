<?php

namespace Tests\Feature\GoVision;

use App\GoVision\ClinicalInput;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// GV-01: o plano fica preso às entradas clínicas que o geraram.
class PlanCoherenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo']]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Coerência', 'clinical_question' => 'dor no 36']);
        $this->as()->post('/casos/1/exames', ['image' => UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png())], ['Accept' => 'application/json'])->assertStatus(202);
    }

    private function as()
    {
        return $this->withSession(['govision.user' => ['id' => 7, 'name' => 'Dra. Demo']]);
    }

    private function analysis(): AnalysisRun
    {
        return AnalysisRun::find(1);
    }

    public function test_plan_records_input_hash_and_starts_current(): void
    {
        $r = $this->analysis();
        $this->assertSame(AnalysisRun::READY, $r->status);
        $this->assertSame(ClinicalInput::hash($r), $r->provenance['evidence']['input_hash']);
        $this->assertSame('current', ClinicalInput::planState($r));
        $this->as()->get('/casos/1')->assertOk()->assertDontSee('Plano desatualizado');
    }

    public function test_accepting_or_moving_a_mark_keeps_plan_current(): void
    {
        $this->as()->post('/analises/1/achados/f1', ['version' => $this->analysis()->review_version]);
        $this->as()->postJson('/analises/1/achados/f1', ['version' => $this->analysis()->review_version, 'x' => 0.4, 'y' => 0.5, 'lx' => 0.2, 'ly' => 0.8])->assertOk();
        $this->assertSame('current', ClinicalInput::planState($this->analysis()));
        // Sem pendências e plano atual: sela com o plano.
        $this->as()->post('/casos/1/concluir', ['version' => $this->analysis()->review_version])->assertRedirect('/casos/1')->assertSessionHasNoErrors();
        $snap = $this->analysis()->snapshots[0];
        $this->assertSame(['current', $this->analysis()->evidence], [$snap['plan']['state'], $snap['evidence']]);
    }

    public function test_clinical_correction_makes_plan_stale_and_blocks_sealing(): void
    {
        $this->as()->post('/analises/1/achados/f1/corrigir', ['version' => $this->analysis()->review_version, 'label' => 'Lesão a conferir', 'category' => 'lesion', 'fdi' => '46', 'description' => 'Corrigido.']);
        $this->assertSame('stale', ClinicalInput::planState($this->analysis()));
        $this->as()->get('/casos/1')->assertSee('Plano desatualizado')->assertSee('Os achados mudaram')->assertSee('Gerado para achados anteriores');
        $this->as()->get('/casos/1/relatorio')->assertSee('Gere o plano de novo antes de concluir');
        $this->as()->post('/casos/1/concluir', ['version' => $this->analysis()->review_version])
            ->assertSessionHasErrors(['review' => 'O plano de tratamento foi gerado para achados diferentes dos atuais. Gere o plano de novo com os achados revisados ou conclua sem o plano antigo.']);
        $this->assertNull($this->analysis()->snapshots);
    }

    public function test_rejecting_or_adding_a_finding_also_makes_plan_stale(): void
    {
        $this->as()->post('/analises/1/achados', ['version' => $this->analysis()->review_version, 'label' => 'Terceiro molar incluso', 'category' => 'position', 'fdi' => '38']);
        $this->assertSame('stale', ClinicalInput::planState($this->analysis()));
        $this->as()->post('/analises/1/retry', ['refresh' => 1]);
        $this->assertSame('current', ClinicalInput::planState($this->analysis()));
        $this->as()->post('/analises/1/achados/f1/rejeitar', ['version' => $this->analysis()->review_version, 'reason' => 'teste']);
        $this->assertSame('stale', ClinicalInput::planState($this->analysis()));
    }

    public function test_explicit_omission_seals_without_old_plan(): void
    {
        $this->as()->post('/analises/1/achados/f1/corrigir', ['version' => $this->analysis()->review_version, 'label' => 'Outro', 'category' => 'lesion', 'fdi' => '46']);
        $this->as()->post('/casos/1/concluir', ['version' => $this->analysis()->review_version, 'omit_plan' => 1])
            ->assertRedirect('/casos/1')->assertSessionHas('status', 'Revisão concluída e selada (versão '.$this->analysis()->review_version.'). O plano anterior não foi incluído.');
        $snap = $this->analysis()->snapshots[0];
        $this->assertSame([null, 'omitted_stale', 'omitted_stale'], [$snap['evidence'], $snap['evidence_status'], $snap['plan']['state']]);
        $this->assertNotSame($snap['clinical_input']['hash'], $snap['plan']['input_hash']);
        // O plano antigo continua guardado na análise para auditoria; só não entra no documento.
        $this->assertNotNull($this->analysis()->evidence);
        $this->as()->get('/casos/1/relatorio')->assertOk()->assertSee('Por decisão do revisor, ele não foi incluído');
        $this->assertSame('omitted_stale', CaseFile::find(1)->events()->where('kind', 'review_concluded')->first()->data['plan']);
    }

    public function test_omit_flag_is_ignored_when_plan_is_current(): void
    {
        $this->as()->post('/analises/1/achados/f1', ['version' => $this->analysis()->review_version]);
        $this->as()->post('/casos/1/concluir', ['version' => $this->analysis()->review_version, 'omit_plan' => 1]);
        $snap = $this->analysis()->snapshots[0];
        $this->assertSame('current', $snap['plan']['state']);
        $this->assertNotNull($snap['evidence']);
    }

    public function test_plan_without_fingerprint_is_unverified(): void
    {
        // Plano gerado antes deste controle (produção atual): não dá para provar a correspondência.
        $r = $this->analysis();
        $prov = $r->provenance;
        unset($prov['evidence']['input_hash']);
        $r->update(['provenance' => $prov]);
        $this->assertSame('unverified', ClinicalInput::planState($this->analysis()));
        $this->as()->post('/analises/1/achados/f1', ['version' => $this->analysis()->review_version]);
        $this->as()->get('/casos/1')->assertSee('anterior ao controle de correspondência');
        $this->as()->post('/casos/1/concluir', ['version' => $this->analysis()->review_version])->assertSessionHasErrors('review');
    }

    public function test_hash_ignores_geometry_and_tracks_question(): void
    {
        $r = $this->analysis();
        $before = ClinicalInput::hash($r);
        $r->update(['annotations' => [['finding_id' => 'f1', 'coords' => ['x' => 0.9, 'y' => 0.9]]]]);
        $this->assertSame($before, ClinicalInput::hash($this->analysis()));
        CaseFile::find(1)->update(['clinical_question' => 'dor no 46']);
        $this->assertNotSame($before, ClinicalInput::hash($this->analysis()));
    }
}
