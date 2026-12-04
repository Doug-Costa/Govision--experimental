<?php

namespace Tests\Feature\GoVision;

use App\GoVision\Phase\CaseMemory;
use App\GoVision\Phase\ConsolidationValidator;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\CasePhase;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Experimento, fase 2: caso com hash próprio, fases consolidadas e memória do caso.
class CasePhasesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.phase.driver' => 'fake', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo']]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Acompanhamento 36', 'clinical_question' => 'dor no 36']);
        // Exame 1: panorâmica analisada (achado f1 no 36). Exame 2: periapical anexada, sem análise.
        $this->as()->post('/casos/1/exames', ['image' => UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png(1200, 600))], ['Accept' => 'application/json'])->assertStatus(202);
        $this->as()->post('/analises/1/achados/f1', ['version' => \App\Models\GoVision\AnalysisRun::find(1)->review_version]);
        $this->as()->post('/casos/1/anexos', ['batch' => str_repeat('a', 32),
            'files' => [0 => UploadedFile::fake()->createWithContent('peri.png', PipelineTest::png(400, 500))],
            'meta' => [0 => ['modality' => 'periapical', 'acquired_on' => '2026-11-20', 'region' => '36']]]);
        $this->as()->post('/casos/1/informacoes', ['category' => 'symptoms', 'body' => 'Dor ao frio no 36 há uma semana.']);
    }

    private function as(int $id = 7, string $name = 'Dra. Demo')
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => $name]]);
    }

    private function noteKey(): string
    {
        return CaseNoteRevision::first()->note_key;
    }

    private function openPhase(array $extra = []): CasePhase
    {
        $this->as()->post('/casos/1/fases', $extra + ['title' => 'Avaliação inicial', 'question' => 'conduta para o 36', 'exams' => [1, 2], 'notes' => [$this->noteKey()]])
            ->assertRedirect('/casos/1/fases/'.(CasePhase::max('number')));

        return CasePhase::orderByDesc('id')->first();
    }

    public function test_case_has_own_uid_and_stable_address(): void
    {
        $c = CaseFile::find(1);
        $this->assertMatchesRegularExpression('/^cs_[0-9a-z]{26}$/', $c->uid);
        $this->as()->get('/c/'.$c->uid)->assertRedirect('/casos/1/fases');
        $this->as(99)->get('/c/'.$c->uid)->assertNotFound();
        $this->as()->get('/casos/1/fases')->assertOk()->assertSee($c->uid)->assertSee('Vazia até a primeira fase selada');
    }

    public function test_phase_integrates_inputs_searches_and_seals_into_memory(): void
    {
        $this->as()->get('/casos/1/fases/nova')->assertOk()->assertSee('Fase 1')->assertSee('Achados revisados entram como base')->assertSee('A IA lê a imagem nesta fase')->assertSee('Dor ao frio');
        $phase = $this->openPhase();
        $this->assertSame(CasePhase::READY, $phase->status);
        $this->assertSame('achado-36', $phase->proposal['problems'][0]['key']);
        $this->assertSame('new', $phase->proposal['problems'][0]['status']);
        $this->assertSame([2], array_column($phase->proposal['image_observations'], 'exam_id'), 'imagem sem análise é lida na fase');
        $this->assertSame(['p1' => 'achado-36'], $phase->evidence['problem_map']);
        $this->assertSame([2, 1], $phase->provenance['consolidation']['images'], 'imagem sem análise vai primeiro');
        $this->as()->get('/casos/1/fases/1')->assertOk()->assertSee('Síntese integrada')->assertSee('Simulação')
            ->assertSee('Região coronária a esclarecer')->assertSee('Selar fase 1')->assertSee('Acervo:');

        // Texto clínico criptografado em repouso.
        $raw = DB::table('gv_case_phases')->first();
        foreach (['inputs', 'proposal', 'question'] as $col) {
            $this->assertStringNotContainsString('36', (string) $raw->{$col}, $col.' em claro');
        }

        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $phase->input_hash, 'problems' => ['achado-36'], 'plan' => ['conferir-achado-36']])
            ->assertRedirect('/casos/1/fases')->assertSessionHas('status');
        $phase->refresh();
        $this->assertTrue($phase->sealed());
        $mem = CaseFile::find(1)->memory();
        $this->assertSame([1, 'active', 'new'], [$mem['phase'], $mem['problems'][0]['state'], $mem['problems'][0]['last_change']]);
        $this->assertSame('planned', $mem['plan'][0]['state']);
        $this->as()->get('/casos/1/fases')->assertOk()->assertSee('odo-tooth is-active', false)->assertSee('Atualizada na fase 1')->assertSee('Conferência clínica');
        $this->as()->get('/casos/1/linha-do-tempo')->assertSee('Fase selada e memória atualizada · fase 1');
        // Selada não aceita nova selagem.
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $phase->input_hash])->assertSessionHasErrors('phase');
    }

    public function test_next_phase_carries_memory_and_keeps_previous_immutable(): void
    {
        $p1 = $this->openPhase();
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $p1->input_hash, 'problems' => ['achado-36'], 'plan' => ['conferir-achado-36']]);
        $memory1 = $p1->fresh()->memory_after;

        $this->as()->post('/casos/1/informacoes', ['category' => 'return', 'body' => 'Retorno: queixa do 36 resolvida após tratamento.']);
        $newNote = CaseNoteRevision::orderByDesc('id')->first()->note_key;
        $this->as()->get('/casos/1/fases/nova')->assertOk()->assertSee('Já usado na fase 1')->assertSee('parte da memória selada na fase 1');
        $p2 = $this->openPhase(['title' => 'Reavaliação', 'exams' => [1], 'notes' => [$newNote]]);
        $this->assertSame(2, $p2->number);
        $this->assertSame($p1->id, $p2->previous_phase_id);
        $resolved = collect($p2->proposal['problems'])->firstWhere('key', 'achado-36');
        $this->assertSame('resolved', $resolved['status']);
        $this->as()->post('/casos/1/fases/2/selar', ['input_hash' => $p2->input_hash, 'problems' => ['achado-36'], 'plan' => []]);

        $mem = CaseFile::find(1)->memory();
        $problem = $mem['problems'][0];
        $this->assertSame(['resolved', 1, 2], [$problem['state'], $problem['since_phase'], $problem['updated_phase']]);
        $this->assertSame([1, 2], array_column($problem['history'], 'phase'));
        $this->assertSame('planned', $mem['plan'][0]['state'], 'item não revisado nesta fase continua como estava');
        $this->assertSame($memory1, $p1->fresh()->memory_after, 'fase anterior não muda');
        $this->as()->get('/casos/1/fases')->assertSee('odo-tooth is-resolved', false)->assertSee('Fase 2</a> · Resolvido', false);
    }

    public function test_changed_input_blocks_sealing_until_regenerated(): void
    {
        $phase = $this->openPhase();
        $this->as()->post('/casos/1/informacoes/'.$this->noteKey().'/revisar', ['category' => 'symptoms', 'body' => 'Dor ao frio e ao mastigar no 36.', 'expected_revision' => 1]);
        $this->as()->get('/casos/1/fases/1')->assertSee('Consolidação desatualizada')->assertDontSee('Selar fase 1');
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $phase->input_hash, 'problems' => ['achado-36']])
            ->assertSessionHasErrors(['phase' => 'Exames, achados ou informações escolhidos mudaram depois da consolidação. Refaça a consolidação antes de selar.']);
        $this->assertSame(CasePhase::READY, $phase->fresh()->status);

        $this->as()->post('/casos/1/fases/1/refazer')->assertRedirect('/casos/1/fases/1');
        $fresh = $phase->fresh();
        $this->assertSame(2, $fresh->inputs['notes'][0]['revision']);
        $this->assertNotSame($phase->input_hash, $fresh->input_hash);
        // Hash antigo (outra aba) é recusado; o atual sela.
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $phase->input_hash])->assertSessionHasErrors('phase');
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $fresh->input_hash, 'problems' => ['achado-36']])->assertSessionHasNoErrors();
    }

    public function test_reviewer_choice_is_recorded_and_respected(): void
    {
        $phase = $this->openPhase();
        $this->as()->post('/casos/1/fases/1/selar', ['input_hash' => $phase->input_hash, 'problems' => [], 'plan' => ['conferir-achado-36', 'inventado']]);
        $phase->refresh();
        $this->assertSame(['achado-36'], $phase->provenance['seal']['dropped_problems']);
        $this->assertSame(['conferir-achado-36'], $phase->provenance['seal']['kept_plan']);
        $mem = $phase->memory_after;
        $this->assertSame([], $mem['problems']);
        $this->assertSame([], $mem['plan'][0]['problem_keys'], 'item não aponta para problema fora da memória');
    }

    public function test_one_open_phase_idempotency_and_discard(): void
    {
        $key = str_repeat('i', 32);
        $this->openPhase(['idempotency_key' => $key]);
        $this->openPhase(['idempotency_key' => $key]);
        $this->assertSame(1, CasePhase::count());
        $this->as()->get('/casos/1/fases/nova')->assertRedirect('/casos/1/fases/1');
        $this->as()->post('/casos/1/fases', ['title' => 'Outra', 'exams' => [1]])->assertRedirect('/casos/1/fases')->assertSessionHasErrors('phase');
        $this->as()->post('/casos/1/fases/1/descartar')->assertRedirect('/casos/1/fases');
        $this->assertSame(0, CasePhase::count());
        $this->as()->post('/casos/1/fases', ['title' => 'Vazia', 'exams' => [], 'notes' => []])->assertSessionHasErrors('exams');
    }

    public function test_consolidation_failure_is_recoverable_and_writes_nothing(): void
    {
        $phase = $this->openPhase(['question' => '[fake:phase_down]']);
        $this->assertSame([CasePhase::FAILED, 'consolidation'], [$phase->status, $phase->failed_stage]);
        $this->as()->get('/casos/1/fases/1')->assertSee('integração dos exames foi interrompida')->assertSee('Refazer consolidação');
        $this->assertSame(0, CaseFile::find(1)->memory()['phase']);
        $this->assertSame('timeout', $phase->provenance['failures'][0]['reason']);
    }

    public function test_other_account_and_other_case_inputs_are_refused(): void
    {
        $this->openPhase();
        foreach (['/casos/1/fases', '/casos/1/fases/nova', '/casos/1/fases/1', '/casos/1/fases/1/estado'] as $url) {
            $this->as(99)->get($url)->assertNotFound();
        }
        foreach (['/casos/1/fases', '/casos/1/fases/1/selar', '/casos/1/fases/1/refazer', '/casos/1/fases/1/descartar'] as $url) {
            $this->as(99)->post($url, ['title' => 'x', 'exams' => [1], 'input_hash' => str_repeat('a', 64)])->assertNotFound();
        }
        // Exame de outro caso do mesmo dono não entra na seleção.
        $other = CaseFile::create(['owner_id' => 7, 'patient_id' => 1, 'title' => 'Outro']);
        $this->as()->post('/casos/'.$other->id.'/fases', ['title' => 'x', 'exams' => [1, 2]])->assertSessionHasErrors('exams');
    }

    public function test_validator_drops_invented_references_and_downgrades_claims(): void
    {
        $inputs = ['question' => '', 'exams' => [['id' => 5, 'modality' => 'periapical', 'analysis' => null]], 'notes' => [['note_key' => str_repeat('n', 32)]]];
        $memory = CaseMemory::empty();
        $out = (new ConsolidationValidator)->validate([
            'schema_version' => '1', 'summary' => 's', 'evolution' => '',
            'problems' => [
                ['key' => 'Lesão 36!', 'title' => 'Lesão no 36', 'teeth' => ['36', '99', 'x'], 'status' => 'worsened', 'certainty' => 'professional', 'description' => 'd',
                    'basis' => [['kind' => 'exam', 'ref' => '5'], ['kind' => 'exam', 'ref' => '777'], ['kind' => 'memory', 'ref' => 'nao-existe']]],
                ['key' => 'sem-base', 'title' => 'Sem base', 'teeth' => [], 'status' => 'new', 'certainty' => 'descriptive', 'description' => '', 'basis' => []],
            ],
            'image_observations' => [['exam_id' => 5, 'observation' => 'radiolucidez', 'teeth' => ['36'], 'certainty' => 'descriptive'], ['exam_id' => 1, 'observation' => 'x', 'teeth' => [], 'certainty' => 'descriptive']],
            'plan_items' => [['key' => 'p', 'procedure' => 'Avaliar', 'teeth' => ['36'], 'problem_keys' => ['lesao-no-36', 'fantasma'], 'priority' => 'high', 'sequence' => 0, 'status' => 'completed', 'rationale' => '']],
            'limitations' => [], 'missing_information' => [],
        ], $inputs, $memory);
        $p = $out['problems'][0];
        $this->assertSame(['lesao-no-36', ['36'], 'new', 'descriptive'], [$p['key'], $p['teeth'], $p['status'], $p['certainty']]);
        $this->assertSame([['kind' => 'exam', 'ref' => '5']], $p['basis']);
        $this->assertTrue($out['problems'][1]['unsupported']);
        $this->assertSame([5], array_column($out['image_observations'], 'exam_id'));
        $this->assertSame(['lesao-no-36'], $out['plan_items'][0]['problem_keys']);
        $this->assertSame(['proposed', 1], [$out['plan_items'][0]['status'], $out['plan_items'][0]['sequence']]);
    }

    public function test_internal_ids_do_not_leak_into_clinical_text(): void
    {
        $k = str_repeat('k', 32);
        $out = (new ConsolidationValidator)->validate(['schema_version' => '1', 'summary' => "Sensibilidade ao frio (registro $k). Ver $k.", 'evolution' => '',
            'problems' => [['key' => 'a', 'title' => 'Problema', 'teeth' => [], 'status' => 'new', 'certainty' => 'descriptive', 'description' => "Base: nota $k", 'basis' => []]],
            'image_observations' => [], 'plan_items' => [], 'limitations' => [], 'missing_information' => []],
            ['question' => '', 'exams' => [], 'notes' => []], CaseMemory::empty());
        $this->assertSame('Sensibilidade ao frio. Ver informação clínica.', $out['summary']);
        $this->assertStringNotContainsString($k, $out['problems'][0]['description']);
    }
}
