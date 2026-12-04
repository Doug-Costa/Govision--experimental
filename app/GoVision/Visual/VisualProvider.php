<?php

namespace App\GoVision\Visual;

interface VisualProvider
{
    /**
     * Recebe somente a cópia de trabalho (sem metadados) e as observações já
     * revisadas. Devolve o JSON decodificado, ainda não validado.
     *
     * @throws ProviderFailure timeout, recusa, resposta incompleta ou JSON ilegível
     */
    public function analyze(string $imageBytes, string $mime, string $notes): array;

    /** Identificação para proveniência (sem segredos). */
    public function describe(): array;
}
