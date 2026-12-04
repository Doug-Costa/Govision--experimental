<?php

namespace Tests\Feature\GoVision;

use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Exam;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Caso longitudinal, etapa 1: anexos em lote, linha do tempo, filtros e metadados.
class LongitudinalTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH = 'abcdefabcdefabcdefabcdefabcdef12';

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

    private function img(string $name, int $w = 900, int $h = 600, string $fmt = 'png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, PipelineTest::png($w, $h, $fmt));
    }

    // Caso "antigo": uma panorâmica enviada pelo fluxo de análise, já pronta para revisão.
    private function legacyCase(): CaseFile
    {
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        $c = CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Acompanhamento 36']);
        $this->as()->post('/casos/'.$c->id.'/exames', ['image' => $this->img('pan.png', 1200, 600)], ['Accept' => 'application/json'])->assertStatus(202);

        return $c->fresh();
    }

    private function attach(CaseFile $c, array $rows, int $owner = 7, string $batch = self::BATCH)
    {
        $files = []; $meta = [];
        foreach ($rows as $i => [$file, $m]) {
            $files[$i] = $file; $meta[$i] = $m;
        }

        return $this->as($owner)->post('/casos/'.$c->id.'/anexos', ['batch' => $batch, 'files' => $files, 'meta' => $meta]);
    }

    public function test_legacy_case_appears_in_gallery_as_panoramic_without_date(): void
    {
        $c = $this->legacyCase();
        $exam = Exam::first();
        $this->assertSame('panoramic', $exam->modality);
        $this->assertNull($exam->acquired_on);
        $this->as()->get('/casos/'.$c->id.'/linha-do-tempo')->assertOk()
            ->assertSee('Panorâmica')->assertSee('Data não informada')->assertSee('Avaliação atual')
            ->assertSee('Abrir avaliação atual');
        $this->as()->get('/casos/'.$c->id)->assertOk()->assertSee('Linha do tempo e arquivos');
    }

    public function test_batch_attach_keeps_valid_files_and_reports_failures_without_starting_analysis(): void
    {
        $c = $this->legacyCase();
        $runsBefore = AnalysisRun::count();
        $statusBefore = $c->status;
        $res = $this->attach($c, [
            0 => [$this->img('peri.png', 400, 500), ['modality' => 'periapical', 'acquired_on' => '2026-11-20', 'region' => '36']],
            // Linha 1 vazia no formulário: índices preservados.
            2 => [$this->img('foto.jpg', 800, 600, 'jpeg'), ['modality' => 'intraoral_photo', 'view' => 'frontal', 'description' => 'Retorno de 30 dias']],
            3 => [UploadedFile::fake()->createWithContent('nota.png', 'isto nao e imagem'), ['modality' => 'other']],
        ]);
        $res->assertRedirect('/casos/'.$c->id.'/linha-do-tempo');
        $res->assertSessionHas('status', '2 de 3 arquivo(s) anexado(s).');
        $results = session('attach_results');
        $this->assertTrue($results[0]['ok']);
        $this->assertTrue($results[1]['ok']);
        $this->assertFalse($results[2]['ok']);

        $this->assertSame(3, Exam::count());
        $this->assertSame($runsBefore, AnalysisRun::count(), 'anexar não pode disparar análise');
        $this->assertSame($statusBefore, $c->fresh()->status);
        $peri = Exam::where('modality', 'periapical')->first();
        $this->assertSame('2026-11-20', $peri->acquired_on->format('Y-m-d'));
        $this->assertSame('36', $peri->region);
        $photo = Exam::where('modality', 'intraoral_photo')->first();
        $this->assertSame('frontal', $photo->view);
        Storage::disk('govision')->assertExists($photo->originalPath());

        // A avaliação atual continua sendo a panorâmica analisada, não o último anexo.
        $this->assertSame(Exam::where('modality', 'panoramic')->value('id'), $c->fresh()->latestExam()->id);
        $this->as()->get('/casos/'.$c->id)->assertOk()->assertSee('Concluir revisão');

        // Descrição livre: criptografada em repouso e fora do histórico.
        $raw = DB::table('gv_exams')->where('id', $photo->id)->value('description');
        $this->assertStringNotContainsString('Retorno', (string) $raw);
        $this->assertStringNotContainsString('Retorno', json_encode(DB::table('gv_case_events')->pluck('data')));

        $this->as()->get('/casos/'.$c->id.'/linha-do-tempo')->assertOk()
            ->assertSee('Periapical')->assertSee('20/11/2026')->assertSee('Dentes 36')
            ->assertSee('Revisão manual disponível')->assertSee('Vista frontal')->assertSee('Retorno de 30 dias');
    }

    public function test_resending_the_same_batch_does_not_duplicate(): void
    {
        $c = $this->legacyCase();
        $bytes = PipelineTest::png(500, 400);
        $row = fn () => [0 => [UploadedFile::fake()->createWithContent('a.png', $bytes), ['modality' => 'periapical']]];
        $this->attach($c, $row());
        $this->attach($c, $row())->assertSessionHas('status', '1 de 1 arquivo(s) anexado(s).');
        $this->assertTrue(session('attach_results')[0]['created'] === false);
        $this->assertSame(2, Exam::count());

        // Mesma chave e posição com outro arquivo: conflito, nada gravado.
        $this->attach($c, [0 => [$this->img('b.png', 640, 480), ['modality' => 'periapical']]]);
        $this->assertFalse(session('attach_results')[0]['ok']);
        $this->assertSame(2, Exam::count());
    }

    public function test_invalid_metadata_is_rejected_per_file(): void
    {
        $c = $this->legacyCase();
        $this->attach($c, [
            0 => [$this->img('a.png'), ['modality' => 'periapical', 'region' => '99']],
            1 => [$this->img('b.png', 640, 480), ['modality' => 'periapical', 'acquired_on' => now()->addDays(5)->format('Y-m-d')]],
            2 => [$this->img('c.png', 700, 480), ['modality' => 'periapical', 'view' => 'frontal']],
            3 => [$this->img('d.png', 710, 480), ['modality' => 'radiografia-3d']],
        ]);
        foreach (session('attach_results') as $r) {
            $this->assertFalse($r['ok']);
        }
        $this->assertSame(1, Exam::count());
        $this->assertSame([null, false, '34-36', '36, 37', 'upper'], [
            Exam::normalizeRegion(''), Exam::normalizeRegion('19'), Exam::normalizeRegion('34–36'),
            Exam::normalizeRegion('36,37'), Exam::normalizeRegion('upper'),
        ]);
    }

    public function test_batch_limits(): void
    {
        $c = $this->legacyCase();
        $this->as()->post('/casos/'.$c->id.'/anexos', ['batch' => self::BATCH])->assertSessionHasErrors('files');
        $rows = [];
        for ($i = 0; $i < 13; $i++) {
            $rows[$i] = [$this->img("f$i.png", 400 + $i, 400), ['modality' => 'periapical']];
        }
        $this->attach($c, $rows)->assertSessionHasErrors('files');
        $this->assertSame(1, Exam::count());
    }

    public function test_filters_by_type_period_and_region(): void
    {
        $c = $this->legacyCase();
        $this->attach($c, [
            0 => [$this->img('p1.png', 401, 500), ['modality' => 'periapical', 'acquired_on' => '2025-06-10', 'region' => '36']],
            1 => [$this->img('p2.png', 402, 500), ['modality' => 'periapical', 'acquired_on' => '2026-11-20', 'region' => '11-13']],
            2 => [$this->img('f1.png', 800, 600), ['modality' => 'extraoral_photo', 'view' => 'smile']],
        ]);
        $url = '/casos/'.$c->id.'/linha-do-tempo';
        // Só o painel da galeria é filtrado; a aba "Linha do tempo" sempre mostra tudo.
        $gallery = function (string $q) use ($url) {
            $html = $this->as()->get($url.$q)->assertOk()->getContent();
            $start = strpos($html, 'data-panel="gallery"');

            return substr($html, $start, strpos($html, 'data-panel="timeline"') - $start);
        };
        $g = $gallery('?tipo=periapical');
        $this->assertStringContainsString('Dentes 36', $g);
        $this->assertStringContainsString('Dentes 11-13', $g);
        $this->assertStringNotContainsString('<strong>Fotografia extraoral</strong>', $g);
        $g = $gallery('?de=2026-01-01');
        $this->assertStringContainsString('Dentes 11-13', $g);
        $this->assertStringNotContainsString('Dentes 36', $g);
        $this->assertStringNotContainsString('Aquisição: Data não informada', $g);
        $g = $gallery('?regiao=35-37');
        $this->assertStringContainsString('Dentes 36', $g);
        $this->assertStringNotContainsString('Dentes 11-13', $g);
        $this->assertStringContainsString('Dentes 36', $gallery('?tipo=nada&regiao=xx')); // filtros inválidos são ignorados
    }

    public function test_timeline_orders_acquisitions_and_events(): void
    {
        $c = $this->legacyCase();
        $this->attach($c, [
            0 => [$this->img('old.png', 401, 500), ['modality' => 'periapical', 'acquired_on' => '2024-03-01', 'region' => '36']],
            1 => [$this->img('new.png', 402, 500), ['modality' => 'panoramic', 'acquired_on' => '2026-10-01']],
        ]);
        $html = $this->as()->get('/casos/'.$c->id.'/linha-do-tempo')->assertOk()->getContent();
        $timeline = substr($html, strpos($html, 'data-panel="timeline"'));
        $this->assertLessThan(strpos($timeline, '01/03/2024'), strpos($timeline, '01/10/2026'));
        $this->assertStringContainsString('Arquivo incluído no caso', $timeline);
        // Panorâmica anexada sem análise não vira a avaliação atual.
        $this->assertSame(1, $c->fresh()->latestExam()->id);
    }

    public function test_metadata_correction(): void
    {
        $c = $this->legacyCase();
        $pano = Exam::first();
        $this->as()->post('/casos/'.$c->id.'/arquivos/'.$pano->id.'/dados', ['modality' => 'panoramic', 'acquired_on' => '2026-01-15', 'laterality' => 'bilateral'])
            ->assertRedirect('/casos/'.$c->id.'/linha-do-tempo');
        $this->assertSame('2026-01-15', $pano->fresh()->acquired_on->format('Y-m-d'));
        $ev = DB::table('gv_case_events')->where('kind', 'item_metadata_updated')->first();
        $this->assertSame(['acquired_on', 'laterality'], json_decode($ev->data, true)['fields']);

        // Exame com análise não muda de tipo.
        $this->as()->post('/casos/'.$c->id.'/arquivos/'.$pano->id.'/dados', ['modality' => 'periapical'])->assertSessionHasErrors('modality');
        $this->assertSame('panoramic', $pano->fresh()->modality);
        $this->as()->post('/casos/'.$c->id.'/arquivos/'.$pano->id.'/dados', ['modality' => 'panoramic', 'acquired_on' => '2026-02-31'])->assertSessionHasErrors('acquired_on');
    }

    public function test_other_account_cannot_reach_timeline_attach_or_metadata(): void
    {
        $c = $this->legacyCase();
        $this->as(99)->get('/casos/'.$c->id.'/linha-do-tempo')->assertNotFound();
        $this->attach($c, [0 => [$this->img('x.png'), ['modality' => 'periapical']]], 99)->assertNotFound();
        $this->as(99)->post('/casos/'.$c->id.'/arquivos/1/dados', ['modality' => 'panoramic'])->assertNotFound();
        // Exame de outro caso do mesmo dono não é alcançável pelo caso errado.
        $other = CaseFile::create(['owner_id' => 7, 'patient_id' => $c->patient_id, 'title' => 'Outro']);
        $this->as()->post('/casos/'.$other->id.'/arquivos/1/dados', ['modality' => 'panoramic'])->assertNotFound();
        $this->assertSame(1, Exam::count());
    }
}
