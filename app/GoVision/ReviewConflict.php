<?php

namespace App\GoVision;

final class ReviewConflict extends \RuntimeException
{
    // not_ready | sealed | version | pending
    public function __construct(public readonly string $reason, public readonly int $count = 0)
    {
        parent::__construct($reason);
    }

    public function message(): string
    {
        return match ($this->reason) {
            'sealed' => 'A revisão deste caso está concluída. Reabra a revisão para alterar.',
            'version' => 'O caso foi alterado em outra aba ou por outra pessoa. Atualize a página e confira antes de continuar.',
            'pending' => $this->count === 1 ? 'Falta decidir 1 achado (aceitar, corrigir ou rejeitar) antes de concluir.' : 'Faltam '.$this->count.' achados por decidir (aceitar, corrigir ou rejeitar) antes de concluir.',
            default => 'A análise ainda não está pronta para revisão.',
        };
    }
}
