<?php

namespace App\GoVision\Phase;

// Falha recuperável da consolidação. O código é técnico e sanitizado (sem conteúdo clínico).
final class PhaseFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
