<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\AnalysisPipeline;
use App\GoVision\Fdi;
use App\GoVision\Messages;
use App\GoVision\Review;
use App\GoVision\ReviewConflict;
use App\GoVision\Visual\VisualContract;
use App\GoVision\Visual\VisualResultValidator;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\AnalysisRun;
use Illuminate\Http\Request;

class AnalysisController extends Controller
{
    use OwnsRecords;

    private const STAGES = [
        AnalysisRun::QUEUED => 1, AnalysisRun::VISUAL => 2, AnalysisRun::ANNOTATION => 3,
        AnalysisRun::EVIDENCE => 3, AnalysisRun::READY => 4,
    ];

    // Estado para a animação: só estágio do servidor e mensagem da tabela (§1.4, §3).
    public function show(Request $request, int $analysis, AnalysisPipeline $pipeline)
    {
        $run = $pipeline->reconcile($this->owned($request, AnalysisRun::class, $analysis));
        $case = $run->exam->caseFile;

        return response()->json([
            'id' => $run->id,
            'status' => $run->status,
            'stage' => self::STAGES[$run->status] ?? null,
            'terminal' => $run->isTerminal(),
            'notice' => $run->code ? Messages::for($run->code) : null,
            'next_url' => match ($run->status) {
                AnalysisRun::READY => route('gv.cases.show', $case),
                AnalysisRun::REJECTED, AnalysisRun::RETRYABLE => route('gv.cases.upload', $case),
                default => null,
            },
        ]);
    }

    public function retry(Request $request, int $analysis, AnalysisPipeline $pipeline)
    {
        $run = $this->owned($request, AnalysisRun::class, $analysis);
        $ok = $pipeline->retry($run, $request->boolean('refresh'));
        if ($request->expectsJson()) {
            return response()->json(['retried' => $ok], $ok ? 202 : 409);
        }
        $case = $run->exam->caseFile;

        return $ok && $run->fresh()->status !== AnalysisRun::READY
            ? redirect()->route('gv.cases.processing', $case)
            : redirect()->route('gv.cases.show', $case);
    }

