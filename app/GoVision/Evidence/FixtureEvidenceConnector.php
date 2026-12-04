<?php

namespace App\GoVision\Evidence;

// Fase 1: o GoIntelligence atual não expõe busca estruturada (só chat/SSE).
// Esta fixture devolve o envelope do contrato §5 SEM referências inventadas:
// explica a limitação da panorâmica e marca que as fontes reais chegam com o V6.
final class FixtureEvidenceConnector implements EvidenceConnector
{
    public function search(array $request, int $ownerId): array
    {
        $topics = $request['topics'] ?? [];
        if (collect($topics)->contains(fn ($t) => str_contains($t['query'] ?? '', '[fake:evidence_down]'))) {
            throw new EvidenceUnavailable('fixture');
        }
        if ($topics === []) {
            return ['schema_version' => '1', 'status' => 'no_relevant_sources', 'summary' => '', 'items' => [], 'references' => [], 'figures' => [], 'limitations' => ['A busca não localizou fonte pertinente.']];
        }
        $ids = array_values(array_unique(array_merge(...array_map(fn ($t) => $t['finding_ids'] ?? [], $topics))));

        return [
            'schema_version' => '1',
            'status' => 'partial',
            'summary' => 'Consulta de exemplo no acervo. As fontes reais aparecem aqui quando a integração recuperar as publicações.',
            'items' => [[
                'finding_ids' => $ids,
                'section' => 'complementary_evaluation',
                'title' => 'Avaliação complementar sugerida para conferência',
                'text' => 'A panorâmica limita a avaliação coronária e proximal. Considerar exame clínico e, se indicado pelo profissional, radiografia interproximal ou periapical da região.',
                'reference_ids' => [],
            ]],
            'references' => [],
            'figures' => [],
            'limitations' => ['Demonstrador: conteúdo de exemplo, sem referências do acervo nesta versão.'],
        ];
    }

    public function describe(): array
    {
        return ['driver' => 'fixture', 'schema' => 'go_vision_evidence_v1'];
    }
}
