<?php

namespace Tests\Feature\GoVision;

use App\GoVision\Ceph\CephAnalysis;
use App\GoVision\Phase\PhaseInputs;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CephTracing;
use App\Models\GoVision\Exam;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Experimento: Studio do caso e cefalometria lateral.
class StudioCephTest extends TestCase
{
    use RefreshDatabase;

    // Traçado geométrico simples (pixels, rosto voltado para a direita, y para baixo).
    private const POINTS = [
        'S' => [200, 300], 'N' => [600, 300], 'A' => [620, 540], 'B' => [600, 740],
        'Po' => [100, 380], 'Or' => [560, 380], 'Go' => [220, 760], 'Me' => [560, 900],
        'U1a' => [600, 500], 'U1t' => [650, 680], 'L1a' => [580, 820], 'L1t' => [640, 670],
        'ANS' => [660, 470], 'PNS' => [300, 480],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.phase.driver' => 'fake', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo']]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Ortodontia', 'clinical_question' => 'avaliação']);
        $p2 = Patient::create(['owner_id' => 8, 'name' => 'Outro']);
        CaseFile::create(['owner_id' => 8, 'patient_id' => $p2->id, 'title' => 'Outro', 'clinical_question' => 'x']);
        $this->as()->post('/casos/1/anexos', ['batch' => str_repeat('a', 32),
            'files' => [0 => UploadedFile::fake()->createWithContent('tele.png', PipelineTest::png(1000, 1000))],
            'meta' => [0 => ['modality' => 'cephalometric', 'acquired_on' => '2026-11-20']]]);
    }

    private function as(int $id = 7, string $name = 'Dra. Demo')
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => $name]]);
    }

    public function test_analysis_matches_hand_computed_angles(): void
    {
        $m = CephAnalysis::measure(self::POINTS);
        // SNA: N->S = (-400,0); N->A = (20,240) => 180 - atan(240/20)... = 94,76°
        $this->assertEqualsWithDelta(rad2deg(acos(-20 / hypot(20, 240))), $m['SNA']['value'], 0.1);
        $this->assertEqualsWithDelta($m['SNA']['value'] - $m['SNB']['value'], $m['ANB']['value'], 0.11);
        // FH horizontal (Po-Or) e MP de Go(220,760) a Me(560,900): atan(140/340) = 22,4°
        $this->assertEqualsWithDelta(rad2deg(atan(140 / 340)), $m['FMA']['value'], 0.1);
        $this->assertSame('normal', $m['FMA']['flag']);
        $this->assertSame('high', $m['SNA']['flag']);
        $this->assertSame('maxila protruída', $m['SNA']['reading']);
        $this->assertCount(9, $m);
        // Espaçamento anisotrópico muda os ângulos de forma coerente.
        $this->assertNotEquals($m['FMA']['value'], CephAnalysis::measure(self::POINTS, [0.2, 0.1])['FMA']['value']);
        // Sem os pontos necessários a medida não aparece.
        $this->assertArrayNotHasKey('IMPA', CephAnalysis::measure(['S' => [1, 1], 'N' => [5, 1], 'A' => [6, 4]]));
    }

    public function test_tracing_is_versioned_validated_and_feeds_the_phase(): void
    {
        $this->as()->get('/casos/1/exames/1/cefalometria')->assertOk()->assertSee('Sela')->assertSee('Gônio');
        $r = $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 0, 'points' => self::POINTS])->assertCreated();
        $this->assertSame(1, $r->json('version'));
        $this->assertEqualsWithDelta(22.4, $r->json('measures.FMA.value'), 0.1);
        $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 0, 'points' => self::POINTS])->assertStatus(409);
        $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 1, 'points' => ['X' => [1, 1]]])->assertStatus(422);
        $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 1, 'points' => ['S' => [5000, 1], 'N' => [1, 1], 'A' => [2, 2]]])->assertStatus(422);
        $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 1, 'points' => ['S' => [1, 1]]])->assertStatus(422);
        $this->as(8, 'Outro')->getJson('/arquivos/exames/1/cefalometria')->assertNotFound();
        $this->as(8, 'Outro')->get('/casos/1/exames/1/cefalometria')->assertNotFound();

        // As medidas (sem coordenadas) entram nas entradas da fase e mudam o hash.
        $before = PhaseInputs::hash(PhaseInputs::collect(CaseFile::find(1), [1], [], 'x'));
        $inputs = PhaseInputs::collect(CaseFile::find(1), [1], [], 'x');
        $ceph = $inputs['exams'][0]['cephalometry'];
        $this->assertSame('profissional', $ceph['marked_by']);
        $this->assertSame(14, $ceph['landmarks_marked']);
        // Só nome, valor, referência e leitura: nenhuma coordenada de ponto vai para a fase.
        $this->assertSame(['name', 'value', 'reference', 'reading'], array_keys($ceph['measures'][0]));
        $this->assertArrayNotHasKey('points', $ceph);
        $this->as()->postJson('/arquivos/exames/1/cefalometria', ['expected_version' => 1, 'points' => array_merge(self::POINTS, ['A' => [640, 540]])])->assertCreated();
        $this->assertNotSame($before, PhaseInputs::hash(PhaseInputs::collect(CaseFile::find(1), [1], [], 'x')));
        $this->assertSame(2, CephTracing::count());
        // O Studio mostra o resumo da versão mais recente ao lado da imagem.
        $this->as()->get('/casos/1/studio?item=exam:1')->assertOk()->assertSee('Cefalometria · versão 2')->assertSee('FMA (FH.MP)');
    }

    public function test_studio_shows_timeline_fresh_items_and_tools(): void
    {
        $this->as()->post('/casos/1/informacoes', ['category' => 'symptoms', 'body' => 'Queixa estética anterior.']);
        $page = $this->as()->get('/casos/1/studio')->assertOk();
        $page->assertSee('GO Vision Studio')->assertSee('Novos · ainda sem fase')->assertSee('2 item(ns) novo(s) fora de fase')
            ->assertSee('Consolidar nova fase (2 novos)')->assertSee('Telerradiografia (cefalometria)');
        $this->assertStringContainsString("'wasm-unsafe-eval'", $page->headers->get('Content-Security-Policy'));
        $this->as()->get('/casos/1/studio?item=exam:1')->assertOk()->assertSee('Cefalometria')->assertSee('/casos/1/exames/1/cefalometria', false);
        $this->as()->get('/casos/1/studio?item=note:'.\App\Models\GoVision\CaseNoteRevision::first()->note_key)->assertOk()->assertSee('Queixa estética anterior.');
        $this->as()->getJson('/casos/1/studio/estado')->assertOk()->assertJson(['activity' => []]);
        $this->as(8, 'Outro')->get('/casos/1/studio')->assertNotFound();
        // Pacientes abrem o caso direto no Studio.
        $this->as()->get('/pacientes/1')->assertOk()->assertSee('/casos/1/studio', false);
    }

    public function test_items_used_in_a_phase_leave_the_fresh_group(): void
    {
        $this->as()->post('/casos/1/fases', ['title' => 'Inicial', 'question' => 'avaliação ortodôntica', 'exams' => [1], 'notes' => []]);
        $page = $this->as()->get('/casos/1/studio')->assertOk();
        $page->assertDontSee('fora de fase')->assertSee('Fase 1');
        $this->assertSame(1, Exam::count());
    }
}
