<?php

namespace App\GoVision\Visual;

// O schema organiza a resposta; aqui ficam as regras condicionais (§4):
// enums, tipos, IDs únicos, tópicos apontando para achados existentes,
// rejeição com listas vazias e summary vazio, e limites de tamanho.
final class VisualResultValidator
{
    private const KEYS = ['schema_version', 'code', 'modality', 'quality', 'laterality', 'summary', 'limitations', 'findings', 'report', 'query_topics'];
    private const FINDING_KEYS = ['id', 'fdi', 'region', 'label', 'description', 'review_question', 'certainty', 'category', 'teeth', 'marker'];
    private const MAX_TEXT = 600;

    /** @throws InvalidVisualOutput */
    public function validate(array $r): array
    {
        // O limite é do transporte, nunca do número de observações. Não aceita
        // um prefixo como se fosse o exame inteiro quando o envelope é excessivo.
        try {
            $bytes = strlen(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw new InvalidVisualOutput('payload.encoding');
        }
        $this->check($bytes <= VisualContract::MAX_PAYLOAD_BYTES, 'payload.bytes');
        $this->exactKeys($r, self::KEYS, 'root');
        $this->check($r['schema_version'] === VisualContract::SCHEMA_VERSION, 'schema_version');
        $this->enum($r['code'], VisualContract::CODES, 'code');
        $this->enum($r['modality'], VisualContract::MODALITIES, 'modality');
        $this->enum($r['quality'], VisualContract::QUALITIES, 'quality');
        $this->enum($r['laterality'], VisualContract::LATERALITIES, 'laterality');
        $this->text($r['summary'], 'summary', true);
        $this->check(is_array($r['limitations']) && array_is_list($r['limitations']), 'limitations');
        foreach ($r['limitations'] as $l) {
            $this->text($l, 'limitation');
        }
        $this->check(is_array($r['findings']) && array_is_list($r['findings']), 'findings');
        $this->check(is_array($r['query_topics']) && array_is_list($r['query_topics']), 'query_topics');

        $ids = [];
        foreach ($r['findings'] as $i => $f) {
            $this->check(is_array($f), 'finding');
            $this->exactKeys($f, self::FINDING_KEYS, 'finding');
            $this->check(is_string($f['id']) && preg_match('/^[A-Za-z0-9_-]{1,16}$/D', $f['id']) === 1, 'finding.id');
            $this->check(! isset($ids[$f['id']]), 'finding.id.unique');
            $ids[$f['id']] = true;
            // FDI fora do padrão (ex.: "48/38") vira null: o achado continua, sem dente atribuído.
            $this->check($f['fdi'] === null || is_string($f['fdi']), 'finding.fdi');
            // Regra FDI/ISO 3950 (G02): permanentes 11–48, decíduos 51–85.
            $r['findings'][$i]['fdi'] = \App\GoVision\Fdi::normalize($f['fdi']);
            foreach (['region', 'label', 'description', 'review_question'] as $k) {
                $this->text($f[$k], 'finding.'.$k);
            }
            $this->enum($f['certainty'], VisualContract::CERTAINTIES, 'finding.certainty');
            $r['findings'][$i]['marker'] = self::marker($f['marker']);
            // Categoria desconhecida vira "other"; rótulo de dentes só com FDI, faixa ou texto curto.
            $r['findings'][$i]['category'] = in_array($f['category'], VisualContract::CATEGORIES, true) ? $f['category'] : 'other';
            $r['findings'][$i]['teeth'] = self::teeth($f['teeth'], $r['findings'][$i]['fdi']);
        }
        foreach ($r['query_topics'] as $t) {
            $this->check(is_array($t), 'topic');
            $this->exactKeys($t, ['finding_ids', 'query'], 'topic');
            $this->text($t['query'], 'topic.query');
            $this->check(is_array($t['finding_ids']) && array_is_list($t['finding_ids']), 'topic.finding_ids');
            foreach ($t['finding_ids'] as $id) {
                $this->check(is_string($id) && isset($ids[$id]), 'topic.finding_ref');
            }
        }

        // G01: qualidade insuficiente/indeterminada não pode virar rascunho aceito.
        if ($r['code'] === 'VISUAL_DRAFT_READY' && in_array($r['quality'], ['insufficient', 'unknown'], true)) {
            $r = self::downgrade($r, $r['quality'] === 'insufficient' ? 'INSUFFICIENT_QUALITY' : 'UNDETERMINED_INPUT');
        }
        $rejected = $r['code'] !== 'VISUAL_DRAFT_READY';
        $r['report'] = $rejected ? null : self::report($r['report'], $r['findings']);
        if ($rejected) {
            $this->check($r['findings'] === [] && $r['query_topics'] === [] && $r['summary'] === '', 'rejection.empty');
        } else {
            $this->check($r['modality'] === 'panoramic_dental_2d', 'accepted.modality');
        }

        return $r;
    }

    // Converte um rascunho incompatível em rejeição, preservando só as limitações.
    private static function downgrade(array $r, string $code): array
    {
        $r['limitations'][] = $code === 'INSUFFICIENT_QUALITY'
            ? 'Qualidade declarada insuficiente: o rascunho não foi aceito pelo servidor.'
            : 'Qualidade indeterminada: o rascunho não foi aceito pelo servidor.';

        return array_merge($r, ['code' => $code, 'summary' => '', 'findings' => [], 'query_topics' => [], 'report' => null]);
    }

    // Sugestão de marcação: fora do formato ou da imagem vira null (o achado
    // continua válido); raio limitado a 0,02–0,15 do menor lado.
    public static function marker(mixed $m): ?array
    {
        if (! is_array($m) || array_keys($m) !== ['x', 'y', 'r']) {
            return null;
        }
        foreach ($m as $v) {
            if (! is_int($v) && ! is_float($v) || ! is_finite((float) $v)) {
                return null;
            }
        }
        [$x, $y, $r] = [(float) $m['x'], (float) $m['y'], (float) $m['r']];
        if ($x < 0 || $x > 1 || $y < 0 || $y > 1) {
            return null;
        }

        return ['x' => round($x, 4), 'y' => round($y, 4), 'r' => round(min(0.15, max(0.02, $r)), 4)];
    }

    public static function teeth(mixed $t, ?string $fdi): string
    {
        $t = is_string($t) ? trim(preg_replace('/\s+/u', ' ', $t)) : '';
        if ($t === '' || mb_strlen($t) > 24 || preg_match('/[<>{}\[\]]/', $t)) {
            return $fdi ?? '';
        }

        return $t;
    }

    // Relatório estruturado: tolerante (texto fora do formato é descartado,
    // não derruba a análise) e com limites de tamanho.
    public static function report(mixed $r, array $findings = []): ?array
    {
        if (! is_array($r)) {
            return null;
        }
        $txt = fn ($v, $max = 1500) => is_string($v) ? mb_substr(trim($v), 0, $max) : '';
        $fdis = fn ($v) => is_array($v) ? array_values(array_unique(array_filter(array_map(
            fn ($d) => \App\GoVision\Fdi::normalize($d), $v)))) : [];
        $list = fn ($v, $max) => is_array($v) ? array_values(array_filter(array_map(fn ($x) => is_string($x) ? mb_substr(trim($x), 0, $max) : '', $v))) : [];
        $adjacent = [];
        foreach (is_array($r['adjacent_structures'] ?? null) ? $r['adjacent_structures'] : [] as $a) {
            if (is_array($a) && trim((string) ($a['structure'] ?? '')) !== '' && trim((string) ($a['observation'] ?? '')) !== '') {
                $adjacent[] = ['structure' => $txt($a['structure'], 80), 'observation' => $txt($a['observation'], 600)];
            }
        }

        // Consistência do inventário (auditoria p. 5): um dente não pode estar nas
        // duas listas; achado em dente "não identificado" fica sinalizado.
        $present = $fdis($r['teeth_present'] ?? null);
        $missing = $fdis($r['teeth_not_identified'] ?? null);
        $conflicts = [];
        $both = array_values(array_intersect($present, $missing));
        if ($both) {
            $present = array_values(array_diff($present, $both));
            $conflicts[] = 'Dentes listados como presentes e como não identificados: '.implode(', ', $both).'. Conferir no exame original.';
        }
        foreach ($findings as $f) {
            if (($f['fdi'] ?? null) && in_array($f['fdi'], $missing, true)) {
                $conflicts[] = 'Achado no dente '.$f['fdi'].', que consta como não identificado no inventário. Conferir a numeração.';
            }
        }

        return [
            'teeth_present' => $present,
            'teeth_not_identified' => $missing,
            'conflicts' => array_values(array_unique($conflicts)),
            'teeth_notes' => $txt($r['teeth_notes'] ?? null),
            'dental_periapical' => $txt($r['dental_periapical'] ?? null),
            'periodontium' => $txt($r['periodontium'] ?? null),
            'adjacent_structures' => $adjacent,
            'priorities' => $list($r['priorities'] ?? null, 400),
        ];
    }

    private function exactKeys(array $a, array $keys, string $where): void
    {
        $have = array_keys($a);
        sort($have);
        sort($keys);
        $this->check($have === $keys, $where.'.keys');
    }

    private function enum(mixed $v, array $allowed, string $where): void
    {
        $this->check(is_string($v) && in_array($v, $allowed, true), $where);
    }

    private function text(mixed $v, string $where, bool $allowEmpty = false): void
    {
        $this->check(is_string($v) && ($allowEmpty || trim($v) !== '') && mb_strlen($v) <= self::MAX_TEXT, $where);
    }

    private function check(bool $ok, string $where): void
    {
        if (! $ok) {
            throw new InvalidVisualOutput($where);
        }
    }
}
