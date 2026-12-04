<?php

namespace App\Http\Controllers\GoVision;

use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Jobs\GoVision\RunSlicerJob;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\SlicerJob;
use App\Models\GoVision\Volume;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Experimento, fase 4: volumes 3D do caso e tarefas no 3D Slicer (lista fechada).
class VolumesController extends Controller
{
    use OwnsRecords;

    public function index(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $volumes = Volume::where('case_id', $c->id)->with('jobs')->latest('id')->get();
        $surfaces = SlicerJob::where('case_id', $c->id)->where('kind', 'threshold_surface')->where('status', 'succeeded')->latest('id')->get();

        return view('govision.cases.volumes', [
            'case' => $c->load('patient'), 'volumes' => $volumes, 'surfaces' => $surfaces,
            'enabled' => (bool) config('govision.slicer.enabled'),
            'maxMb' => round(min(config('govision.slicer.max_bytes'), self::phpUploadLimit()) / 1048576),
        ]);
    }

    public function store(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        abort_unless(config('govision.slicer.enabled'), 404);
        $file = $request->file('volume');
        $title = trim((string) $request->input('title', ''));
        $date = trim((string) $request->input('acquired_on', ''));
        $key = (string) $request->input('key', '');
        $key = preg_match('/^[a-z0-9]{32}$/D', $key) ? $key : null;
        $errors = [];
        if (! $file || ! $file->isValid()) {
            $errors['volume'] = 'Selecione o arquivo do volume.';
        } elseif ($file->getSize() > config('govision.slicer.max_bytes')) {
            $errors['volume'] = 'O volume excede o limite de envio.';
        }
        if ($title === '' || mb_strlen($title) > 120) {
            $errors['title'] = 'Dê um nome ao volume (até 120 caracteres).';
        }
        if ($date !== '') {
            $d = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ? Carbon::createFromFormat('!Y-m-d', $date) : false;
            if (! $d || $d->format('Y-m-d') !== $date || $d->isAfter(Carbon::today()->addDay()) || $d->year < 1950) {
                $errors['acquired_on'] = 'Data de aquisição inválida.';
            }
        }
        $format = $errors ? null : self::detect($file);
        if (! $errors && ! $format) {
            $errors['volume'] = 'Formato não aceito. Envie NRRD, NIfTI (.nii.gz) ou a série DICOM compactada em .zip.';
        }
        if ($errors) {
            return back()->withErrors($errors)->withInput();
        }

        $sha = hash_file('sha256', $file->getRealPath());
        $viewer = $this->viewer($request);
        $disk = Storage::disk(config('govision.disk'));
        $vol = DB::transaction(function () use ($c, $file, $title, $date, $key, $sha, $format, $viewer, $disk) {
            if ($key && ($existing = Volume::where('case_id', $c->id)->where('idempotency_key', $key)->lockForUpdate()->first())) {
                return $existing;
            }
            $vol = Volume::create(['owner_id' => $c->owner_id, 'case_id' => $c->id, 'title' => $title, 'acquired_on' => $date ?: null,
                'format' => $format, 'sha256' => $sha, 'bytes' => $file->getSize(), 'status' => 'pending', 'idempotency_key' => $key]);
            $stream = fopen($file->getRealPath(), 'rb');
            $disk->writeStream($vol->sourcePath(), $stream);
            is_resource($stream) && fclose($stream);
            $job = SlicerJob::create(['owner_id' => $c->owner_id, 'case_id' => $c->id, 'volume_id' => $vol->id, 'kind' => 'volume_info',
                'params' => [], 'author_name' => mb_substr($viewer->name, 0, 120), 'author_id' => $viewer->id]);
            $c->log('volume_attached', ['volume_id' => $vol->id, 'format' => $format, 'acquired_on' => $date ?: null]);
            RunSlicerJob::dispatch($job->id)->afterCommit();

            return $vol;
        });

        return redirect()->route('gv.cases.volumes', $c)->with('status', 'Volume "'.$vol->title.'" recebido. O Slicer está lendo a geometria.');
    }

