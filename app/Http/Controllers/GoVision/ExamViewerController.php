<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Fdi;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\Exam;
use App\Models\GoVision\ExamMark;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Experimento, fase 3: visualizador do exame (DICOM ou imagem) com marcações versionadas.
// Marcas ficam em coordenadas de pixel da imagem; medidas em mm são calculadas aqui no
// servidor a partir do espaçamento declarado no DICOM e sempre rotuladas como não verificadas.
class ExamViewerController extends Controller
{
    use OwnsRecords;

    public const TYPES = ['length', 'angle', 'arrow', 'ellipse', 'point'];

    public const POINTS = ['length' => 2, 'angle' => 3, 'arrow' => 2, 'ellipse' => 4, 'point' => 1];

    public const MAX_MARKS = 200;

    public function show(Request $request, int $case, int $exam)
    {
        $c = $this->owned($request, CaseFile::class, $case);
        $e = Exam::where('owner_id', $c->owner_id)->where('case_id', $c->id)->findOrFail($exam);
        $current = $e->marks()->first();

        return view('govision.cases.viewer', [
            'case' => $c->load('patient'), 'exam' => $e, 'current' => $current,
            'versions' => $e->marks()->get(['id', 'version', 'count', 'author_name', 'created_at']),
        ]);
    }

    // Original DICOM, só para o visualizador do dono.
    public function source(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        abort_unless($e->isDicom(), 404);
        $disk = Storage::disk(config('govision.disk'));
        abort_unless($disk->exists($e->dicomPath()), 404);

        return response($disk->get($e->dicomPath()), 200, [
            'Content-Type' => 'application/dicom',
            'Content-Disposition' => 'inline; filename="exame-'.$e->id.'.dcm"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function marks(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        $v = $request->filled('v') ? (int) $request->query('v') : null;
        $m = $v ? $e->marks()->where('version', $v)->first() : $e->marks()->first();
        abort_if($v && ! $m, 404);

        return response()->json($this->payload($e, $m));
    }

    public function saveMarks(Request $request, int $exam)
    {
        $e = $this->owned($request, Exam::class, $exam);
        $expected = (int) $request->input('expected_version', -1);
        [$marks, $error] = $this->normalize($e, $request->input('marks'));
        if ($error) {
            return response()->json(['error' => $error], 422);
        }
        $viewer = $this->viewer($request);
        try {
            $saved = DB::transaction(function () use ($e, $expected, $marks, $viewer) {
                $latest = (int) ExamMark::where('exam_id', $e->id)->lockForUpdate()->max('version');
                if ($latest !== $expected) {
                    return null;
                }
                $m = ExamMark::create(['owner_id' => $e->owner_id, 'exam_id' => $e->id, 'version' => $latest + 1, 'payload' => $marks,
                    'count' => count($marks), 'author_name' => mb_substr($viewer->name, 0, 120), 'author_id' => $viewer->id]);
                // Histórico: só contagem e versão, nunca rótulos livres.
                $e->caseFile->log('exam_marks_saved', ['exam_id' => $e->id, 'version' => $m->version, 'count' => count($marks)]);

                return $m;
            });
        } catch (UniqueConstraintViolationException) {
            $saved = null;
        }
        if (! $saved) {
            return response()->json(['error' => 'As marcações foram alteradas em outra janela. Recarregue para ver a versão atual.',
                'current_version' => (int) $e->marks()->max('version')], 409);
        }

        return response()->json($this->payload($e, $saved), 201);
    }

    private function payload(Exam $e, ?ExamMark $m): array
    {
        return [
            'exam_id' => $e->id, 'version' => $m?->version ?? 0, 'marks' => $m?->payload ?? [],
            'author' => $m?->author_name, 'saved_at' => $m?->created_at?->toIso8601String(),
            'image' => ['width' => $e->width, 'height' => $e->height], 'spacing' => $e->spacing(),
            'calibration' => $e->spacing() ? 'declared_unverified' : 'none',
        ];
    }

    /** @return array{0: array, 1: ?string} */
    private function normalize(Exam $e, mixed $in): array
    {
        if (! is_array($in)) {
            return [[], 'Marcações em formato inválido.'];
        }
        if (count($in) > self::MAX_MARKS) {
            return [[], 'Envie no máximo '.self::MAX_MARKS.' marcações.'];
        }
        [$w, $h] = [(int) $e->width, (int) $e->height];
        $sp = $e->spacing();
        $out = [];
        foreach (array_values($in) as $i => $m) {
            $type = is_array($m) ? ($m['type'] ?? '') : '';
            if (! in_array($type, self::TYPES, true)) {
                return [[], 'Marcação '.($i + 1).': tipo inválido.'];
            }
            $pts = is_array($m['points'] ?? null) ? array_values($m['points']) : [];
            if (count($pts) !== self::POINTS[$type]) {
                return [[], 'Marcação '.($i + 1).': número de pontos inválido.'];
            }
            $clean = [];
            foreach ($pts as $p) {
                $x = is_array($p) ? ($p[0] ?? null) : null;
                $y = is_array($p) ? ($p[1] ?? null) : null;
                if (! is_numeric($x) || ! is_numeric($y) || $x < 0 || $y < 0 || $x > $w || $y > $h) {
                    return [[], 'Marcação '.($i + 1).': ponto fora da imagem.'];
                }
                $clean[] = [round((float) $x, 2), round((float) $y, 2)];
            }
            // Medida/seta sem comprimento (clique sem arrastar) não é marcação.
            if (in_array($type, ['length', 'arrow'], true) && abs($clean[0][0] - $clean[1][0]) + abs($clean[0][1] - $clean[1][1]) < 1) {
                return [[], 'Marcação '.($i + 1).': '.($type === 'length' ? 'medida' : 'seta').' sem comprimento. Remova-a ou desenhe de novo.'];
            }
            $label = mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', is_string($m['label'] ?? null) ? $m['label'] : '') ?? ''), 0, 120);
            $tooth = Fdi::normalize($m['tooth'] ?? null);
            $out[] = ['type' => $type, 'points' => $clean, 'label' => $label, 'tooth' => $tooth ?: null,
                'measure' => self::measure($type, $clean, $sp)];
        }

        return [$out, null];
    }

    // [linha, coluna] mm/pixel: x usa a coluna, y usa a linha.
    public static function measure(string $type, array $p, ?array $sp): ?array
    {
        if ($type === 'length') {
            $dx = $p[1][0] - $p[0][0];
            $dy = $p[1][1] - $p[0][1];
            $px = sqrt($dx * $dx + $dy * $dy);

            return ['px' => round($px, 1), 'mm' => $sp ? round(sqrt(($dx * $sp[1]) ** 2 + ($dy * $sp[0]) ** 2), 2) : null];
        }
        if ($type === 'angle') {
            $f = fn ($a) => [$a[0] * ($sp[1] ?? 1), $a[1] * ($sp[0] ?? 1)];
            [$a, $b, $c] = [$f($p[0]), $f($p[1]), $f($p[2])];
            $v1 = [$a[0] - $b[0], $a[1] - $b[1]];
            $v2 = [$c[0] - $b[0], $c[1] - $b[1]];
            $n = sqrt($v1[0] ** 2 + $v1[1] ** 2) * sqrt($v2[0] ** 2 + $v2[1] ** 2);

            return ['deg' => $n > 0 ? round(rad2deg(acos(max(-1, min(1, ($v1[0] * $v2[0] + $v1[1] * $v2[1]) / $n)))), 1) : null];
        }

        return null;
    }
}
