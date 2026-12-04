<?php

use App\Http\Controllers\GoVision\AnalysisController;
use App\Http\Controllers\GoVision\AuthController;
use App\Http\Controllers\GoVision\CaseController;
use App\Http\Controllers\GoVision\CaseItemsController;
use App\Http\Controllers\GoVision\CaseNotesController;
use App\Http\Controllers\GoVision\CasePhasesController;
use App\Http\Controllers\GoVision\CompareController;
use App\Http\Controllers\GoVision\ExamController;
use App\Http\Controllers\GoVision\FileController;
use App\Http\Controllers\GoVision\PatientController;
use App\Http\Controllers\GoVision\PortalController;
use App\Http\Middleware\GoVisionAuth;
use Illuminate\Support\Facades\Route;

// Tudo sob o prefixo secreto (GOVISION_PATH_PREFIX). Nada aqui é linkado pelo portal.
Route::prefix(config('govision.path_prefix'))->name('gv.')->group(function () {
    Route::get('assets/{file}', function (string $file) {
        $path = resource_path('govision/'.$file);
        abort_unless(is_file($path), 404);
        $type = ['css' => 'text/css; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'svg' => 'image/svg+xml'][pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream';

        return response(file_get_contents($path), 200, ['Content-Type' => $type, 'Cache-Control' => 'public, max-age=31536000, immutable']);
    })->where('file', '(app\.css|app\.js)')->name('asset');
    Route::get('robots.txt', fn () => response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain']))->name('robots');
    Route::get('entrar', [AuthController::class, 'show'])->name('login');
    Route::post('entrar', [AuthController::class, 'login'])->name('login.store');

    Route::middleware(GoVisionAuth::class)->group(function () {
        Route::post('sair', [AuthController::class, 'logout'])->name('logout');
        // Vitrine do DentalGO (cópia de interface) com o GO Vision integrado.
        Route::get('/', [PortalController::class, 'home'])->name('home');
        Route::get('inicio/{tab}', [PortalController::class, 'section'])->where('tab', '[a-z]+')->name('portal.section');

        Route::get('pacientes', [PatientController::class, 'index'])->name('patients.index');
        Route::get('pacientes/novo', [PatientController::class, 'create'])->name('patients.create');
        Route::post('pacientes', [PatientController::class, 'store'])->name('patients.store');
        Route::get('pacientes/{patient}', [PatientController::class, 'show'])->whereNumber('patient')->name('patients.show');

        Route::get('casos/novo', [CaseController::class, 'create'])->name('cases.create');
        Route::post('casos', [CaseController::class, 'store'])->name('cases.store');
        Route::get('casos/{case}', [CaseController::class, 'show'])->whereNumber('case')->name('cases.show');
        Route::get('casos/{case}/exame', [CaseController::class, 'upload'])->whereNumber('case')->name('cases.upload');
        Route::get('casos/{case}/processar', [CaseController::class, 'processing'])->whereNumber('case')->name('cases.processing');
        Route::post('casos/{case}/concluir', [CaseController::class, 'conclude'])->whereNumber('case')->name('cases.conclude');
        Route::get('casos/{case}/relatorio', [CaseController::class, 'report'])->whereNumber('case')->name('cases.report');

        Route::post('casos/{case}/exames', [ExamController::class, 'store'])->whereNumber('case')->middleware('throttle:20,1')->name('exams.store');
        Route::post('casos/{case}/exames/exemplo', [ExamController::class, 'sample'])->whereNumber('case')->middleware('throttle:20,1')->name('exams.sample');

        Route::get('analises/{analysis}', [AnalysisController::class, 'show'])->whereNumber('analysis')->name('analyses.show');
        Route::post('analises/{analysis}/retry', [AnalysisController::class, 'retry'])->whereNumber('analysis')->middleware('throttle:10,1')->name('analyses.retry');
        Route::post('analises/{analysis}/achados/{finding}', [AnalysisController::class, 'reviewFinding'])->whereNumber('analysis')->where('finding', '[A-Za-z0-9_-]{1,16}')->name('analyses.review');
        Route::post('analises/{analysis}/achados/{finding}/corrigir', [AnalysisController::class, 'editFinding'])->whereNumber('analysis')->where('finding', '[A-Za-z0-9_-]{1,16}')->name('analyses.edit');
        Route::post('analises/{analysis}/achados/{finding}/rejeitar', [AnalysisController::class, 'rejectFinding'])->whereNumber('analysis')->where('finding', '[A-Za-z0-9_-]{1,16}')->name('analyses.reject');
        Route::post('analises/{analysis}/achados', [AnalysisController::class, 'addFinding'])->whereNumber('analysis')->name('analyses.add');
        // Caso longitudinal, etapa 1: linha do tempo, anexos em lote e metadados por arquivo.
        Route::get('casos/{case}/linha-do-tempo', [CaseItemsController::class, 'timeline'])->whereNumber('case')->name('cases.timeline');
        Route::post('casos/{case}/anexos', [CaseItemsController::class, 'attach'])->whereNumber('case')->middleware('throttle:10,1')->name('cases.attach');
        Route::post('casos/{case}/arquivos/{exam}/dados', [CaseItemsController::class, 'updateMeta'])->whereNumber('case')->whereNumber('exam')->middleware('throttle:30,1')->name('cases.items.meta');
        // Etapa 2: comparação lado a lado e informações clínicas versionadas.
        Route::get('casos/{case}/comparar', [CompareController::class, 'show'])->whereNumber('case')->name('cases.compare');
        Route::post('casos/{case}/informacoes', [CaseNotesController::class, 'store'])->whereNumber('case')->middleware('throttle:30,1')->name('cases.notes.store');
        Route::post('casos/{case}/informacoes/{note}/revisar', [CaseNotesController::class, 'revise'])->whereNumber('case')->where('note', '[a-z0-9]{32}')->middleware('throttle:30,1')->name('cases.notes.revise');
        Route::post('casos/{case}/reabrir', [CaseController::class, 'reopen'])->whereNumber('case')->name('cases.reopen');
        // Experimento, fase 2: caso com hash próprio, fases consolidadas (GPT + GoIntelligence) e memória.
        Route::get('c/{uid}', [CasePhasesController::class, 'byUid'])->where('uid', 'cs_[0-9a-z]{26}')->name('cases.uid');
        Route::get('casos/{case}/fases', [CasePhasesController::class, 'index'])->whereNumber('case')->name('cases.phases');
        Route::get('casos/{case}/fases/nova', [CasePhasesController::class, 'create'])->whereNumber('case')->name('cases.phases.create');
        Route::post('casos/{case}/fases', [CasePhasesController::class, 'store'])->whereNumber('case')->middleware('throttle:10,1')->name('cases.phases.store');
        Route::get('casos/{case}/fases/{number}', [CasePhasesController::class, 'show'])->whereNumber('case')->whereNumber('number')->name('cases.phases.show');
        Route::get('casos/{case}/fases/{number}/estado', [CasePhasesController::class, 'status'])->whereNumber('case')->whereNumber('number')->name('cases.phases.status');
        Route::post('casos/{case}/fases/{number}/refazer', [CasePhasesController::class, 'regenerate'])->whereNumber('case')->whereNumber('number')->middleware('throttle:10,1')->name('cases.phases.regenerate');
        Route::post('casos/{case}/fases/{number}/buscar', [CasePhasesController::class, 'retryEvidence'])->whereNumber('case')->whereNumber('number')->middleware('throttle:10,1')->name('cases.phases.retry');
        Route::post('casos/{case}/fases/{number}/selar', [CasePhasesController::class, 'seal'])->whereNumber('case')->whereNumber('number')->name('cases.phases.seal');
        Route::post('casos/{case}/fases/{number}/descartar', [CasePhasesController::class, 'discard'])->whereNumber('case')->whereNumber('number')->name('cases.phases.discard');

        // Experimento, fase 3: DICOM e visualizador com marcações versionadas.
        Route::get('casos/{case}/exames/{exam}/visualizar', [\App\Http\Controllers\GoVision\ExamViewerController::class, 'show'])->whereNumber('case')->whereNumber('exam')->name('cases.viewer');
        Route::get('arquivos/exames/{exam}/dicom', [\App\Http\Controllers\GoVision\ExamViewerController::class, 'source'])->whereNumber('exam')->name('files.dicom');
        Route::get('arquivos/exames/{exam}/marcas', [\App\Http\Controllers\GoVision\ExamViewerController::class, 'marks'])->whereNumber('exam')->name('exams.marks');
        Route::post('arquivos/exames/{exam}/marcas', [\App\Http\Controllers\GoVision\ExamViewerController::class, 'saveMarks'])->whereNumber('exam')->middleware('throttle:60,1')->name('exams.marks.save');

        // Experimento, fase 4: volumes 3D e tarefas no 3D Slicer.
        Route::get('casos/{case}/3d', [\App\Http\Controllers\GoVision\VolumesController::class, 'index'])->whereNumber('case')->name('cases.volumes');
        Route::get('casos/{case}/3d/estado', [\App\Http\Controllers\GoVision\VolumesController::class, 'status'])->whereNumber('case')->name('cases.volumes.status');
        Route::post('casos/{case}/volumes', [\App\Http\Controllers\GoVision\VolumesController::class, 'store'])->whereNumber('case')->middleware('throttle:10,1')->name('cases.volumes.store');
        Route::post('volumes/{volume}/superficie', [\App\Http\Controllers\GoVision\VolumesController::class, 'surface'])->whereNumber('volume')->middleware('throttle:10,1')->name('volumes.surface');
        Route::get('arquivos/volumes/{volume}/previa', [\App\Http\Controllers\GoVision\VolumesController::class, 'preview'])->whereNumber('volume')->name('files.volume.preview');
        Route::get('arquivos/slicer/{job}/{name}', [\App\Http\Controllers\GoVision\VolumesController::class, 'jobFile'])->whereNumber('job')->where('name', '[a-z.]{5,20}')->name('files.slicer');

        // Studio do caso e cefalometria.
        Route::get('casos/{case}/studio', [\App\Http\Controllers\GoVision\StudioController::class, 'show'])->whereNumber('case')->name('cases.studio');
        Route::get('casos/{case}/studio/estado', [\App\Http\Controllers\GoVision\StudioController::class, 'status'])->whereNumber('case')->name('cases.studio.status');
        Route::get('casos/{case}/exames/{exam}/cefalometria', [\App\Http\Controllers\GoVision\CephController::class, 'show'])->whereNumber('case')->whereNumber('exam')->name('cases.ceph');
        Route::get('arquivos/exames/{exam}/cefalometria', [\App\Http\Controllers\GoVision\CephController::class, 'data'])->whereNumber('exam')->name('exams.ceph');
        Route::post('arquivos/exames/{exam}/cefalometria', [\App\Http\Controllers\GoVision\CephController::class, 'save'])->whereNumber('exam')->middleware('throttle:60,1')->name('exams.ceph.save');

        Route::get('arquivos/exames/{exam}/original', [FileController::class, 'original'])->whereNumber('exam')->name('files.original');
        Route::get('arquivos/analises/{analysis}/anotada', [FileController::class, 'annotated'])->whereNumber('analysis')->name('files.annotated');
        Route::get('arquivos/analises/{analysis}/figuras/{figure}', [FileController::class, 'figure'])->whereNumber('analysis')->where('figure', '[a-f0-9]{64}')->name('files.figure');
    });
});
