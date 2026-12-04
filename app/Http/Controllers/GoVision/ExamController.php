<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\AnalysisPipeline;
use App\GoVision\Messages;
use App\GoVision\Upload\ImageInspector;
use App\GoVision\Upload\UploadRejected;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use Illuminate\Http\Request;

class ExamController extends Controller
{
    use OwnsRecords;

    // POST /casos/{case}/exames → 202 com o ID da análise (§1.4).
    public function store(Request $request, int $case, ImageInspector $inspector, AnalysisPipeline $pipeline)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $key = $request->header('Idempotency-Key');
        $key = is_string($key) && preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $key) ? $key : null;
        try {
            $img = $inspector->inspectUpload($request->file('image'));
        } catch (UploadRejected $e) {
            return response()->json(Messages::for($e->errorCode), 422);
        }

        try {
            return $this->accepted($c, ...$pipeline->intake($c, $img, $key));
        } catch (UploadRejected $e) {
            return response()->json(Messages::for($e->errorCode), 409);
        }
    }

    public function sample(Request $request, int $case, ImageInspector $inspector, AnalysisPipeline $pipeline)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $path = (string) config('govision.demo.sample_image');
        abort_unless(is_readable($path), 404);
        $img = $inspector->inspectBytes((string) file_get_contents($path));

        return $this->accepted($c, ...$pipeline->intake($c, $img, null, true));
    }

    private function accepted(CaseFile $c, $exam, $run, bool $created)
    {
        return response()->json([
            'exam_id' => $exam->id, 'analysis_id' => $run->id, 'created' => $created,
            'status_url' => route('gv.analyses.show', $run->id),
            'processing_url' => route('gv.cases.processing', $c),
        ], 202);
    }
}
