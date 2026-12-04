<?php

namespace Tests\Feature\GoVision;

use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\Exam;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Caso longitudinal, etapa 2: comparação lado a lado e informações clínicas versionadas.
class CompareNotesTest extends TestCase
{
    use RefreshDatabase;

    private CaseFile $case;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo']]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        $this->case = CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Acompanhamento 36']);
        // Panorâmica analisada (exame 1) + anexos sem análise.
        $this->as()->post('/casos/1/exames', ['image' => UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png(1200, 600))], ['Accept' => 'application/json'])->assertStatus(202);
        $this->as()->post('/casos/1/anexos', ['batch' => str_repeat('a', 32), 'files' => [
            0 => UploadedFile::fake()->createWithContent('p2.png', PipelineTest::png(1201, 600)),
            1 => UploadedFile::fake()->createWithContent('peri.png', PipelineTest::png(400, 500)),
            2 => UploadedFile::fake()->createWithContent('peri2.png', PipelineTest::png(401, 500)),
        ], 'meta' => [
            0 => ['modality' => 'panoramic', 'acquired_on' => '2026-10-01'],
            1 => ['modality' => 'periapical', 'acquired_on' => '2025-05-02', 'region' => '36', 'laterality' => 'left'],
            2 => ['modality' => 'periapical', 'region' => '46', 'laterality' => 'right'],
        ]]);
        $this->assertSame(4, Exam::count());
    }

    private function as(int $id = 7, string $name = 'Dra. Demo')
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => $name]]);
    }

    public function test_selection_orders_by_acquisition_date_and_page_shows_both_panels(): void
    {
        // Seleção em ordem "errada": o mais recente primeiro; a tela coloca o mais antigo como anterior.
        $this->as()->get('/casos/1/comparar?sel[]=2&sel[]=3')->assertRedirect('/casos/1/comparar?a=3&b=2');
        $html = $this->as()->get('/casos/1/comparar?a=3&b=2')->assertOk()
            ->assertSee('Anterior')->assertSee('Atual')->assertSee('Periapical #3')->assertSee('Panorâmica #2')
            ->assertSee('Somente visualização')->assertSee('não indica progressão')
            ->assertSee('Modalidades diferentes')->assertSee('data-cmp-link disabled', false)->getContent();
        $this->assertStringNotContainsString('sobreposição automática', $html);
        $this->assertStringContainsString('/arquivos/exames/3/original', $html);
    }

    public function test_same_modality_allows_linking_and_flags_missing_date_and_region_mismatch(): void
    {
        $this->as()->get('/casos/1/comparar?a=3&b=4')->assertOk()
            ->assertDontSee('data-cmp-link disabled', false)
            ->assertSee('Data de aquisição não informada no #4')
            ->assertSee('Regiões informadas diferentes')
            ->assertSee('Lados informados diferentes');
        // Datas invertidas: aviso, sem trocar sozinho.
        $this->as()->get('/casos/1/comparar?a=2&b=1')->assertOk()->assertSee('Data de aquisição não informada no #1');
        Exam::find(1)->update(['acquired_on' => '2024-01-01']);
        $this->as()->get('/casos/1/comparar?a=2&b=1')->assertOk()->assertSee('é o mais recente');
    }

    public function test_annotated_toggle_only_for_analyzed_exam_and_context_mode(): void
    {
        $this->as()->get('/casos/1/comparar?a=1&b=3&modo=contexto')->assertOk()
            ->assertSee('Leitura complementar')->assertSee('Imagem de contexto')->assertSee('indique a origem')
            ->assertSee('data-annotated="', false)->assertSee('/arquivos/analises/1/anotada', false)
            ->assertDontSee('confirme qual exame é o anterior');
        // A galeria oferece "ver ao lado da panorâmica" para a periapical, usando a panorâmica da avaliação atual.
        $this->as()->get('/casos/1/linha-do-tempo')->assertOk()->assertSee('Ver ao lado da panorâmica #1')
            ->assertSee('modo=contexto', false);
    }

    public function test_compare_rejects_invalid_selection_and_other_accounts(): void
    {
        $this->as()->get('/casos/1/comparar?sel[]=2')->assertRedirect('/casos/1/linha-do-tempo')->assertSessionHasErrors('compare');
        $this->as()->get('/casos/1/comparar?a=2&b=2')->assertNotFound();
        $this->as()->get('/casos/1/comparar?a=2&b=99')->assertNotFound();
        $this->as(99)->get('/casos/1/comparar?a=2&b=3')->assertNotFound();
        // Exame de outro caso do mesmo dono não entra na comparação.
        $other = CaseFile::create(['owner_id' => 7, 'patient_id' => $this->case->patient_id, 'title' => 'Outro']);
        $this->as()->get('/casos/'.$other->id.'/comparar?a=2&b=3')->assertNotFound();
    }

    public function test_notes_are_versioned_with_author_and_encrypted(): void
    {
        $this->as()->post('/casos/1/informacoes', ['category' => 'return', 'noted_on' => '2026-11-30', 'body' => "Retorno: dor ao frio no 36.\nSem edema.", 'idempotency_key' => str_repeat('k', 32)])
            ->assertRedirect('/casos/1/linha-do-tempo#informacoes');
        // Reenvio do mesmo formulário não duplica.
        $this->as()->post('/casos/1/informacoes', ['category' => 'return', 'body' => 'Retorno: dor ao frio no 36.', 'idempotency_key' => str_repeat('k', 32)]);
        $this->assertSame(1, CaseNoteRevision::count());
        $n1 = CaseNoteRevision::first();
        $this->assertSame([1, 'Dra. Demo', 7], [$n1->revision, $n1->author_name, $n1->author_id]);

        $this->as(7, 'Dr. Revisor')->post('/casos/1/informacoes/'.$n1->note_key.'/revisar', ['category' => 'return', 'noted_on' => '2026-11-30', 'body' => 'Retorno: dor ao frio no 36, cede em segundos.', 'expected_revision' => 1])
            ->assertSessionHas('status');
        $revs = CaseNoteRevision::orderBy('revision')->get();
        $this->assertCount(2, $revs);
        $this->assertSame([2, $n1->id, 'Dr. Revisor'], [$revs[1]->revision, $revs[1]->previous_id, $revs[1]->author_name]);
        $this->assertSame("Retorno: dor ao frio no 36.\nSem edema.", $revs[0]->fresh()->body, 'a revisão anterior não pode ser regravada');

        // Texto criptografado em repouso e fora do histórico.
        $this->assertStringNotContainsString('dor ao frio', (string) DB::table('gv_case_note_revisions')->value('body'));
        $this->assertStringNotContainsString('dor ao frio', json_encode(DB::table('gv_case_events')->pluck('data')));

        $this->as()->get('/casos/1/linha-do-tempo')->assertOk()
            ->assertSee('Informações clínicas (1)')->assertSee('cede em segundos')->assertSee('Revisões anteriores (1)')
            ->assertSee('revisão 2 por Dr. Revisor')->assertSee('Informação clínica: Retorno')->assertSee('Informação clínica corrigida');
    }

    public function test_note_revision_conflicts_and_validation(): void
    {
        $this->as()->post('/casos/1/informacoes', ['category' => 'symptoms', 'body' => 'Dor espontânea.']);
        $key = CaseNoteRevision::first()->note_key;
        $url = '/casos/1/informacoes/'.$key.'/revisar';
        $this->as()->post($url, ['category' => 'symptoms', 'body' => 'Dor espontânea noturna.', 'expected_revision' => 1]);
        // Outra aba ainda na revisão 1: recusada, sem sobrescrever.
        $this->as()->post($url, ['category' => 'symptoms', 'body' => 'Outra versão.', 'expected_revision' => 1])->assertSessionHasErrors('note');
        // Sem mudança: nenhuma revisão nova.
        $this->as()->post($url, ['category' => 'symptoms', 'body' => 'Dor espontânea noturna.', 'expected_revision' => 2])->assertSessionHas('status', 'Nada mudou; nenhuma revisão criada.');
        $this->assertSame(2, CaseNoteRevision::count());

        $this->as()->post('/casos/1/informacoes', ['category' => 'nada', 'body' => ''])->assertSessionHasErrors(['category', 'body']);
        $this->as()->post('/casos/1/informacoes', ['category' => 'history', 'body' => 'x', 'noted_on' => '2999-01-01'])->assertSessionHasErrors('noted_on');
        $this->as()->post('/casos/1/informacoes', ['category' => 'history', 'body' => str_repeat('a', 4001)])->assertSessionHasErrors('body');

        // Outra conta e nota de outro caso.
        $this->as(99)->post('/casos/1/informacoes', ['category' => 'history', 'body' => 'x'])->assertNotFound();
        $this->as(99)->post($url, ['category' => 'history', 'body' => 'x', 'expected_revision' => 2])->assertNotFound();
        $other = CaseFile::create(['owner_id' => 7, 'patient_id' => $this->case->patient_id, 'title' => 'Outro']);
        $this->as()->post('/casos/'.$other->id.'/informacoes/'.$key.'/revisar', ['category' => 'history', 'body' => 'x', 'expected_revision' => 2])->assertNotFound();
        $this->assertSame(2, CaseNoteRevision::count());
    }
}
