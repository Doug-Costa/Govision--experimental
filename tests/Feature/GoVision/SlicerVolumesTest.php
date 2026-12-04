<?php

namespace Tests\Feature\GoVision;

use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use App\Models\GoVision\SlicerJob;
use App\Models\GoVision\Volume;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Experimento, fase 4: volumes 3D e tarefas no executor do Slicer (simulado com Http::fake).
// Fila síncrona: cada reagendamento roda na hora, então o executor falso responde em sequência.
class SlicerVolumesTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'http://slicer.test:8100';

    private const RID = '0123456789abcdef0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo'],
            'govision.slicer.enabled' => true, 'govision.slicer.url' => self::URL, 'govision.slicer.poll_seconds' => 0]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Acompanhamento', 'clinical_question' => 'x']);
        $p2 = Patient::create(['owner_id' => 8, 'name' => 'Outro']);
        CaseFile::create(['owner_id' => 8, 'patient_id' => $p2->id, 'title' => 'Outro', 'clinical_question' => 'x']);
    }

    private function as(int $id = 7, string $name = 'Dra. Demo')
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => $name]]);
    }

    private function fakeRunner(array $result, array $files, string $status = 'succeeded'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake([
            self::URL.'/jobs' => Http::response(['id' => self::RID, 'status' => 'queued'], 202),
            self::URL.'/jobs/'.self::RID => Http::sequence()
                ->push(['id' => self::RID, 'status' => 'running', 'files' => []])
                ->push(['id' => self::RID, 'status' => $status, 'result' => $result, 'files' => $files, 'error' => $status === 'failed' ? 'nenhum voxel' : null]),
            self::URL.'/jobs/'.self::RID.'/files/preview.png' => Http::response(PipelineTest::png(160, 160), 200),
            self::URL.'/jobs/'.self::RID.'/files/surface.stl' => Http::response(str_repeat("\0", 84), 200),
            self::URL.'/jobs/'.self::RID.'/files/result.json' => Http::response(json_encode($result), 200),
            '*' => Http::response('', 404),
        ]);
    }

    private function nrrd(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('cbct.nrrd', file_get_contents(base_path('tests/fixtures/sintetica-cbct.nrrd')));
    }

    private const GEOMETRY = ['ok' => true, 'kind' => 'volume_info', 'slicer' => '5.10.0',
        'geometry' => ['dimensions' => [160, 160, 96], 'spacing_mm' => [0.5, 0.5, 0.5], 'range' => [-1119, 2693], 'percentiles' => ['1' => -1000, '50' => -1000, '99' => 1500]],
        'preview' => ['file' => 'preview.png', 'width' => 160, 'height' => 160]];

    public function test_volume_upload_reads_geometry_in_slicer_and_stores_preview(): void
    {
        $this->fakeRunner(self::GEOMETRY, ['preview.png', 'result.json']);
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT inicial', 'acquired_on' => '2026-11-01', 'key' => str_repeat('a', 32)])
            ->assertRedirect('/casos/1/3d');
        $v = Volume::firstOrFail();
        $this->assertSame('nrrd', $v->format);
        $this->assertSame('ready', $v->status);
        $this->assertSame([160, 160, 96], $v->geometry['dimensions']);
        Storage::disk('govision')->assertExists($v->sourcePath());
        Storage::disk('govision')->assertExists($v->previewPath());
        $job = SlicerJob::firstOrFail();
        $this->assertSame(['succeeded', self::RID], [$job->status, $job->remote_id]);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::URL.'/jobs' && $r->method() === 'POST' && $r->isMultipart()
            // Parâmetros sempre como objeto JSON, mesmo vazios (o executor recusa lista).
            && collect($r->data())->firstWhere('name', 'params')['contents'] === '{}');
        // Repetir o mesmo envio (mesma chave) não cria outro volume.
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT inicial', 'key' => str_repeat('a', 32)]);
        $this->assertSame(1, Volume::count());
        $this->as()->get('/casos/1/3d')->assertOk()->assertSee('CBCT inicial')->assertSee('160 × 160 × 96');
        $this->as()->get('/arquivos/volumes/1/previa')->assertOk();
    }

    public function test_rejects_unknown_formats_and_requires_title(): void
    {
        Http::fake();
        $this->as()->post('/casos/1/volumes', ['volume' => UploadedFile::fake()->createWithContent('x.nrrd', 'nao e nrrd'), 'title' => 'X'])
            ->assertSessionHasErrors('volume');
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => ''])->assertSessionHasErrors('title');
        $this->assertSame(0, Volume::count());
        Http::assertNothingSent();
    }

    public function test_surface_job_stores_stl_and_shows_measurements(): void
    {
        $this->fakeRunner(self::GEOMETRY, ['preview.png', 'result.json']);
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT', 'key' => str_repeat('b', 32)]);
        $surface = ['ok' => true, 'kind' => 'threshold_surface', 'slicer' => '5.10.0',
            'surface' => ['file' => 'surface.stl', 'coordinates' => 'LPS_mm', 'points' => 900, 'triangles' => 1800, 'area_mm2' => 5000.0, 'volume_mm3' => 12345.6]];
        $this->fakeRunner($surface, ['surface.stl', 'result.json']);
        $this->as()->post('/volumes/1/superficie', ['lower' => 1200, 'upper' => 3000, 'smoothing' => 0.4, 'largest_only' => 1])->assertRedirect('/casos/1/3d');
        $job = SlicerJob::where('kind', 'threshold_surface')->firstOrFail();
        $this->assertSame('succeeded', $job->status);
        $this->assertEquals(['lower' => 1200.0, 'upper' => 3000.0, 'smoothing' => 0.4, 'decimate' => 0.5, 'largest_only' => true], $job->params);
        Storage::disk('govision')->assertExists($job->dir().'/surface.stl');
        $this->as()->get('/arquivos/slicer/'.$job->id.'/surface.stl')->assertOk()->assertHeader('Content-Type', 'model/stl');
        $page = $this->as()->get('/casos/1/3d')->assertOk()->assertSee('1.800 triângulos')->assertSee('12,3 cm³');
        $this->assertStringContainsString("'wasm-unsafe-eval'", $page->headers->get('Content-Security-Policy'));
    }

    public function test_invalid_threshold_and_failed_job_are_reported(): void
    {
        $this->fakeRunner(self::GEOMETRY, ['preview.png', 'result.json']);
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT', 'key' => str_repeat('c', 32)]);
        $this->as()->post('/volumes/1/superficie', ['lower' => 3000, 'upper' => 1000])->assertSessionHasErrors('surface');
        $this->fakeRunner([], [], 'failed');
        $this->as()->post('/volumes/1/superficie', ['lower' => 59000, 'upper' => 59999]);
        $job = SlicerJob::where('kind', 'threshold_surface')->firstOrFail();
        $this->assertSame('failed', $job->status);
        $this->assertStringContainsString('nenhum voxel', $job->error);
        // O volume continua pronto: só a tarefa falhou.
        $this->assertSame('ready', Volume::first()->status);
    }

    public function test_runner_down_keeps_retrying_until_deadline_then_fails(): void
    {
        config(['govision.slicer.max_wait_seconds' => -1]);
        Http::fake(['*' => Http::response('', 503)]);
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT', 'key' => str_repeat('d', 32)]);
        $this->assertSame('failed', Volume::first()->status);
        $this->assertStringContainsString('não respondeu', Volume::first()->error);
    }

    public function test_other_accounts_cannot_see_or_use_volumes(): void
    {
        $this->fakeRunner(self::GEOMETRY, ['preview.png', 'result.json']);
        $this->as()->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'CBCT', 'key' => str_repeat('e', 32)]);
        $this->as(8, 'Outro')->get('/casos/1/3d')->assertNotFound();
        $this->as(8, 'Outro')->get('/arquivos/volumes/1/previa')->assertNotFound();
        $this->as(8, 'Outro')->post('/volumes/1/superficie', ['lower' => 1, 'upper' => 2])->assertNotFound();
        $this->as(8, 'Outro')->get('/arquivos/slicer/1/preview.png')->assertNotFound();
        $this->as(8, 'Outro')->post('/casos/1/volumes', ['volume' => $this->nrrd(), 'title' => 'x'])->assertNotFound();
    }
}
