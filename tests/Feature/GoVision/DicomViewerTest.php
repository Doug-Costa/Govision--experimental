<?php

namespace Tests\Feature\GoVision;

use App\GoVision\Dicom\DicomHeader;
use App\GoVision\Dicom\DicomRejected;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Exam;
use App\Models\GoVision\ExamMark;
use App\Models\GoVision\Patient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

// Experimento, fase 3: entrada DICOM (Orthanc simulado) e marcações versionadas.
// Os DICOM de teste são sintéticos (tools/make_synthetic_dicom.py), sem paciente real.
class DicomViewerTest extends TestCase
{
    use RefreshDatabase;

    private const ORTHANC = 'http://orthanc.test:8042';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('govision');
        config(['queue.default' => 'sync', 'govision.auth.local_user' => ['id' => 7, 'name' => 'Dra. Demo'],
            'govision.dicom.enabled' => true, 'govision.dicom.url' => self::ORTHANC, 'govision.dicom.password_file' => null]);
        $p = Patient::create(['owner_id' => 7, 'name' => 'Paciente Demo 01']);
        CaseFile::create(['owner_id' => 7, 'patient_id' => $p->id, 'title' => 'Acompanhamento 36', 'clinical_question' => 'dor no 36']);
        $p2 = Patient::create(['owner_id' => 8, 'name' => 'Outro']);
        CaseFile::create(['owner_id' => 8, 'patient_id' => $p2->id, 'title' => 'Outro caso', 'clinical_question' => 'x']);
    }

    private function as(int $id = 7, string $name = 'Dra. Demo')
    {
        return $this->withSession(['govision.user' => ['id' => $id, 'name' => $name]]);
    }

    private static function fixture(string $name): string
    {
        return file_get_contents(base_path('tests/fixtures/'.$name));
    }

    private function fakeOrthanc(int $w = 480, int $h = 640): void
    {
        Http::fake([
            self::ORTHANC.'/instances' => Http::response(['ID' => 'aaaaaaaa-bbbbbbbb-cccccccc-dddddddd-eeeeeeee', 'Status' => 'Success']),
            self::ORTHANC.'/instances/*/preview' => Http::response(PipelineTest::png($w, $h), 200, ['Content-Type' => 'image/png']),
            '*' => Http::response('', 404),
        ]);
    }

    private function attachDicom(string $fixture, array $meta = ['modality' => ''], string $batch = '')
    {
        return $this->as()->post('/casos/1/anexos', ['batch' => $batch ?: str_repeat('d', 32),
            'files' => [0 => UploadedFile::fake()->createWithContent('exame.dcm', self::fixture($fixture))], 'meta' => [0 => $meta]]);
    }

    public function test_header_parser_reads_technical_tags_of_synthetic_files(): void
    {
        $h = DicomHeader::parse(self::fixture('sintetica-periapical.dcm'));
        $this->assertSame('IO', $h['Modality']);
        $this->assertSame(640, $h['Rows']);
        $this->assertSame(480, $h['Columns']);
        $this->assertSame('0.04\\0.04', $h['PixelSpacing']);

        $p = DicomHeader::parse(self::fixture('sintetica-panoramica.dcm'));
        $this->assertSame([700, 1500], [$p['Rows'], $p['Columns']]);
    }

    public function test_header_parser_rejects_non_part10_and_truncated_files(): void
    {
        $this->assertFalse(DicomHeader::looksLikeDicom(PipelineTest::png(400, 400)));
        $bytes = self::fixture('sintetica-periapical.dcm');
        $truncated = substr($bytes, 0, 300);
        try {
            DicomHeader::parse($truncated);
            $this->fail('arquivo truncado aceito');
        } catch (DicomRejected $e) {
            $this->assertContains($e->errorCode, ['DICOM_UNREADABLE', 'DICOM_NOT_IMAGE']);
        }
    }

    public function test_dicom_upload_stores_source_display_and_technical_metadata_only(): void
    {
        $this->fakeOrthanc();
        $this->attachDicom('sintetica-periapical.dcm')->assertRedirect('/casos/1/linha-do-tempo');
        $e = Exam::firstOrFail();
        $this->assertTrue($e->isDicom());
        // Modalidade e data vieram do cabeçalho porque o formulário ficou em "Automático".
        $this->assertSame('periapical', $e->modality);
        $this->assertNotNull($e->acquired_on);
        $this->assertSame('image/png', $e->mime);
        $this->assertSame([0.04, 0.04], $e->spacing());
        $this->assertSame(hash('sha256', self::fixture('sintetica-periapical.dcm')), $e->source_sha256);
        Storage::disk('govision')->assertExists($e->dicomPath());
        Storage::disk('govision')->assertExists($e->originalPath());
        // Nome/ID do paciente do cabeçalho nunca são copiados; só a indicação de que existem.
        $this->assertTrue($e->dicom['identifiers_present']);
        $this->assertStringNotContainsString('FICTICIO', json_encode($e->dicom));
        $this->assertStringNotContainsString('SINT-0001', json_encode($e->dicom));
        $event = \App\Models\GoVision\CaseEvent::where('kind', 'item_attached')->firstOrFail();
        $this->assertSame('dicom', $event->data['format']);
        Http::assertSent(fn (HttpRequest $r) => $r->url() === self::ORTHANC.'/instances' && $r->method() === 'POST');
    }

    public function test_form_choice_wins_over_header_and_retry_is_idempotent(): void
    {
        $this->fakeOrthanc(1500, 700);
        $this->attachDicom('sintetica-panoramica.dcm', ['modality' => 'panoramic', 'acquired_on' => '2026-10-01'], str_repeat('e', 32));
        $this->attachDicom('sintetica-panoramica.dcm', ['modality' => 'panoramic', 'acquired_on' => '2026-10-01'], str_repeat('e', 32));
        $this->assertSame(1, Exam::count());
        $this->assertSame('2026-10-01', Exam::first()->acquired_on->format('Y-m-d'));
        $this->assertSame('panoramic', Exam::first()->modality);
    }

    public function test_dicom_rejected_when_disabled_or_store_unavailable(): void
    {
        config(['govision.dicom.enabled' => false]);
        $this->attachDicom('sintetica-periapical.dcm');
        $this->assertSame(0, Exam::count());
        $this->assertStringContainsString('não está habilitado', session('attach_results')[0]['message']);

        config(['govision.dicom.enabled' => true]);
        Http::fake(['*' => Http::response('', 503)]);
        $this->attachDicom('sintetica-periapical.dcm', ['modality' => ''], str_repeat('f', 32));
        $this->assertSame(0, Exam::count());
        $this->assertStringContainsString('indisponível', session('attach_results')[0]['message']);
    }

    public function test_dicom_source_is_owner_only(): void
    {
        $this->fakeOrthanc();
        $this->attachDicom('sintetica-periapical.dcm');
        $res = $this->as()->get('/arquivos/exames/1/dicom')->assertOk();
        $this->assertSame('application/dicom', $res->headers->get('Content-Type'));
        $this->as(8, 'Outro')->get('/arquivos/exames/1/dicom')->assertNotFound();
        $this->as(8, 'Outro')->get('/casos/1/exames/1/visualizar')->assertNotFound();
    }

    public function test_viewer_page_has_wasm_csp_only_there(): void
    {
        $this->fakeOrthanc();
        $this->attachDicom('sintetica-periapical.dcm');
        $page = $this->as()->get('/casos/1/exames/1/visualizar')->assertOk();
        $this->assertStringContainsString("'wasm-unsafe-eval'", $page->headers->get('Content-Security-Policy'));
        $page->assertSee('Calibração declarada, não verificada');
        $other = $this->as()->get('/casos/1/linha-do-tempo')->assertOk();
        $this->assertStringNotContainsString('wasm-unsafe-eval', $other->headers->get('Content-Security-Policy'));
        $other->assertSee('Abrir no visualizador');
    }

    public function test_marks_are_versioned_measured_on_server_and_conflict_checked(): void
    {
        $this->fakeOrthanc();
        $this->attachDicom('sintetica-periapical.dcm');
        $marks = [
            ['type' => 'length', 'points' => [[100, 50], [400, 450]], 'label' => 'comprimento radicular', 'tooth' => '36'],
            ['type' => 'angle', 'points' => [[10, 0], [0, 0], [0, 10]]],
            ['type' => 'ellipse', 'points' => [[50, 60], [50, 20], [30, 40], [70, 40]], 'label' => "área\x07 escura"],
        ];
        $r = $this->as()->postJson('/arquivos/exames/1/marcas', ['expected_version' => 0, 'marks' => $marks])->assertCreated();
        $this->assertSame(1, $r->json('version'));
        // 300 x 400 px a 0,04 mm/pixel = 20 mm; calculado no servidor, nunca recebido do navegador.
        $this->assertEquals(20.0, $r->json('marks.0.measure.mm'));
        $this->assertEquals(90.0, $r->json('marks.1.measure.deg'));
        $this->assertSame('área  escura', $r->json('marks.2.label'));
        $this->assertSame('declared_unverified', $r->json('calibration'));

        // Janela desatualizada não sobrescreve.
        $this->as()->postJson('/arquivos/exames/1/marcas', ['expected_version' => 0, 'marks' => []])->assertStatus(409);
        $this->as()->postJson('/arquivos/exames/1/marcas', ['expected_version' => 1, 'marks' => [$marks[0]]])->assertCreated()->assertJson(['version' => 2]);
        // Versões antigas continuam legíveis.
        $this->as()->getJson('/arquivos/exames/1/marcas?v=1')->assertOk()->assertJsonCount(3, 'marks');
        $this->as()->getJson('/arquivos/exames/1/marcas')->assertOk()->assertJsonCount(1, 'marks');
        $this->assertSame(2, ExamMark::count());
        $this->as(8, 'Outro')->getJson('/arquivos/exames/1/marcas')->assertNotFound();
        $this->as(8, 'Outro')->postJson('/arquivos/exames/1/marcas', ['expected_version' => 2, 'marks' => []])->assertNotFound();
    }

    public function test_marks_validation_rejects_bad_geometry(): void
    {
        $this->fakeOrthanc();
        $this->attachDicom('sintetica-periapical.dcm');
        $bad = [
            [['type' => 'laser', 'points' => [[1, 1]]]],
            [['type' => 'length', 'points' => [[1, 1]]]],
            [['type' => 'length', 'points' => [[1, 1], [9999, 1]]]],
            [['type' => 'point', 'points' => [['x', 1]]]],
            [['type' => 'length', 'points' => [[10, 10], [10.2, 10.3]]]],
            'nao-e-lista',
        ];
        foreach ($bad as $marks) {
            $this->as()->postJson('/arquivos/exames/1/marcas', ['expected_version' => 0, 'marks' => $marks])->assertStatus(422);
        }
        $this->assertSame(0, ExamMark::count());
    }
}
