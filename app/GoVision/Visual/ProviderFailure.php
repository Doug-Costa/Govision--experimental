<?php

namespace App\GoVision\Visual;

// Falha de transporte/provedor. Nunca significa "imagem inválida" (§3).
// $reason é interno (timeout|refusal|incomplete|decode|http|config) e não vai para a tela.
final class ProviderFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $errorCode = 'ANALYSIS_UNAVAILABLE')
    {
        parent::__construct($reason);
    }
}
