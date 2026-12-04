<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Messages;
use App\GoVision\Review;
use App\GoVision\ReviewConflict;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Patient;
use Illuminate\Http\Request;

class CaseController extends Controller
{
    use OwnsRecords;

    public function create(Request $request)
    {
        $patients = Patient::ownedBy($this->viewer($request)->id)->latest()->get();

        return view('govision.cases.create', ['patients' => $patients, 'selected' => (int) $request->query('patient')]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'patient_id' => ['required', 'integer'],
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'clinical_question' => ['nullable', 'string', 'max:2000'],
        ]);
        $patient = $this->owned($request, Patient::class, $data['patient_id']);
        $case = CaseFile::create([
            'owner_id' => $patient->owner_id, 'patient_id' => $patient->id,
            'title' => trim($data['title']), 'clinical_question' => $data['clinical_question'] ?? null,
        ]);
        $case->log('case_created');

        return $request->expectsJson()
            ? response()->json(['id' => $case->id], 201)
            : redirect()->route('gv.cases.upload', $case);
    }

    public function upload(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $exam = $c->latestExam();
        $run = $exam?->latestRun();
        $notice = $run && in_array($run->status, [AnalysisRun::REJECTED, AnalysisRun::RETRYABLE], true) ? Messages::for((string) $run->code) + ['analysis_id' => $run->id] : null;

        return view('govision.cases.upload', [
            'case' => $c->load('patient'), 'notice' => $notice,
            'hasSample' => is_readable((string) config('govision.demo.sample_image')),
            'maxMb' => round(config('govision.upload.max_bytes') / 1048576),
        ]);
    }

    public function processing(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $exam = $c->latestExam();
        $run = $exam?->latestRun();
        if (! $run) {
            return redirect()->route('gv.cases.upload', $c);
        }

        return view('govision.cases.processing', ['case' => $c->load('patient'), 'exam' => $exam, 'run' => $run]);
    }

    public function show(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $exam = $c->latestExam();
        $run = $exam?->latestRun();
        $run = $run ? app(\App\GoVision\AnalysisPipeline::class)->reconcile($run) : null;
        if (! $run || ! in_array($run->status, [AnalysisRun::READY], true)) {
            return $run && ! $run->isTerminal()
                ? redirect()->route('gv.cases.processing', $c)
                : redirect()->route('gv.cases.upload', $c);
        }

        return view('govision.cases.show', [
            'case' => $c->load('patient'), 'exam' => $exam, 'run' => $run,
            'visual' => $run->effectiveVisual(), 'reviewed' => self::reviewedIds($run),
            'events' => $c->events()->limit(50)->get(), 'exams' => $c->exams()->with('runs')->get(),
            'evidenceNotice' => $run->code ? Messages::for($run->code) : null,
        ]);
    }

    // Concluir só sem pendências; grava snapshot selado (G04, G22).
    public function conclude(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $run = $c->latestExam()?->latestRun();
        abort_unless($run && $run->status === AnalysisRun::READY, 409);
        $version = (int) $request->validate(['version' => ['required', 'integer']])['version'];
        try {
            // omit_plan: escolha explícita de selar sem o plano gerado para outras entradas.
            $snap = Review::conclude($run, $version, $request->attributes->get('viewer'), $request->boolean('omit_plan'));
        } catch (ReviewConflict $e) {
            return redirect()->route('gv.cases.show', $c)->withErrors(['review' => $e->message()]);
        }
        $note = str_starts_with($snap['plan']['state'], 'omitted_') ? ' O plano anterior não foi incluído.' : '';

        return redirect()->route('gv.cases.show', $c)->with('status', 'Revisão concluída e selada (versão '.$snap['version'].').'.$note);
    }

    // Reabrir: o snapshot anterior continua válido; a próxima conclusão gera a sucessora.
    public function reopen(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        abort_unless($c->status === 'reviewed', 409);
        $c->update(['status' => 'in_review']);
        $c->log('review_reopened', []);

        return redirect()->route('gv.cases.show', $c)->with('status', 'Revisão reaberta. A versão selada anterior continua disponível.');
    }

    // Revisado: lê o snapshot selado (?v=N para versões anteriores); rascunho: estado atual.
    public function report(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $exam = $c->latestExam();
        $run = $exam?->latestRun();
        abort_unless($run && $run->status === AnalysisRun::READY, 404);
        $snap = $request->filled('v') ? Review::latestSnapshot($run, (int) $request->query('v'))
            : ($c->status === 'reviewed' ? Review::latestSnapshot($run) : null);
        abort_if($request->filled('v') && ! $snap, 404);
        $visual = $snap['visual'] ?? $run->effectiveVisual();

        return view('govision.cases.report', [
            'case' => $c->load('patient'), 'exam' => $exam, 'run' => $run, 'visual' => $visual, 'snapshot' => $snap,
            'evidence' => $snap ? $snap['evidence'] : $run->evidence,
            'evidenceStatus' => $snap ? $snap['evidence_status'] : $run->evidence_status,
            'hasMarks' => collect($snap['annotations'] ?? $run->annotations ?? [])->contains(fn ($a) => ($a['review_status'] ?? null) === 'reviewed'),
            'reviewed' => self::decided($visual), 'draft' => $snap === null,
            // Rascunho: estado atual do plano; selado: o que ficou registrado no snapshot.
            'planState' => $snap ? ($snap['plan']['state'] ?? 'legacy') : \App\GoVision\ClinicalInput::planState($run),
        ]);
    }

    public static function reviewedIds(AnalysisRun $run): array
    {
        return self::decided($run->effectiveVisual() ?? []);
    }

    // id => estado da decisão (aceito, corrigido, rejeitado, incluído).
    public static function decided(array $visual): array
    {
        $ids = [];
        foreach ($visual['findings'] ?? [] as $f) {
            if (Review::done($f)) {
                $ids[$f['id']] = $f['review_status'];
            }
        }

        return $ids;
    }
}
