<?php

namespace App\Jobs\GoVision;

use App\GoVision\Phase\PhaseService;
use App\Models\GoVision\CasePhase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// Fase do caso, etapa "consolidation". Uma tentativa: se o worker cair ou estourar o prazo,
// a fase fica "interrompida" (retomável pela tela) em vez de presa em andamento.
class ConsolidatePhase implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 200;

    public function __construct(public int $phaseId) {}

    public function handle(PhaseService $service): void
    {
        $service->consolidate($this->phaseId);
    }

    public function failed(?\Throwable $e): void
    {
        $phase = CasePhase::find($this->phaseId);
        if ($phase && $phase->status === CasePhase::CONSOLIDATING) {
            $prov = $phase->provenance ?? [];
            $prov['failures'][] = ['stage' => 'consolidation', 'reason' => 'job_failed', 'at' => now()->toIso8601String()];
            $phase->update(['status' => CasePhase::FAILED, 'failed_stage' => 'consolidation', 'provenance' => $prov]);
        }
    }
}
