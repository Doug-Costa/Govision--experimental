<?php

namespace App\Jobs\GoVision;

use App\GoVision\AnalysisPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class RunEvidenceSearch implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 280; // HTTP do acervo: 240 s

    public function __construct(public int $runId) {}

    public function handle(AnalysisPipeline $pipeline): void
    {
        $pipeline->runEvidence($this->runId);
    }
}