    // Aceitar o achado (mantém a posição sugerida) ou reposicioná-lo (x, y).
    public function reviewFinding(Request $request, int $analysis, string $finding)
    {
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'x' => ['nullable', 'numeric', 'between:0,1'], 'y' => ['nullable', 'numeric', 'between:0,1'],
            'lx' => ['nullable', 'numeric', 'between:0,1'], 'ly' => ['nullable', 'numeric', 'between:0,1'],
            'category' => ['nullable', 'in:'.implode(',', VisualContract::CATEGORIES)],
        ]);

        return $this->apply($request, $analysis, (int) $data['version'], function (array &$visual, array &$annotations, AnalysisRun $run) use ($finding, $data) {
            $idx = self::index($visual, $finding);
            $state = $visual['findings'][$idx]['review_status'] ?? null;
            // Trocar a categoria é uma correção; corrigido/incluído continua assim.
            if (! empty($data['category']) && $data['category'] !== ($visual['findings'][$idx]['category'] ?? 'other')) {
                $visual['findings'][$idx]['category'] = $data['category'];
                $state = $state === 'added' ? 'added' : 'corrected';
            }
            $visual['findings'][$idx]['review_status'] = in_array($state, ['corrected', 'added'], true) ? $state : 'accepted';
            $f = $visual['findings'][$idx];
            $existing = collect($annotations)->firstWhere('finding_id', $finding);
            $annotations = array_values(array_filter($annotations, fn ($a) => $a['finding_id'] !== $finding));
            if (isset($data['x'], $data['y'])) {
                $label = isset($data['lx'], $data['ly']) ? [(float) $data['lx'], (float) $data['ly']] : null;
                $annotations[] = self::mark($run, $f, (float) $data['x'], (float) $data['y'], $label);
            } elseif ($existing) {
                $annotations[] = ['review_status' => 'reviewed'] + $existing;
            }

            return ['finding_reviewed', ['finding' => $finding, 'placed' => isset($data['x'])]];
        });
    }

    // Corrigir dente, categoria e texto do achado (G05).
    public function editFinding(Request $request, int $analysis, string $finding)
    {
        $data = $this->findingData($request);

        return $this->apply($request, $analysis, (int) $data['version'], function (array &$visual, array &$annotations) use ($finding, $data) {
            $idx = self::index($visual, $finding);
            $visual['findings'][$idx] = self::fill($visual['findings'][$idx], $data);
            $visual['findings'][$idx]['review_status'] = 'corrected';
            $f = $visual['findings'][$idx];
            foreach ($annotations as $k => $a) {
                if ($a['finding_id'] === $finding) {
                    $annotations[$k]['label'] = self::labelOf($f);
                    $annotations[$k]['category'] = $f['category'];
                }
            }

            return ['finding_corrected', ['finding' => $finding]];
        });
    }

    // Rejeitar a hipótese: sai das marcações e do plano; o motivo fica registrado.
    public function rejectFinding(Request $request, int $analysis, string $finding)
    {
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['nullable', 'string', 'max:300']]);

        return $this->apply($request, $analysis, (int) $data['version'], function (array &$visual, array &$annotations) use ($finding, $data) {
            $idx = self::index($visual, $finding);
            $visual['findings'][$idx]['review_status'] = 'rejected';
            $visual['findings'][$idx]['review_note'] = trim((string) ($data['reason'] ?? ''));
            $annotations = array_values(array_filter($annotations, fn ($a) => $a['finding_id'] !== $finding));

            return ['finding_rejected', ['finding' => $finding]];
        });
    }

    // Incluir um achado que a IA não apontou.
    public function addFinding(Request $request, int $analysis)
    {
        $data = $this->findingData($request);

        return $this->apply($request, $analysis, (int) $data['version'], function (array &$visual, array &$annotations) use ($data) {
            $n = 1;
            $ids = array_column($visual['findings'], 'id');
            while (in_array('r'.$n, $ids, true)) {
                $n++;
            }
            $f = self::fill([
                'id' => 'r'.$n, 'region' => '', 'review_question' => '', 'certainty' => 'descriptive', 'marker' => null, 'source' => 'reviewer',
            ], $data);
            $f['review_status'] = 'added';
            $visual['findings'][] = $f;

            return ['finding_added', ['finding' => $f['id']]];
        });
    }

    private function findingData(Request $request): array
    {
        return $request->validate([
            'version' => ['required', 'integer'],
            'label' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:600'],
            'category' => ['required', 'in:'.implode(',', VisualContract::CATEGORIES)],
            'fdi' => ['nullable', 'string', 'max:2', function ($attr, $value, $fail) {
                if ($value !== null && $value !== '' && ! Fdi::valid($value)) {
                    $fail('Número FDI inválido (permanentes 11–48, decíduos 51–85).');
                }
            }],
            'teeth' => ['nullable', 'string', 'max:24'],
        ]);
    }

    private static function fill(array $f, array $data): array
    {
        $f['label'] = trim($data['label']);
        $f['description'] = trim((string) ($data['description'] ?? ''));
        $f['category'] = $data['category'];
        $f['fdi'] = Fdi::normalize($data['fdi'] ?? null);
        $f['teeth'] = VisualResultValidator::teeth($data['teeth'] ?? '', $f['fdi']);

        return $f;
    }

    private static function index(array $visual, string $finding): int
    {
        $idx = array_search($finding, array_column($visual['findings'], 'id'), true);
        abort_if($idx === false, 404);

        return $idx;
    }

    private static function labelOf(array $f): string
    {
        return ($f['teeth'] ?? '') !== '' ? $f['teeth'] : ($f['fdi'] ?? $f['id']);
    }

    private static function mark(AnalysisRun $run, array $f, float $x, float $y, ?array $label = null): array
    {
        $exam = $run->exam;
        $coords = ['x' => round($x, 4), 'y' => round($y, 4), 'r' => 0.035];
        if ($label) {
            // Posição do rótulo escolhida pelo revisor (a seta liga rótulo e ponto).
            $coords += ['lx' => round($label[0], 4), 'ly' => round($label[1], 4)];
        }

        return [
            'finding_id' => $f['id'], 'image_revision_id' => 'exam-'.$exam->id.'-original',
            'base_width' => $exam->width, 'base_height' => $exam->height, 'shape' => 'circle',
            'coords' => $coords,
            'color' => '#ffffff', 'label' => self::labelOf($f), 'category' => $f['category'] ?? 'other',
            'review_status' => 'reviewed', 'source' => 'reviewer',
        ];
    }

    // Executa a alteração com CAS; conflito vira 409 (JSON) ou aviso na página.
    private function apply(Request $request, int $analysis, int $version, callable $change)
    {
        $run = $this->owned($request, AnalysisRun::class, $analysis);
        $event = null;
        try {
            $run = Review::mutate($run, $version, function (array &$visual, array &$annotations) use ($change, $run, &$event) {
                $event = $change($visual, $annotations, $run);
            });
        } catch (ReviewConflict $e) {
            return $request->expectsJson()
                ? response()->json(['code' => $e->reason, 'message' => $e->message()], 409)
                : redirect()->route('gv.cases.show', $run->exam->case_id)->withErrors(['review' => $e->message()]);
        }
        [$name, $info] = $event;
        $run->exam->caseFile->log($name, ['analysis_id' => $run->id] + $info);
        // Caminho relativo: funciona com e sem "www" e atrás do proxy.
        $to = route('gv.cases.show', $run->exam->case_id, absolute: false).(isset($info['finding']) ? '#achado-'.$info['finding'] : '');

        return $request->expectsJson()
            ? response()->json(['ok' => true, 'version' => $run->review_version, 'next_url' => $to])
            : redirect()->to($to);
    }
}
