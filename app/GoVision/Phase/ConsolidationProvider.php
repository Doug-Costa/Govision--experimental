<?php

namespace App\GoVision\Phase;

interface ConsolidationProvider
{
    /**
     * @param  array  $inputs  entradas da fase (PhaseInputs::collect)
     * @param  array  $memory  memória selada anterior (CaseMemory)
     * @param  array<int, array{bytes: string, mime: string}>  $images  cópias de trabalho por id de exame
     */
    public function consolidate(array $inputs, array $memory, array $images): array;

    public function describe(): array;
}
