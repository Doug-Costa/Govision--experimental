<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\AnnotationRenderer;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\AnalysisRun;
use App\Models\GoVision\Exam;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

// Arquivos só por rota autorizada; nomes de download sem dados do paciente.
class FileController extends Controller
{
    use OwnsRecords;

    public function original(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        $ext = config('govision.upload.mimes')[$e->mime] ?? 'bin';

        return response(Storage::disk(config('govision.disk'))->get($e->originalPath()), 200, [
            'Content-Type' => $e->mime,
            'Content-Disposition' => 'inline; filename="exame-'.$e->id.'.'.$ext.'"',
        ]);
    }

    // Figura do acervo citada no plano, guardada com a análise.
    public function figure(Request $request, int $analysis, string $figure)
    {
        $run = $this->owned($request, AnalysisRun::class, $analysis);
        $path = $run->exam->runDir($run->id).'/figures/'.$figure.'.png';
        $disk = Storage::disk(config('govision.disk'));
        abort_unless($disk->exists($path), 404);

        return response($disk->get($path), 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'inline; filename="figura-'.substr($figure, 0, 12).'.png"']);
    }

    public function annotated(Request $request, int $analysis)
    {
        $run = $this->owned($request, AnalysisRun::class, $analysis);
        // ?v=N: imagem da revisão selada N (snapshot), não do estado atual.
        $snap = $request->filled('v') ? \App\GoVision\Review::latestSnapshot($run, (int) $request->query('v')) : null;
        abort_if($request->filled('v') && ! $snap, 404);
        $png = AnnotationRenderer::render($run, $snap['annotations'] ?? null);
        if ($png === null) {
            return redirect()->route('gv.files.original', $run->exam_id);
        }

        return response($png, 200, ['Content-Type' => 'image/png', 'Content-Disposition' => 'inline; filename="exame-'.$run->exam_id.'-anotado-v'.$run->review_version.'.png"']);
    }
}
