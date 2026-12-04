<?php

namespace App\GoVision\Phase;

use App\GoVision\Auth\Viewer;
use App\GoVision\Evidence\EvidenceConnector;
use App\GoVision\Evidence\EvidenceUnavailable;
use App\GoVision\Evidence\EvidenceValidator;
use App\GoVision\Upload\WorkingCopy;
use App\Jobs\GoVision\ConsolidatePhase;
use App\Jobs\GoVision\SearchPhaseEvidence;
use App\Models\GoVision\CaseFile;
use App\Models\GoVision\CasePhase;
use App\Models\GoVision\Exam;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Fase do caso: entradas escolhidas → GPT integra (exames, achados revisados,
// notas e memória) → GoIntelligence busca fontes para os problemas → profissional
// revisa e sela. Selar grava a memória nova; fases anteriores nunca são alteradas.
final class PhaseService
{
    public const MAX_IMAGES = 6;

    public function __construct(
        private ConsolidationProvider $provider,
        private ConsolidationValidator $validator,
        private EvidenceConnector $evidence,
        private EvidenceValidator $evidenceValidator,
    ) {}

    /** @return array{0: CasePhase, 1: bool} fase e se foi criada agora */
    public function create(CaseFile $c, Viewer $viewer, string $title, string $question, array $examIds, array $noteKeys, ?string $idempotencyKey): array
    {
        return DB::transaction(function () use ($c, $viewer, $title, $question, $examIds, $noteKeys, $idempotencyKey) {
            if ($idempotencyKey && ($same = CasePhase::where('case_id', $c->id)->where('idempotency_key', $idempotencyKey)->first())) {
                return [$same, false];
            }
            $inputs = PhaseInputs::collect($c, $examIds, $noteKeys, $question);
            $prev = $c->lastSealedPhase();
            $phase = CasePhase::create([
                'owner_id' => $c->owner_id, 'case_id' => $c->id,
                'number' => (int) CasePhase::where('case_id', $c->id)->max('number') + 1,
                'title' => $title, 'status' => CasePhase::CONSOLIDATING, 'question' => $question,
                'inputs' => $inputs, 'input_hash' => PhaseInputs::hash(PhaseInputs::clinical($inputs)),
                'previous_phase_id' => $prev?->id, 'memory_before' => $prev?->memory_after ?? CaseMemory::empty(),
                'idempotency_key' => $idempotencyKey, 'author_name' => $viewer->name, 'author_id' => $viewer->id,
            ]);
            $c->log('phase_created', ['phase' => $phase->number, 'exams' => count($inputs['exams']), 'notes' => count($inputs['notes'])]);
            ConsolidatePhase::dispatch($phase->id)->afterCommit();

            return [$phase, true];
        });
    }

    // Refazer com a mesma seleção: recolhe o conteúdo atual (notas revisadas, achados corrigidos, memória nova).
    public function regenerate(CasePhase $phase): bool
    {
        if ($phase->sealed() || $phase->busy()) {
            return false;
        }
        $c = $phase->caseFile;
        $ok = DB::transaction(function () use ($phase, $c) {
            $locked = CasePhase::lockForUpdate()->find($phase->id);
            if ($locked->sealed() || $locked->busy()) {
                return false;
            }
            $inputs = PhaseInputs::collect($c, array_column($locked->inputs['exams'], 'id'), array_column($locked->inputs['notes'], 'note_key'), $locked->question ?? '');
            $prev = $c->lastSealedPhase();
            $locked->update([
                'status' => CasePhase::CONSOLIDATING, 'failed_stage' => null, 'inputs' => $inputs,
                'input_hash' => PhaseInputs::hash(PhaseInputs::clinical($inputs)), 'previous_phase_id' => $prev?->id,
                'memory_before' => $prev?->memory_after ?? CaseMemory::empty(),
                'proposal' => null, 'evidence' => null, 'evidence_status' => null,
            ]);

            return true;
        });
        if ($ok) {
            $c->log('phase_regenerated', ['phase' => $phase->number]);
            ConsolidatePhase::dispatch($phase->id);
        }

        return $ok;
    }

    public function consolidate(int $phaseId): void
    {
        $lock = Cache::lock('gv-phase-'.$phaseId, 330);
        if (! $lock->get()) {
            return;
        }
        try {
            $phase = CasePhase::with('caseFile.patient')->find($phaseId);
            if (! $phase || $phase->status !== CasePhase::CONSOLIDATING) {
                return;
            }
            $inputs = $phase->inputs;
            $memory = $phase->memory_before ?? CaseMemory::empty();
            $prov = $phase->provenance ?? [];
            try {
                $images = $this->images($phase);
                $proposal = $this->validator->validate($this->provider->consolidate($inputs, $memory, $images), $inputs, $memory);
            } catch (PhaseFailure $e) {
                $prov['failures'][] = ['stage' => 'consolidation', 'reason' => $e->reason, 'at' => now()->toIso8601String()];
                $phase->update(['status' => CasePhase::FAILED, 'failed_stage' => 'consolidation', 'provenance' => $prov]);

                return;
            }
            $prov['consolidation'] = $this->provider->describe() + ['images' => array_keys($images), 'at' => now()->toIso8601String()];
            // Só avança se ninguém refez/descartou a fase durante a chamada ao modelo.
            $ok = DB::transaction(function () use ($phase, $proposal, $prov) {
                $locked = CasePhase::lockForUpdate()->find($phase->id);
                if (! $locked || $locked->status !== CasePhase::CONSOLIDATING || ! hash_equals($locked->input_hash, $phase->input_hash)) {
                    return false;
                }
                $locked->update(['status' => CasePhase::SEARCHING, 'proposal' => $proposal, 'provenance' => $prov]);

                return true;
            });
            if ($ok) {
                SearchPhaseEvidence::dispatch($phase->id);
            }
        } finally {
            $lock->release();
        }
    }

    // GoIntelligence: os problemas ativos da proposta viram a consulta (um item por problema).
    public function searchEvidence(int $phaseId): void
    {
        $lock = Cache::lock('gv-phase-ev-'.$phaseId, 330);
        if (! $lock->get()) {
            return;
        }
        try {
            $phase = CasePhase::find($phaseId);
            if (! $phase || $phase->status !== CasePhase::SEARCHING) {
                return;
            }
            [$request, $map] = self::evidenceRequest($phase);
            $prov = $phase->provenance ?? [];
            if ($map === []) {
                $ev = null;
                $status = 'no_relevant_sources';
            } else {
                try {
                    $ev = $this->evidenceValidator->validate($this->evidence->search($request, $phase->owner_id), array_keys($map));
                    $status = $ev['status'];
                    $ev = self::withoutFigures($ev) + ['problem_map' => $map];
                } catch (EvidenceUnavailable) {
                    $ev = null;
                    $status = 'unavailable';
                }
            }
            $prov['evidence'] = $this->evidence->describe() + ['at' => now()->toIso8601String(), 'problems' => count($map)];
            $phase->update(['status' => CasePhase::READY, 'evidence' => $ev, 'evidence_status' => $status, 'provenance' => $prov]);
        } finally {
            $lock->release();
        }
    }

    public function retryEvidence(CasePhase $phase): bool
    {
        // Busca indisponível ou job interrompido na busca: refaz só a busca, mantendo a consolidação.
        $retryable = fn ($q) => $q->where(fn ($q) => $q->where('status', CasePhase::READY)->where('evidence_status', 'unavailable'))
            ->orWhere(fn ($q) => $q->where('status', CasePhase::FAILED)->where('failed_stage', 'evidence'));
        if (CasePhase::whereKey($phase->id)->where($retryable)->update(['status' => CasePhase::SEARCHING, 'failed_stage' => null]) === 1) {
            SearchPhaseEvidence::dispatch($phase->id);

            return true;
        }

        return false;
    }

    /** @return array{0: array, 1: array<string,string>} requisição e mapa id curto → key do problema */
    public static function evidenceRequest(CasePhase $phase): array
    {
        $proposal = $phase->proposal ?? [];
        $findings = [];
        $topics = [];
        $map = [];
        $n = 0;
        foreach ($proposal['problems'] ?? [] as $p) {
            if ($p['status'] === 'resolved') {
                continue;
            }
            $id = 'p'.(++$n);
            $map[$id] = $p['key'];
            $findings[] = [
                'id' => $id, 'fdi' => $p['teeth'][0] ?? null, 'teeth' => mb_substr(implode(',', $p['teeth']), 0, 24),
                'category' => 'other', 'label' => mb_substr($p['title'], 0, 200),
                'description' => mb_substr(trim($p['description'].' Situação nesta fase: '.$p['status'].'.'), 0, 1200),
                'certainty' => $p['certainty'] === 'professional' ? 'descriptive' : $p['certainty'], 'review_question' => '', 'review_status' => 'reviewed',
            ];
            $topics[] = ['finding_ids' => [$id], 'query' => mb_substr($p['title'].'. '.$p['description'], 0, 400)];
        }

        return [[
            'schema_version' => '1',
            'analysis_ref' => hash_hmac('sha256', 'phase:'.$phase->id, (string) config('app.key')),
            'modality' => 'panoramic',
            'limitations' => array_slice($proposal['limitations'] ?? [], 0, 8),
            'reviewed' => true,
            'summary' => mb_substr((string) ($proposal['summary'] ?? ''), 0, 1200),
            'clinical_question' => mb_substr((string) ($phase->inputs['question'] ?? ''), 0, 600),
            'quality' => '', 'laterality' => '',
            'findings' => $findings,
            'topics' => $topics,
        ], $map];
    }

    // Figuras do acervo ficam para uma etapa seguinte; o marcador sai do texto em vez de virar imagem quebrada.
    private static function withoutFigures(array $ev): array
    {
        foreach ($ev['items'] as $i => $item) {
            $ev['items'][$i]['text'] = preg_replace('/\[\[figura:[^\]]*\]\]/', '', $item['text']);
        }
        $ev['figures'] = [];

        return $ev;
    }

    /** @return array<int, array{bytes: string, mime: string}> */
    private function images(CasePhase $phase): array
    {
        $disk = Storage::disk(config('govision.disk'));
        // Sem achados revisados primeiro: é onde a leitura da imagem acrescenta informação.
        $exams = collect($phase->inputs['exams'])->sortBy(fn ($e) => $e['analysis'] ? 1 : 0)->take(self::MAX_IMAGES);
        $out = [];
        foreach ($exams as $e) {
            $exam = Exam::where('owner_id', $phase->owner_id)->where('case_id', $phase->case_id)->find($e['id']);
            if (! $exam || ! hash_equals($exam->sha256, $e['sha256']) || ! $disk->exists($exam->originalPath())) {
                throw new PhaseFailure('input_missing');
            }
            try {
                $copy = WorkingCopy::make($disk->get($exam->originalPath()));
            } catch (\Throwable) {
                throw new PhaseFailure('input_unreadable');
            }
            $out[$e['id']] = ['bytes' => $copy['bytes'], 'mime' => $copy['mime']];
        }

        return $out;
    }

    /**
     * Sela a fase com os itens mantidos pelo revisor e grava a memória nova.
     *
     * @throws PhaseConflict
     */
    public function seal(CasePhase $phase, Viewer $viewer, array $keepProblems, array $keepPlan, string $expectedHash): CasePhase
    {
        return DB::transaction(function () use ($phase, $viewer, $keepProblems, $keepPlan, $expectedHash) {
            $phase = CasePhase::lockForUpdate()->find($phase->id);
            if ($phase->status !== CasePhase::READY) {
                throw new PhaseConflict($phase->sealed() ? 'sealed' : 'not_ready');
            }
            if (! hash_equals($phase->input_hash, $expectedHash)) {
                throw new PhaseConflict('version');
            }
            // Outra fase selada depois desta começar: a memória de partida ficou velha.
            if ($phase->caseFile->lastSealedPhase()?->id !== $phase->previous_phase_id) {
                throw new PhaseConflict('memory_moved');
            }
            if (PhaseInputs::stale($phase)) {
                throw new PhaseConflict('stale');
            }
            $proposal = $phase->proposal;
            $problemKeys = array_column($proposal['problems'], 'key');
            $planKeys = array_column($proposal['plan_items'], 'key');
            $keepProblems = array_values(array_intersect($problemKeys, $keepProblems));
            $keepPlan = array_values(array_intersect($planKeys, $keepPlan));
            $memory = CaseMemory::apply($phase->memory_before ?? CaseMemory::empty(), $proposal, $phase->number, $keepProblems, $keepPlan, now()->toIso8601String());
            $prov = $phase->provenance ?? [];
            $prov['seal'] = ['kept_problems' => $keepProblems, 'dropped_problems' => array_values(array_diff($problemKeys, $keepProblems)),
                'kept_plan' => $keepPlan, 'dropped_plan' => array_values(array_diff($planKeys, $keepPlan)), 'memory_hash' => PhaseInputs::hash($memory)];
            $phase->update(['status' => CasePhase::SEALED, 'memory_after' => $memory, 'sealed_at' => now(), 'sealed_by_name' => $viewer->name, 'provenance' => $prov]);
            $phase->caseFile->log('phase_sealed', ['phase' => $phase->number, 'reviewer' => $viewer->id, 'problems' => count($keepProblems), 'plan_items' => count($keepPlan)]);

            return $phase;
        });
    }
}
