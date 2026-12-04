<?php

namespace App\Http\Controllers\GoVision;

use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\CasePhase;
use App\Models\GoVision\Exam;
use App\Models\GoVision\SlicerJob;
use App\Models\GoVision\Volume;
use Illuminate\Http\Request;

// Studio do caso: uma tela para o caso inteiro. Linha do tempo por fase (com o que ainda
// não entrou em nenhuma fase), visualizador conforme o item, e memória/plano/fontes ao lado.
class StudioController extends Controller
{
    use OwnsRecords;

    public function show(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case)->load('patient');
        $phases = $c->phases()->get();
        $exams = $c->gallery()->get();
        $volumes = Volume::where('case_id', $c->id)->with('jobs')->latest('id')->get();
        $notes = CaseNoteRevision::where('case_id', $c->id)->orderByDesc('revision')->get()->groupBy('note_key')->map->first()->values();

        // Em que fase cada exame/nota entrou (a primeira em que foi usado).
        $examPhase = [];
        $notePhase = [];
        foreach ($phases as $ph) {
            foreach ($ph->inputs['exams'] ?? [] as $e) {
                $examPhase[$e['id']] ??= $ph->number;
            }
            foreach ($ph->inputs['notes'] ?? [] as $n) {
                $notePhase[$n['note_key']] ??= $ph->number;
            }
        }

        $items = collect();
        foreach ($exams as $e) {
            $items->push(['type' => 'exam', 'id' => $e->id, 'key' => 'exam:'.$e->id, 'date' => $e->acquired_on?->format('Y-m-d'),
                'title' => $e->modalityLabel(), 'sub' => implode(' · ', array_filter([$e->regionLabel(), $e->isDicom() ? 'DICOM' : null])),
                'phase' => $examPhase[$e->id] ?? null, 'model' => $e, 'icon' => $e->isDicom() ? 'dicom' : $e->modality]);
        }
        foreach ($notes as $n) {
            $items->push(['type' => 'note', 'id' => $n->note_key, 'key' => 'note:'.$n->note_key, 'date' => $n->noted_on?->format('Y-m-d') ?? $n->created_at->format('Y-m-d'),
                'title' => CaseNoteRevision::CATEGORIES[$n->category] ?? 'Informação clínica', 'sub' => mb_substr($n->body, 0, 60),
                'phase' => $notePhase[$n->note_key] ?? null, 'model' => $n, 'icon' => 'note']);
        }
        foreach ($volumes as $v) {
            $items->push(['type' => 'volume', 'id' => $v->id, 'key' => 'volume:'.$v->id, 'date' => $v->acquired_on?->format('Y-m-d'),
                'title' => 'Tomografia · '.$v->title, 'sub' => \App\Models\GoVision\Volume::FORMAT_LABELS[$v->format],
                'phase' => null, 'model' => $v, 'icon' => 'volume', 'three_d' => true]);
        }
        $items = $items->sortByDesc(fn ($i) => ($i['date'] ?? '0000').sprintf('%08d', is_int($i['id']) ? $i['id'] : 0))->values();
        // Volumes 3D ainda não entram nas fases: não contam como pendentes de consolidação.
        $fresh = $items->filter(fn ($i) => $i['phase'] === null && $i['type'] !== 'volume');

        $selected = $this->selected($request, $items);
        $memory = $c->memory();
        $sealed = $c->lastSealedPhase();
        $open = $phases->first(fn ($p) => ! $p->sealed());
        $evidencePhase = $open && $open->evidence ? $open : $sealed;

        return view('govision.cases.studio', [
            'case' => $c, 'phases' => $phases, 'items' => $items, 'fresh' => $fresh, 'selected' => $selected,
            'memory' => $memory, 'sealed' => $sealed, 'open' => $open,
            'byTooth' => CasePhasesController::byTooth($memory),
            'evidencePhase' => $evidencePhase,
            'references' => collect($evidencePhase?->evidence['references'] ?? [])->take(12),
            'surfaces' => SlicerJob::where('case_id', $c->id)->where('kind', 'threshold_surface')->where('status', 'succeeded')->latest('id')->get(),
            'activity' => $this->activity($c, $phases),
            'ceph' => ($selected && $selected['type'] === 'exam' && $selected['model']->modality === 'cephalometric')
                ? \App\Models\GoVision\CephTracing::latestFor($selected['model']->id) : null,
            'cephMeasures' => \App\GoVision\Ceph\CephAnalysis::MEASURES,
            'slicer' => (bool) config('govision.slicer.enabled'), 'dicom' => (bool) config('govision.dicom.enabled'),
        ]);
    }

    // Processamentos em andamento no caso (análise, fase, Slicer): alimenta a faixa de estado.
    public function activity(CaseFile $c, $phases = null): array
    {
        $phases ??= $c->phases()->get();
        $out = [];
        $runs = AnalysisRun::whereIn('exam_id', Exam::where('case_id', $c->id)->select('id'))
            ->whereNotIn('status', AnalysisRun::TERMINAL)->count();
        if ($runs) {
            $out[] = ['label' => 'Leitura visual (GPT)', 'state' => $runs.' em andamento'];
        }
        foreach ($phases->filter->busy() as $p) {
            $out[] = ['label' => 'Fase '.$p->number, 'state' => $p->statusLabel()];
        }
        $jobs = SlicerJob::where('case_id', $c->id)->whereIn('status', ['queued', 'running'])->count();
        if ($jobs) {
            $out[] = ['label' => '3D Slicer', 'state' => $jobs.' tarefa(s)'];
        }

        return $out;
    }

    public function status(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);

        return response()->json(['activity' => $this->activity($c)]);
    }

    private function selected(Request $request, $items): ?array
    {
        $key = (string) $request->query('item', '');

        return $items->firstWhere('key', $key);
    }
}
