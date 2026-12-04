<?php

namespace App\GoVision\Evidence;

interface EvidenceConnector
{
    /**
     * Busca textual no acervo autorizado (§5). Recebe só dados estruturados sem
     * identificadores: analysis_ref opaco, modalidade, limitações e tópicos.
     * Nunca recebe a imagem.
     *
     * @throws EvidenceUnavailable
     */
    public function search(array $request, int $ownerId): array;

    public function describe(): array;
}
