<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Ceph\CephAnalysis;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CephTracing;
use App\Models\GoVision\Exam;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Cefalometria lateral: marcação guiada dos pontos e análise calculada no servidor.
class CephController extends Controller
{
    use OwnsRecords;

    public function show(Request $request, int $case, int $exam)
    {
        $c = $this->owned($request, CaseFile::class, $case)->load('patient');
        $e = Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->findOrFail($exam);
        $versions = CephTracing::where('exam_id', $e->id)->orderByDesc('version')->get(['id', 'version', 'created_at', 'author_name']);

        return view('govision.cases.ceph', ['case' => $c, 'exam' => $e, 'versions' => $versions,
            'landmarks' => CephAnalysis::LANDMARKS, 'measures' => CephAnalysis::MEASURES]);
    }

    public function data(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        $v = $request->filled('v') ? (int) $request->query('v') : null;
        $t = $v ? CephTracing::where('exam_id', $e->id)->where('version', $v)->first() : CephTracing::latestFor($e->id);
        abort_if($v && ! $t, 404);

        return response()->json($this->payload($e, $t));
    }

    public function save(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        [$points, $error] = CephAnalysis::normalize($request->input('points'), (int) $e->width, (int) $e->height);
        if ($error) {
            return response()->json(['error' => $error], 422);
        }
        if (count($points) < 3) {
            return response()->json(['error' => 'Marque ao menos três pontos antes de salvar.'], 422);
        }
        $expected = (int) $request->input('expected_version', -1);
        $measures = CephAnalysis::measure($points, $e->spacing());
        $viewer = $this->viewer($request);
        try {
            $saved = DB::transaction(function () use ($e, $expected, $points, $measures, $viewer) {
                $latest = (int) CephTracing::where('exam_id', $e->id)->lockForUpdate()->max('version');
                if ($latest !== $expected) {
                    return null;
                }
                $t = CephTracing::create(['owner_id' => $e->owner_id, 'case_id' => $e->case_id, 'exam_id' => $e->id, 'version' => $latest + 1,
                    'analysis' => CephAnalysis::VERSION, 'points' => $points, 'measures' => $measures,
                    'calibration' => $e->spacing() ? 'declared_unverified' : 'none',
                    'author_name' => mb_substr($viewer->name, 0, 120), 'author_id' => $viewer->id]);
                $e->caseFile->log('ceph_traced', ['exam_id' => $e->id, 'version' => $t->version, 'points' => count($points), 'measures' => count($measures)]);

                return $t;
            });
        } catch (UniqueConstraintViolationException) {
            $saved = null;
        }
        if (! $saved) {
            return response()->json(['error' => 'O traçado foi alterado em outra janela. Recarregue para ver a versão atual.'], 409);
        }

        return response()->json($this->payload($e, $saved), 201);
    }

    private function payload(Exam $e, ?CephTracing $t): array
    {
        return ['exam_id' => $e->id, 'version' => $t?->version ?? 0, 'points' => (object) ($t?->points ?? []),
            'measures' => (object) ($t?->measures ?? []), 'author' => $t?->author_name, 'saved_at' => $t?->created_at?->toIso8601String(),
            'image' => ['width' => $e->width, 'height' => $e->height, 'url' => route('gv.files.original', $e->id)],
            'spacing' => $e->spacing()];
    }
}
