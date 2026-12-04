<?php

namespace App\Jobs\GoVision;

use App\GoVision\AnalysisPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

// O job carrega só o ID da execução: repetir não duplica artefatos (§2).
class RunVisualAnalysis implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 200; // HTTP do provedor: 150 s

    public function __construct(public int $runId) {}

    public function handle(AnalysisPipeline $pipeline): void
    {
        $pipeline->runVisual($this->runId);
    }
}
