<?php

namespace App\Http\Controllers\GoVision;

use App\GoVision\Phase\CaseMemory;
use App\GoVision\Phase\PhaseConflict;
use App\GoVision\Phase\PhaseInputs;
use App\GoVision\Phase\PhaseService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GoVision\Concerns\OwnsRecords;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CaseNoteRevision;
use App\Models\GoVision\CasePhase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

// Fases do caso: consolidação integrada, revisão e selamento; memória e histórico.
class CasePhasesController extends Controller
{
    use OwnsRecords;

    // GET /c/{uid}: endereço estável do caso pelo hash próprio (o acesso continua conferido pelo dono).
    public function byUid(Request $request, string $uid)
    {
        $c = CaseFile::where('owner_id', $this->viewer($request)->id)->where('uid', $uid)->firstOrFail();

        return redirect()->route('gv.cases.phases', $c);
    }

    public function index(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case)->load('patient');
        $phases = $c->phases()->get();
        $memory = $c->memory();

        return view('govision.cases.phases.index', [
            'case' => $c, 'phases' => $phases, 'memory' => $memory,
            'open' => $phases->first(fn (CasePhase $p) => ! $p->sealed()),
            'byTooth' => self::byTooth($memory),
        ]);
    }

    public function create(Request $request, int $case)
    {
        $c = $this->owned($request, CaseFile::class, $case)->load('patient');
        if ($open = $c->phases()->where('status', '!=', CasePhase::SEALED)->first()) {
            return redirect()->route('gv.cases.phases.show', [$c, $open->number])->with('status', 'Esta fase ainda está aberta. Sele ou descarte antes de abrir outra.');
        }
        $last = $c->lastSealedPhase();
        $usedBefore = collect($last?->inputs['exams'] ?? [])->pluck('id')->all();
        $exams = $c->gallery()->get();
        $notes = CaseNoteRevision::where('case_id', $c->id)->orderByDesc('revision')->get()->groupBy('note_key')->map->first()->values();

        return view('govision.cases.phases.create', [
            'case' => $c, 'exams' => $exams, 'notes' => $notes, 'last' => $last, 'usedBefore' => $usedBefore,
            'number' => (int) $c->phases()->max('number') + 1, 'key' => Str::lower(Str::random(32)),
        ]);
    }

    public function store(Request $request, int $case, PhaseService $service)
    {
        $c = $this->owned($request, CaseFile::class, $case)->load('patient');
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'question' => ['nullable', 'string', 'max:600'],
            'exams' => ['array', 'max:'.PhaseInputs::MAX_EXAMS], 'exams.*' => ['integer'],
            'notes' => ['array', 'max:30'], 'notes.*' => ['string', 'regex:/^[a-z0-9]{32}$/'],
            'idempotency_key' => ['nullable', 'regex:/^[a-z0-9]{32}$/'],
        ], ['exams.max' => 'Escolha no máximo '.PhaseInputs::MAX_EXAMS.' exames por fase.']);
        $examIds = array_map('intval', $data['exams'] ?? []);
        $noteKeys = $data['notes'] ?? [];
        // Seleção só dentro do próprio caso.
        $validExams = $c->exams()->whereIn('id', $examIds)->pluck('id')->all();
        $validNotes = CaseNoteRevision::where('case_id', $c->id)->whereIn('note_key', $noteKeys)->distinct()->pluck('note_key')->all();
        if ($validExams === [] && $validNotes === []) {
            return back()->withErrors(['exams' => 'Escolha ao menos um exame ou uma informação clínica.'])->withInput();
        }
        if ($c->phases()->where('status', '!=', CasePhase::SEALED)->when($data['idempotency_key'] ?? null, fn ($q, $k) => $q->where('idempotency_key', '!=', $k))->exists()) {
            return redirect()->route('gv.cases.phases', $c)->withErrors(['phase' => 'Já existe uma fase aberta neste caso.']);
        }
        [$phase] = $service->create($c, $this->viewer($request), $data['title'], (string) ($data['question'] ?? ''), $validExams, $validNotes, $data['idempotency_key'] ?? null);

        return redirect()->route('gv.cases.phases.show', [$c, $phase->number]);
    }

    public function show(Request $request, int $case, int $number)
    {
        [$c, $phase] = $this->phase($request, $case, $number);
        $proposal = $phase->proposal ?? [];

        return view('govision.cases.phases.show', [
            'case' => $c->load('patient'), 'phase' => $phase, 'proposal' => $proposal,
            'stale' => $phase->status === CasePhase::READY && PhaseInputs::stale($phase),
            'memoryMoved' => $phase->status === CasePhase::READY && $c->lastSealedPhase()?->id !== $phase->previous_phase_id,
            'memoryBefore' => collect($phase->memory_before['problems'] ?? [])->keyBy('key'),
            'problemsByKey' => collect($proposal['problems'] ?? [])->keyBy('key')->union(collect($phase->memory_before['problems'] ?? [])->keyBy('key')),
            'evidenceByProblem' => self::evidenceByProblem($phase),
        ]);
    }

    public function status(Request $request, int $case, int $number)
    {
        [, $phase] = $this->phase($request, $case, $number);

        return response()->json(['status' => $phase->status, 'label' => $phase->statusLabel(), 'busy' => $phase->busy()]);
    }

    public function regenerate(Request $request, int $case, int $number, PhaseService $service)
    {
        [$c, $phase] = $this->phase($request, $case, $number);
        $ok = $service->regenerate($phase);

        return redirect()->route('gv.cases.phases.show', [$c, $phase->number])
            ->with('status', $ok ? 'Consolidação refeita com o conteúdo atual dos exames e informações escolhidos.' : 'Esta fase não pode ser refeita agora.');
    }

    public function retryEvidence(Request $request, int $case, int $number, PhaseService $service)
    {
        [$c, $phase] = $this->phase($request, $case, $number);
        $service->retryEvidence($phase);

        return redirect()->route('gv.cases.phases.show', [$c, $phase->number]);
    }

    public function seal(Request $request, int $case, int $number, PhaseService $service)
    {
        [$c, $phase] = $this->phase($request, $case, $number);
        $data = $request->validate([
            'input_hash' => ['required', 'string', 'size:64'],
            'problems' => ['array'], 'problems.*' => ['string', 'max:48'],
            'plan' => ['array'], 'plan.*' => ['string', 'max:48'],
        ]);
        try {
            $service->seal($phase, $this->viewer($request), $data['problems'] ?? [], $data['plan'] ?? [], $data['input_hash']);
        } catch (PhaseConflict $e) {
            return redirect()->route('gv.cases.phases.show', [$c, $phase->number])->withErrors(['phase' => $e->message()]);
        }

        return redirect()->route('gv.cases.phases', $c)->with('status', 'Fase '.$phase->number.' selada. A memória do caso foi atualizada; as fases anteriores continuam preservadas.');
    }

    public function discard(Request $request, int $case, int $number)
    {
        [$c, $phase] = $this->phase($request, $case, $number);
        abort_if($phase->sealed() || $phase->busy(), 409);
        $phase->delete();
        $c->log('phase_discarded', ['phase' => $number]);

        return redirect()->route('gv.cases.phases', $c)->with('status', 'Rascunho da fase '.$number.' descartado.');
    }

    /** @return array{0: CaseFile, 1: CasePhase} */
    private function phase(Request $request, int $case, int $number): array
    {
        $c = $this->owned($request, CaseFile::class, $case);

        return [$c, CasePhase::where('owner_id', $c->owner_id)->where('case_id', $c->id)->where('number', $number)->firstOrFail()];
    }

    // Odontograma vivo: problemas e itens de plano agrupados por dente FDI.
    public static function byTooth(array $memory): array
    {
        $out = [];
        foreach ($memory['problems'] ?? [] as $p) {
            foreach ($p['teeth'] as $t) {
                $out[$t]['problems'][] = $p;
            }
        }
        foreach ($memory['plan'] ?? [] as $i) {
            foreach ($i['teeth'] as $t) {
                $out[$t]['plan'][] = $i;
            }
        }

        return $out;
    }

    private static function evidenceByProblem(CasePhase $phase): array
    {
        $ev = $phase->evidence;
        if (! $ev) {
            return [];
        }
        $map = $ev['problem_map'] ?? [];
        $out = [];
        foreach ($ev['items'] as $item) {
            foreach ($item['finding_ids'] ?? [] as $id) {
                if (isset($map[$id])) {
                    $out[$map[$id]][] = $item;
                }
            }
        }

        return $out;
    }
}
