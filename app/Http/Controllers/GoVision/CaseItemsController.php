<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Dicom\DicomHeader;
use App\GoVision\Dicom\DicomImport;
use App\GoVision\Dicom\DicomImporter;
use App\GoVision\Dicom\DicomRejected;
use App\GoVision\Messages;
use App\GoVision\Upload\ImageInspector;
use App\GoVision\Upload\UploadRejected;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\Exam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

// Caso longitudinal, etapa 1 (04/12/2026): linha do tempo, galeria com filtros, anexo em
// lote com tipo/data/região por arquivo e correção de metadados. Anexar NÃO dispara análise.
class CaseItemsController extends Controller
{
    use OwnsRecords;

    public const BATCH_MAX = 12;

    public function timeline(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $filters = $this->filters($request);
        $all = $c->gallery()->get();
        $items = $all->filter(fn (Exam $e) => $this->matches($e, $filters))->values();
        // Notas: todas as revisões, agrupadas pela nota; a mais recente primeiro em cada grupo.
        $analysisExam = $c->latestExam();
        $notes = CaseNoteRevision::where('case_id', $c->id)->orderByDesc('revision')->get()->groupBy('note_key')
            ->sortByDesc(fn ($revs) => $revs->first()->created_at)->values();

        return view('govision.cases.timeline', [
            'case' => $c->load('patient'), 'items' => $items, 'total' => $all->count(), 'filters' => $filters,
            'timeline' => $this->timelineRows($c, $all, $notes), 'analysisExam' => $analysisExam, 'notes' => $notes,
            // Panorâmica de contexto para periapicais e fotos: a da avaliação atual ou a mais recente.
            'contextPano' => $analysisExam ?? $all->firstWhere('modality', 'panoramic'),
            'noteKey' => Str::lower(Str::random(32)),
            'batchKey' => Str::lower(Str::random(32)), 'batchMax' => self::BATCH_MAX,
            'maxMb' => round(config('govision.upload.max_bytes') / 1048576),
        ]);
    }

    // POST /casos/{case}/anexos — files[i] + meta[i][modality|acquired_on|region|laterality|view|description].
    // Cada arquivo é validado e gravado de forma independente: um erro não derruba os demais.
    public function attach(Request $request, int $case, ImageInspector $inspector, DicomImporter $importer)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        // Índices preservados: a linha i do formulário casa files[i] com meta[i] (linhas vazias são puladas).
        $files = $request->file('files');
        $files = is_array($files) ? array_filter($files, fn ($f, $k) => is_int($k) && $k >= 0 && $k < 100 && $f instanceof \Illuminate\Http\UploadedFile, ARRAY_FILTER_USE_BOTH) : [];
        $meta = $request->input('meta');
        $meta = is_array($meta) ? $meta : [];
        $batch = (string) $request->input('batch', '');
        $batch = preg_match('/^[a-z0-9]{32}$/D', $batch) ? $batch : null;
        if ($files === [] || count($files) > self::BATCH_MAX) {
            $msg = $files === [] ? 'Selecione ao menos um arquivo.' : 'Envie no máximo '.self::BATCH_MAX.' arquivos por vez.';

            return $this->answer($request, $c, [], $msg);
        }

        $results = [];
        foreach ($files as $i => $file) {
            $name = mb_substr((string) $file?->getClientOriginalName(), 0, 80);
            $rowMeta = is_array($meta[$i] ?? null) ? $meta[$i] : [];
            try {
                $bytes = $this->readUpload($file);
                $dicom = null;
                if (DicomHeader::looksLikeDicom($bytes)) {
                    if (! config('govision.dicom.enabled')) {
                        throw new DicomRejected('DICOM_DISABLED');
                    }
                    $dicom = $importer->import($bytes);
                    // Campos vazios do formulário recebem o que o cabeçalho DICOM informa.
                    if (($rowMeta['modality'] ?? '') === '' && $dicom->modality) {
                        $rowMeta['modality'] = $dicom->modality;
                    }
                    if (($rowMeta['acquired_on'] ?? '') === '' && $dicom->studyDate) {
                        $rowMeta['acquired_on'] = $dicom->studyDate;
                    }
                }
                [$data, $errors] = Exam::normalizeMeta($rowMeta);
                if ($errors) {
                    $results[] = ['file' => $name, 'ok' => false, 'message' => implode(' ', $errors)];

                    continue;
                }
                $img = $dicom ? $dicom->display : $inspector->inspectBytes($bytes);
                [$exam, $created] = $this->store($c, $img, $data, $batch ? 'b'.$batch.'-'.$i : null, $dicom);
                $results[] = ['file' => $name, 'ok' => true, 'exam_id' => $exam->id, 'created' => $created,
                    'message' => $exam->modalityLabel().' · '.$exam->acquiredLabel().($dicom ? ' · DICOM' : '')];
            } catch (UploadRejected|DicomRejected $e) {
                $results[] = ['file' => $name, 'ok' => false, 'message' => Messages::for($e->errorCode)['message']];
            }
        }

