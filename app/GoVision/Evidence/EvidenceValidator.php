<?php

namespace App\GoVision\Evidence;

// §5: valida o envelope do conector. Toda referência citada precisa existir
// no retorno; toda figura precisa apontar para uma referência; achados
// citados precisam existir na análise. Itens inválidos invalidam o retorno.
final class EvidenceValidator
{
    public const STATUSES = ['ok', 'partial', 'no_relevant_sources', 'unavailable'];
    public const SECTIONS = ['evidence', 'complementary_evaluation', 'treatment_context'];

    /** @throws EvidenceUnavailable */
    public function validate(array $r, array $findingIds): array
    {
        $ok = ($r['schema_version'] ?? null) === '1'
            && in_array($r['status'] ?? null, self::STATUSES, true)
            && is_string($r['summary'] ?? null)
            && is_array($r['items'] ?? null) && is_array($r['references'] ?? null)
            && is_array($r['figures'] ?? null) && is_array($r['limitations'] ?? null);
        if (! $ok) {
            throw new EvidenceUnavailable('envelope');
        }
        $refIds = [];
        foreach ($r['references'] as $ref) {
            foreach (['id', 'catalog_id', 'kind', 'title', 'access_url'] as $k) {
                if (! is_string($ref[$k] ?? null) || $ref[$k] === '') {
                    throw new EvidenceUnavailable('reference');
                }
            }
            // URLs só pelo leitor autorizado do próprio DentalGO (caminho relativo).
            if (! str_starts_with($ref['access_url'], '/')) {
                throw new EvidenceUnavailable('reference.url');
            }
            $refIds[$ref['id']] = true;
        }
        foreach ($r['items'] as $item) {
            if (! in_array($item['section'] ?? null, self::SECTIONS, true) || ! is_string($item['text'] ?? null)) {
                throw new EvidenceUnavailable('item');
            }
            foreach ($item['reference_ids'] ?? [] as $rid) {
                if (! isset($refIds[$rid])) {
                    throw new EvidenceUnavailable('item.reference');
                }
            }
            foreach ($item['finding_ids'] ?? [] as $fid) {
                if (! in_array($fid, $findingIds, true)) {
                    throw new EvidenceUnavailable('item.finding');
                }
            }
        }
        foreach ($r['figures'] as $fig) {
            if (! isset($refIds[$fig['reference_id'] ?? ''])) {
                throw new EvidenceUnavailable('figure');
            }
        }

        return $r;
    }
}
