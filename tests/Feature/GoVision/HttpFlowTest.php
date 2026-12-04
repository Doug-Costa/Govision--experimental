<?php

namespace Tests\Feature\GoVision;

use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HttpFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.visual.driver' => 'fake', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo']]);
    }

    private function as(int $id = 7)
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => 'Dra. Demo']]);
    }

    public function test_requires_login_and_sends_noindex(): void
    {
        $this->get('/pacientes')->assertRedirect('/entrar');
        $this->getJson('/analises/1')->assertStatus(401);
        $this->get('/entrar')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /');
    }

    public function test_dentalgo_shell_home_and_sections(): void
    {
        $this->as()->get('/')->assertOk()->assertSee('Conhecimento científico em Odontologia')->assertSee('GO Vision')
            ->assertSee('Novidades')->assertSee('Analisar uma panorâmica')->assertSee('/facelift2/icons/home.svg', false)
            ->assertHeader('Content-Security-Policy');
        $this->as()->get('/inicio/revistas')->assertOk()->assertSee('/midia/capas/', false);
        $this->as()->get('/inicio/canais')->assertOk()->assertSee('Abrir Canais no DentalGO');
        $this->as()->get('/inicio/nada')->assertNotFound();
        // O GO Vision aparece no menu e a busca do topo procura pacientes e casos.
        $this->as()->get('/pacientes')->assertOk()->assertSee('dg-vision is-active', false)->assertSee('Pesquisar pacientes e casos', false);
    }

    public function test_local_login(): void
    {
        $this->post('/entrar')->assertRedirect('/');
        $this->get('/pacientes')->assertOk()->assertSee('Pacientes e casos');
    }

    public function test_fictitious_patient_rules(): void
    {
        $this->as()->post('/pacientes', ['name' => 'Paciente Real', 'cpf' => '529.982.247-25'])->assertSessionHasErrors('cpf');
        $this->as()->post('/pacientes', ['name' => 'Paciente Real', 'email' => 'alguem@gmail.com'])->assertSessionHasErrors('email');
        $this->as()->post('/pacientes', ['name' => 'Paciente Demo 02', 'cpf' => '123.456.789-00', 'email' => 'demo@exemplo.com.br'])->assertRedirect();
        $p = Patient::first();
        $this->assertSame('8900', $p->cpf_last4);
        // Criptografado em repouso.
        $raw = \DB::table('gv_patients')->first();
        $this->assertStringNotContainsString('Demo', $raw->name);
        $this->assertStringNotContainsString('12345678900', (string) $raw->cpf);
    }

    public function test_full_flow_and_pages(): void
    {
        $this->as()->post('/pacientes', ['name' => 'Paciente Demo 01']);
        $p = Patient::first();
        $this->as()->post('/casos', ['patient_id' => $p->id, 'title' => 'Avaliação panorâmica', 'clinical_question' => 'dor no 36'])
            ->assertRedirect('/casos/1/exame');
        $this->as()->get('/casos/1/exame')->assertOk()->assertSee('Arraste a imagem aqui');

        $file = UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png());
        $res = $this->as()->post('/casos/1/exames', ['image' => $file], ['Accept' => 'application/json', 'Idempotency-Key' => 'abcdefghijklmnop1234'])
            ->assertStatus(202)->json();
        $this->as()->getJson($res['status_url'])->assertOk()->assertJson(['status' => 'ready_for_review', 'terminal' => true]);

        $this->as()->get('/casos/1/processar')->assertOk()->assertSee('Preparando o caso');
        $run = fn () => \App\Models\GoVision\AnalysisRun::find(1);
        $this->as()->get('/casos/1')->assertOk()->assertSee('Região coronária a esclarecer')->assertSee('Concluir revisão (1 pendente)')
            ->assertSee('Marcação sugerida')->assertSee('Aprovar como está')->assertSee('Ajustar e aprovar')->assertSee('is-suggested', false)->assertSee('0 de 1 achados decididos');
        $v0 = $run()->review_version;

        // Concluir com pendência é recusado pelo servidor (G04).
        $this->as()->from('/casos/1')->post('/casos/1/concluir', ['version' => $v0])->assertRedirect('/casos/1')->assertSessionHasErrors('review');
        $this->assertSame('in_review', CaseFile::find(1)->status);

        // Aceitar mantém a posição da IA e volta para o caso, no achado (nunca para a imagem crua).
        $this->as()->post('/analises/1/achados/f1', ['version' => $v0])->assertRedirect('/casos/1#achado-f1');
        $a = $run()->annotations[0];
        $this->assertSame(['reviewed', 0.655, 'accepted'], [$a['review_status'], $a['coords']['x'], $run()->visual_reviewed['findings'][0]['review_status']]);

        // Versão antiga (outra aba) não sobrescreve (G06).
        $this->as()->postJson('/analises/1/achados/f1', ['version' => $v0, 'x' => 0.1, 'y' => 0.1])->assertStatus(409)->assertJson(['code' => 'version']);

        // Ajustar e aprovar: ponto, rótulo e tipo escolhidos pelo revisor.
        $this->as()->postJson('/analises/1/achados/f1', ['version' => $run()->review_version, 'x' => 0.5, 'y' => 0.6, 'lx' => 0.3, 'ly' => 0.9, 'category' => 'position'])
            ->assertOk()->assertJson(['next_url' => '/casos/1#achado-f1']);
        $c = $run()->annotations[0]['coords'];
        $this->assertSame([0.5, 0.3, 0.9, 'reviewer', 'position', 'corrected'], [$c['x'], $c['lx'], $c['ly'], $run()->annotations[0]['source'], $run()->annotations[0]['category'], $run()->visual_reviewed['findings'][0]['review_status']]);
        $this->as()->get('/arquivos/analises/1/anotada')->assertOk()->assertHeader('Content-Type', 'image/png');

        // A imagem carregada pela página não vira "página anterior": erro de validação volta para o caso.
        $this->as()->get('/casos/1');
        $this->as()->get('/arquivos/exames/1/original', ['Sec-Fetch-Dest' => 'image'])->assertOk();
        $this->as()->post('/analises/1/achados/f1/corrigir', ['version' => $run()->review_version, 'label' => '', 'category' => 'lesion'])
            ->assertRedirect('/casos/1');

        // Corrigir dente/categoria/texto (G05); FDI inexistente é recusado.
        $this->as()->from('/casos/1')->post('/analises/1/achados/f1/corrigir', ['version' => $run()->review_version, 'label' => 'X', 'category' => 'lesion', 'fdi' => '58'])
            ->assertSessionHasErrors('fdi');
        $this->as()->post('/analises/1/achados/f1/corrigir', ['version' => $run()->review_version, 'label' => 'Lesão a conferir', 'category' => 'lesion', 'fdi' => '46', 'description' => 'Corrigido pelo revisor.']);
        $f = $run()->visual_reviewed['findings'][0];
        $this->assertSame(['corrected', '46', 'lesion', '46'], [$f['review_status'], $f['fdi'], $f['category'], $run()->annotations[0]['label']]);

        // Incluir achado omitido e rejeitar outro.
        $this->as()->post('/analises/1/achados', ['version' => $run()->review_version, 'label' => 'Terceiro molar incluso', 'category' => 'position', 'fdi' => '38']);
        $this->as()->post('/analises/1/achados/r1/rejeitar', ['version' => $run()->review_version, 'reason' => 'teste']);
        $added = $run()->visual_reviewed['findings'][1];
        $this->assertSame(['r1', 'rejected', 'reviewer'], [$added['id'], $added['review_status'], $added['source']]);

        $this->as()->get('/arquivos/analises/1/anotada')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->as()->get('/casos/1/relatorio')->assertOk()->assertSee('Rascunho para revisão');

        // GV-01: os achados mudaram depois do plano; selar exige gerar de novo (ou omitir explicitamente).
        $this->as()->get('/casos/1')->assertSee('Plano desatualizado')->assertSee('Concluir sem o plano antigo');
        $this->as()->post('/casos/1/concluir', ['version' => $run()->review_version])->assertSessionHasErrors('review');
        $this->assertSame('in_review', CaseFile::find(1)->status);
        $this->as()->post('/analises/1/retry', ['refresh' => 1]);
        $this->as()->get('/casos/1')->assertDontSee('Plano desatualizado');

        // Concluir: snapshot selado; depois disso, nenhuma alteração passa (G22).
        $this->as()->post('/casos/1/concluir', ['version' => $run()->review_version])->assertRedirect('/casos/1');
        $snap = $run()->snapshots[0];
        $this->assertSame('current', $snap['plan']['state']);
        $this->assertSame($snap['clinical_input']['hash'], $snap['plan']['input_hash']);
        $this->assertSame(['Dra. Demo', 'corrected'], [$snap['reviewer']['name'], $snap['visual']['findings'][0]['review_status']]);
        $this->as()->postJson('/analises/1/achados/f1', ['version' => $run()->review_version])->assertStatus(409)->assertJson(['code' => 'sealed']);
        $this->as()->get('/casos/1/relatorio')->assertOk()->assertSee('Revisão selada · v'.$snap['version'])->assertDontSee('Terceiro molar incluso');
        $this->as()->get('/arquivos/analises/1/anotada?v='.$snap['version'])->assertOk()->assertHeader('Content-Type', 'image/png');

        // Reabrir: a versão selada continua disponível por ?v=.
        $this->as()->post('/casos/1/reabrir')->assertRedirect('/casos/1');
        $this->as()->get('/casos/1/relatorio?v='.$snap['version'])->assertOk()->assertSee('Revisão selada · v'.$snap['version']);
        $this->as()->get('/pacientes/'.$p->id)->assertOk()->assertSee('Avaliação panorâmica');
        $this->as()->get('/arquivos/exames/1/original')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_upload_errors_use_message_table(): void
    {
        $p = Patient::create(['owner_id' => 7, 'name' => 'X']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'C']);
        $pdf = UploadedFile::fake()->createWithContent('x.png', '%PDF-1.4 hello');
        $this->as()->post('/casos/1/exames', ['image' => $pdf], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJson(['code' => 'UPLOAD_UNSUPPORTED_FORMAT', 'action' => 'replace']);
        $this->as()->post('/casos/1/exames', [], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJson(['code' => 'UPLOAD_INTERRUPTED']);
    }

    public function test_rejected_image_shows_notice_on_upload_page(): void
    {
        $p = Patient::create(['owner_id' => 7, 'name' => 'X']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'C', 'clinical_question' => '[fake:not_radiograph]']);
        $file = UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png());
        $this->as()->post('/casos/1/exames', ['image' => $file], ['Accept' => 'application/json'])->assertStatus(202);
        $this->as()->get('/casos/1')->assertRedirect('/casos/1/exame');
        $this->as()->get('/casos/1/exame')->assertSee('não corresponde ao padrão de uma radiografia');
    }

    public function test_other_account_cannot_reach_case_or_files(): void
    {
        $p = Patient::create(['owner_id' => 7, 'name' => 'X']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'C']);
        $file = UploadedFile::fake()->createWithContent('pan.png', PipelineTest::png());
        $this->as()->post('/casos/1/exames', ['image' => $file], ['Accept' => 'application/json'])->assertStatus(202);

        foreach (['/casos/1', '/casos/1/exame', '/casos/1/relatorio', '/pacientes/1', '/arquivos/exames/1/original', '/arquivos/analises/1/anotada'] as $url) {
            $this->as(99)->get($url)->assertNotFound();
        }
        $this->as(99)->getJson('/analises/1')->assertNotFound();
        $this->as(99)->post('/analises/1/retry')->assertNotFound();
        $this->as(99)->post('/casos', ['patient_id' => 1, 'title' => 'invasão'])->assertNotFound();
        $this->as(99)->get('/pacientes')->assertDontSee('Abrir ficha');
    }
}