        return $this->answer($request, $c, $results);
    }

    public function updateMeta(Request $request, int $case, int $exam)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $e = Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->findOrFail($exam);
        [$data, $errors] = Exam::normalizeMeta($request->only(['modality', 'acquired_on', 'region', 'laterality', 'view', 'description']));
        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }
        // Exame com análise continua panorâmica: a análise e o relatório selado dependem disso.
        if ($e->runs()->exists() && $data['modality'] !== $e->modality) {
            return back()->withErrors(['modality' => 'Este exame já tem análise; o tipo não pode ser alterado.']);
        }
        $before = ['modality' => $e->modality, 'acquired_on' => $e->acquired_on?->format('Y-m-d'), 'region' => $e->region,
            'laterality' => $e->laterality, 'view' => $e->view, 'description' => $e->description];
        $changed = array_keys(array_filter($before, fn ($v, $k) => (string) $v !== (string) $data[$k], ARRAY_FILTER_USE_BOTH));
        $e->update($data);
        // Só os nomes dos campos: a descrição livre nunca vai para o histórico.
        $c->log('item_metadata_updated', ['exam_id' => $e->id, 'fields' => $changed]);

        return redirect()->route('gv.cases.timeline', $c)->with('status', 'Dados do arquivo #'.$e->id.' atualizados.');
    }

    // Mesmas regras do ImageInspector para transferência e tamanho; o DICOM tem limite próprio.
    private function readUpload(?\Illuminate\Http\UploadedFile $file): string
    {
        if ($file === null) {
            throw new UploadRejected('UPLOAD_INTERRUPTED');
        }
        if (! $file->isValid()) {
            throw new UploadRejected(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'UPLOAD_TOO_LARGE',
                UPLOAD_ERR_PARTIAL, UPLOAD_ERR_NO_FILE => 'UPLOAD_INTERRUPTED',
                default => 'UPLOAD_UNREADABLE',
            });
        }
        $size = $file->getSize();
        $max = max(config('govision.upload.max_bytes'), config('govision.dicom.enabled') ? config('govision.dicom.max_bytes') : 0);
        if ($size === false || $size > $max) {
            throw new UploadRejected('UPLOAD_TOO_LARGE');
        }

        return (string) file_get_contents($file->getRealPath());
    }

    private function store(CaseFile $c, $img, array $data, ?string $key, ?DicomImport $dicom = null): array
    {
        $disk = Storage::disk(config('govision.disk'));

        return DB::transaction(function () use ($c, $img, $data, $key, $disk, $dicom) {
            if ($key !== null) {
                $existing = Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->where('idempotency_key', $key)->lockForUpdate()->first();
                if ($existing) {
                    if (! hash_equals((string) ($dicom ? $existing->source_sha256 : $existing->sha256), $dicom ? $dicom->sourceSha256 : $img->sha256)) {
                        throw new UploadRejected('UPLOAD_CONFLICT');
                    }

                    return [$existing, false];
                }
            }
            $exam = Exam::create($data + [
                'owner_id' => $c->owner_id, 'case_id' => $c->id, 'sha256' => $img->sha256, 'mime' => $img->mime,
                'bytes' => strlen($img->bytes), 'width' => $img->width, 'height' => $img->height, 'idempotency_key' => $key,
            ] + ($dicom ? ['source_format' => 'dicom', 'dicom' => $dicom->meta, 'orthanc_id' => $dicom->orthancId, 'source_sha256' => $dicom->sourceSha256] : []));
            $disk->put($exam->originalPath(), $img->bytes);
            if ($dicom) {
                $disk->put($exam->dicomPath(), $dicom->source);
            }
            // Histórico sem dados pessoais: só IDs, tipo e data de aquisição.
            $c->log('item_attached', ['exam_id' => $exam->id, 'modality' => $exam->modality, 'acquired_on' => $data['acquired_on'], 'format' => $dicom ? 'dicom' : 'image']);

            return [$exam, true];
        });
    }

    private function answer(Request $request, CaseFile $c, array $results, ?string $error = null)
    {
        $ok = count(array_filter($results, fn ($r) => $r['ok']));
        if ($request->expectsJson()) {
            return response()->json(['results' => $results, 'saved' => $ok, 'error' => $error], $error ? 422 : ($ok ? 201 : 422));
        }
        $redirect = redirect()->route('gv.cases.timeline', $c)->with('attach_results', $results);

        return $error ? $redirect->withErrors(['files' => $error]) : $redirect->with('status', $ok.' de '.count($results).' arquivo(s) anexado(s).');
    }

    private function filters(Request $request): array
    {
        $mod = (string) $request->query('tipo', '');
        $from = (string) $request->query('de', '');
        $to = (string) $request->query('ate', '');
        $region = Exam::normalizeRegion($request->query('regiao'));

        return [
            'tipo' => array_key_exists($mod, Exam::MODALITIES) ? $mod : '',
            'de' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) ? $from : '',
            'ate' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) ? $to : '',
            'regiao' => is_string($region) ? $region : '',
        ];
    }

    private function matches(Exam $e, array $f): bool
    {
        if ($f['tipo'] !== '' && $e->modality !== $f['tipo']) {
            return false;
        }
        // Período usa a data de aquisição; sem data não entra em filtro de período.
        if (($f['de'] !== '' || $f['ate'] !== '') && ! $e->acquired_on) {
            return false;
        }
        if ($f['de'] !== '' && $e->acquired_on->format('Y-m-d') < $f['de']) {
            return false;
        }
        if ($f['ate'] !== '' && $e->acquired_on->format('Y-m-d') > $f['ate']) {
            return false;
        }
        if ($f['regiao'] !== '') {
            return $e->region !== null && $this->regionOverlaps($e->region, $f['regiao']);
        }

        return true;
    }

    // Região do filtro casa com a do item por palavra-chave igual ou dentes FDI em comum.
    private function regionOverlaps(string $item, string $filter): bool
    {
        if (array_key_exists($filter, Exam::REGIONS) || array_key_exists($item, Exam::REGIONS)) {
            return $item === $filter;
        }

        return array_intersect(self::teeth($item), self::teeth($filter)) !== [];
    }

    private static function teeth(string $region): array
    {
        $out = [];
        foreach (explode(',', str_replace(' ', '', $region)) as $part) {
            $ends = explode('-', $part);
            if (count($ends) === 2 && $ends[0][0] === $ends[1][0]) {
                [$a, $b] = [(int) $ends[0], (int) $ends[1]];
                foreach (range(min($a, $b), max($a, $b)) as $t) {
                    $out[] = (string) $t;
                }
            } else {
                array_push($out, ...$ends);
            }
        }

        return $out;
    }

    // Linha do tempo: aquisições pela data do exame; eventos (inclusão, análise, selamento) pela data em que ocorreram.
    private function timelineRows(CaseFile $c, $exams, $notes): array
    {
        $rows = [];
        foreach ($notes as $revs) {
            $n = $revs->first();
            if ($n->noted_on) {
                $rows[] = ['date' => $n->noted_on->format('Y-m-d'), 'kind' => 'note', 'exam' => null, 'note' => $n,
                    'label' => 'Informação clínica: '.$n->categoryLabel(), 'when' => $n->noted_on->format('d/m/Y')];
            }
        }
        foreach ($exams as $e) {
            if ($e->acquired_on) {
                $rows[] = ['date' => $e->acquired_on->format('Y-m-d'), 'kind' => 'acquired', 'exam' => $e,
                    'label' => $e->modalityLabel().' adquirida', 'when' => $e->acquired_on->format('d/m/Y')];
            }
        }
        $labels = ['case_created' => 'Caso criado', 'exam_uploaded' => 'Exame enviado para análise', 'item_attached' => 'Arquivo incluído no caso',
            'item_metadata_updated' => 'Dados de arquivo corrigidos', 'review_concluded' => 'Revisão concluída e selada', 'review_reopened' => 'Revisão reaberta',
            'note_added' => 'Informação clínica registrada', 'note_revised' => 'Informação clínica corrigida',
            'phase_created' => 'Fase aberta para consolidação', 'phase_sealed' => 'Fase selada e memória atualizada', 'phase_discarded' => 'Rascunho de fase descartado'];
        foreach ($c->events()->limit(200)->get() as $ev) {
            if (! isset($labels[$ev->kind])) {
                continue;
            }
            $rows[] = ['date' => $ev->created_at->format('Y-m-d H:i:s'), 'kind' => 'event', 'exam' => null,
                'label' => $labels[$ev->kind].(isset($ev->data['exam_id']) ? ' (#'.$ev->data['exam_id'].')' : '').(isset($ev->data['version']) ? ' · v'.$ev->data['version'] : '').(isset($ev->data['phase']) ? ' · fase '.$ev->data['phase'] : ''),
                'when' => $ev->created_at->timezone('America/Sao_Paulo')->format('d/m/Y H:i')];
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return $rows;
    }
}
