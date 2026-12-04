<?php

namespace App\Jobs\GoVision;

use App\GoVision\Slicer\SlicerClient;
use App\GoVision\Slicer\SlicerRejected;
use App\GoVision\Slicer\SlicerUnavailable;
use App\Models\GoVision\SlicerJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

// Envia a tarefa ao executor e acompanha por reagendamentos curtos: o worker nunca fica
// preso aos minutos de processamento do Slicer.
class RunSlicerJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    // Arquivos que o GO Vision aceita de volta do executor.
    public const FILES = ['result.json', 'preview.png', 'surface.stl'];

    public function __construct(public int $jobId) {}

    public function handle(SlicerClient $client): void
    {
        $job = SlicerJob::find($this->jobId);
        if (! $job || ! $job->busy()) {
            return;
        }
        $disk = Storage::disk(config('govision.disk'));
        try {
            if (! $job->remote_id) {
                $vol = $job->volume;
                $stream = $disk->readStream($vol->sourcePath());
                $id = $client->submit($job->kind, $job->params, $stream, 'volume'.\App\Models\GoVision\Volume::FORMATS[$vol->format]);
                $job->update(['remote_id' => $id, 'status' => 'running']);
                $this->again();

                return;
            }
            $s = $client->status($job->remote_id);
        } catch (SlicerRejected $e) {
            $this->fail($job, 'Entrada recusada pelo Slicer: '.mb_substr($e->getMessage(), 0, 200));

            return;
        } catch (SlicerUnavailable) {
            // Executor fora do ar: tenta de novo até o prazo da tarefa.
            $this->expiredOr($job, 'O executor do Slicer não respondeu dentro do prazo.');

            return;
        }

        $status = $s['status'] ?? '';
        if (in_array($status, ['queued', 'running'], true)) {
            $this->expiredOr($job, 'O Slicer não terminou dentro do prazo.');

            return;
        }
        if ($status !== 'succeeded') {
            $this->fail($job, 'O Slicer não concluiu: '.mb_substr((string) ($s['error'] ?? 'falha'), 0, 200));

            return;
        }
        $files = [];
        foreach (array_intersect(self::FILES, (array) ($s['files'] ?? [])) as $name) {
            $disk->put($job->dir().'/'.$name, $client->file($job->remote_id, $name));
            $files[] = $name;
        }
        $result = is_array($s['result'] ?? null) ? $s['result'] : [];
        $job->update(['status' => 'succeeded', 'result' => $result, 'files' => $files, 'finished_at' => now(), 'error' => null]);

        $vol = $job->volume;
        if ($job->kind === 'volume_info') {
            if (in_array('preview.png', $files, true)) {
                $disk->copy($job->dir().'/preview.png', $vol->previewPath());
            }
            $vol->update(['status' => 'ready', 'geometry' => $result['geometry'] ?? null, 'error' => null]);
        }
        $vol->caseFile->log('slicer_job_finished', ['volume_id' => $vol->id, 'job_id' => $job->id, 'kind' => $job->kind, 'status' => 'succeeded']);
    }

    public function failed(\Throwable $e): void
    {
        if ($job = SlicerJob::find($this->jobId)) {
            $this->fail($job, 'Falha ao acompanhar a tarefa.');
        }
    }

    private function again(): void
    {
        self::dispatch($this->jobId)->delay(now()->addSeconds((int) config('govision.slicer.poll_seconds')));
    }

    private function expiredOr(SlicerJob $job, string $message): void
    {
        if ($job->created_at->diffInSeconds(now()) > (int) config('govision.slicer.max_wait_seconds')) {
            $this->fail($job, $message);

            return;
        }
        $this->again();
    }

    private function fail(SlicerJob $job, string $message): void
    {
        $job->update(['status' => 'failed', 'error' => mb_substr($message, 0, 300), 'finished_at' => now()]);
        if ($job->kind === 'volume_info') {
            $job->volume->update(['status' => 'failed', 'error' => mb_substr($message, 0, 300)]);
        }
        $job->volume->caseFile->log('slicer_job_finished', ['volume_id' => $job->volume_id, 'job_id' => $job->id, 'kind' => $job->kind, 'status' => 'failed']);
    }
}
