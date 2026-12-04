<?php

namespace App\GoVision\Phase;

final class PhaseConflict extends \RuntimeException
{
    // not_ready | sealed | version | memory_moved | stale
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function message(): string
    {
        return match ($this->reason) {
            'sealed' => 'Esta fase já está selada. Para continuar o caso, abra uma nova fase.',
            'version' => 'A fase foi refeita em outra aba. Atualize a página e confira a proposta atual antes de selar.',
            'memory_moved' => 'Outra fase foi selada depois que esta começou. Refaça a consolidação para partir da memória atual.',
            'stale' => 'Exames, achados ou informações escolhidos mudaram depois da consolidação. Refaça a consolidação antes de selar.',
            default => 'A fase ainda não está pronta para revisão.',
        };
    }
}