    public function surface(Request $request, int $volume)
    {
        $vol = $this->owned($request, Volume::class, $volume);
        abort_unless(config('govision.slicer.enabled'), 404);
        $c = $vol->caseFile;
        if ($vol->status !== 'ready') {
            return back()->withErrors(['surface' => 'O volume ainda não foi lido pelo Slicer.']);
        }
        $num = fn ($k, $lo, $hi, $def) => is_numeric($request->input($k)) ? max($lo, min($hi, (float) $request->input($k))) : $def;
        $params = [
            'lower' => $num('lower', -5000, 60000, 1200), 'upper' => $num('upper', -5000, 60000, 60000),
            'smoothing' => $num('smoothing', 0, 1, 0.5), 'decimate' => $num('decimate', 0, 0.95, 0.5),
            'largest_only' => $request->boolean('largest_only'),
        ];
        if ($params['lower'] >= $params['upper']) {
            return back()->withErrors(['surface' => 'O limite inferior deve ser menor que o superior.'])->withInput();
        }
        $viewer = $this->viewer($request);
        $created = DB::transaction(function () use ($vol, $c, $params, $viewer) {
            // Uma tarefa por volume de cada vez.
            if (SlicerJob::where('volume_id', $vol->id)->whereIn('status', ['queued', 'running'])->lockForUpdate()->exists()) {
                return null;
            }
            $job = SlicerJob::create(['owner_id' => $c->owner_id, 'case_id' => $c->id, 'volume_id' => $vol->id, 'kind' => 'threshold_surface',
                'params' => $params, 'author_name' => mb_substr($viewer->name, 0, 120), 'author_id' => $viewer->id]);
            $c->log('slicer_job_requested', ['volume_id' => $vol->id, 'job_id' => $job->id, 'kind' => 'threshold_surface']);
            RunSlicerJob::dispatch($job->id)->afterCommit();

            return $job;
        });
        if (! $created) {
            return back()->withErrors(['surface' => 'Já existe uma tarefa em andamento para este volume.']);
        }

        return redirect()->route('gv.cases.volumes', $c)->with('status', 'Superfície solicitada ao Slicer.');
    }

    public function status(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $jobs = SlicerJob::where('case_id', $c->id)->latest('id')->limit(30)->get();

        return response()->json(['busy' => $jobs->contains(fn ($j) => $j->busy()),
            'jobs' => $jobs->map(fn ($j) => ['id' => $j->id, 'status' => $j->status, 'label' => SlicerJob::STATUS_LABELS[$j->status] ?? $j->status])]);
    }

    public function preview(Request $request, int $volume)
    {
        $vol = $this->owned($request, Volume::class, $volume);
        $disk = Storage::disk(config('govision.disk'));
        abort_unless($disk->exists($vol->previewPath()), 404);

        return response($disk->get($vol->previewPath()), 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'inline; filename="volume-'.$vol->id.'.png"']);
    }

    public function jobFile(Request $request, int $job, string $name)
    {
        $j = $this->owned($request, SlicerJob::class, $job);
        abort_unless(in_array($name, ['surface.stl', 'preview.png'], true) && in_array($name, $j->files ?? [], true), 404);
        $disk = Storage::disk(config('govision.disk'));
        abort_unless($disk->exists($j->dir().'/'.$name), 404);
        $type = str_ends_with($name, '.png') ? 'image/png' : 'model/stl';

        return response($disk->get($j->dir().'/'.$name), 200, ['Content-Type' => $type,
            'Content-Disposition' => 'inline; filename="caso-'.$j->case_id.'-tarefa-'.$j->id.'-'.$name.'"']);
    }

    // Tipo pelo conteúdo: cabeçalho NRRD, gzip de NIfTI ou zip.
    private static function detect($file): ?string
    {
        $fh = fopen($file->getRealPath(), 'rb');
        $head = (string) fread($fh, 8);
        fclose($fh);
        $name = strtolower((string) $file->getClientOriginalName());
        if (str_starts_with($head, 'NRRD000')) {
            return 'nrrd';
        }
        if (str_starts_with($head, "\x1f\x8b") && str_ends_with($name, '.nii.gz')) {
            return 'nifti';
        }
        if (str_starts_with($head, "PK\x03\x04") && str_ends_with($name, '.zip')) {
            return 'dicom_zip';
        }

        return null;
    }

    private static function phpUploadLimit(): int
    {
        $v = trim((string) ini_get('upload_max_filesize'));
        $n = (int) $v;

        return match (strtoupper(substr($v, -1))) {
            'G' => $n * 1073741824, 'M' => $n * 1048576, 'K' => $n * 1024, default => $n ?: PHP_INT_MAX,
        };
    }
}
