<?php

namespace App\GoVision\Evidence;

use Illuminate\Support\Facades\Http;

// Conector do GoIntelligence V6 (contêiner dentino-api-v4) pelo endpoint próprio
// POST /govision/treatment-plan (chave exclusiva X-GoVision-Key). Envia só os
// achados descritos e a pergunta clínica já limpa (sem imagem, paciente ou
// usuário), recebe um plano de tratamento com citações e converte as fontes devolvidas nos identificadores reais do acervo
// (product_id/article_id). Não inventa referência: fonte sem link válido do
// DentalGO é descartada e a citação correspondente sai do texto.
final class V6EvidenceConnector implements EvidenceConnector
{
    // Orçamento de transporte; nenhuma seleção de "primeiros N achados".
    public const MAX_PAYLOAD_BYTES = 512 * 1024;

    public function search(array $request, int $ownerId): array
    {
        $cfg = config('govision.evidence');
        // Achados rejeitados pelo revisor não entram no plano (G07/G08).
        $findings = array_values(array_filter($request['findings'] ?? [], fn ($f) => ($f['review_status'] ?? null) !== 'rejected'));
        $linked = array_column($findings, 'id');
        if ($findings === []) {
            // Uma revisão que rejeitou todos os achados não vira um novo caso
            // geral alimentado pelo resumo anterior à revisão.
            if (($request['findings'] ?? []) !== []) {
                return self::empty();
            }
            // Sem achado focal: plano geral (confirmação, prevenção e controle) a
            // partir do resumo e das limitações da imagem; não liga a nenhum achado.
            $summary = trim((string) ($request['summary'] ?? ''));
            if ($summary === '') {
                return self::empty();
            }
            $findings = [[
                'id' => 'geral', 'fdi' => null,
                'label' => 'Panorâmica sem achado focal caracterizado na triagem',
                'description' => $summary,
            ]];
            $linked = [];
        }
        $payload = self::payload($request, $findings, $cfg['max_sources']);
        $key = self::key($cfg['key_file'] ?? null);
        $url = rtrim((string) $cfg['v6_url'], '/').'/govision/treatment-plan';
        try {
            $res = Http::withHeaders(['X-GoVision-Key' => $key])->withOptions(['allow_redirects' => false])
                ->acceptJson()->connectTimeout(5)->timeout($cfg['timeout'])->post($url, $payload);
        } catch (\Throwable) {
            throw new EvidenceUnavailable('v6.http');
        } finally {
            unset($key);
        }
        if (strlen($res->body()) > self::MAX_PAYLOAD_BYTES) {
            throw new EvidenceUnavailable('v6.response_bytes');
        }
        $body = $res->successful() ? $res->json() : null;
        $status = is_array($body) ? ($body['status'] ?? null) : null;
        // Erro operacional nunca vira "sem fontes" (G09).
        if (! in_array($status, ['ok', 'partial', 'no_sources'], true)) {
            throw new EvidenceUnavailable('v6.'.(is_array($body) ? preg_replace('/[^a-z_]/', '', (string) ($body['error_code'] ?? 'status')) : 'http'.$res->status()));
        }
        if ($status === 'no_sources') {
            return self::empty();
        }

        return self::assemblePlan($linked, $body, $cfg['article_hosts'], self::labels($findings));
    }

    // Todos os achados não rejeitados são enviados juntos. Se exceder o
    // orçamento, a busca fica indisponível; o visual/revisão continuam salvos.
    public static function payload(array $request, array $findings, int $maxSources): array
    {
        $payload = [
            'schema_version' => '1',
            'request_id' => substr((string) ($request['analysis_ref'] ?? ''), 0, 32),
            'modality' => 'panoramic',
            'quality' => (string) ($request['quality'] ?? ''),
            'laterality' => (string) ($request['laterality'] ?? ''),
            'limitations' => array_values(array_map(fn ($l) => mb_substr((string) $l, 0, 600), $request['limitations'] ?? [])),
            'reviewed' => (bool) ($request['reviewed'] ?? false),
            'omitted' => 0,
            'clinical_question' => mb_substr(trim((string) ($request['clinical_question'] ?? '')), 0, 600),
            'max_sources' => $maxSources,
            'findings' => array_map(fn ($f) => [
                'id' => (string) $f['id'],
                'fdi' => \App\GoVision\Fdi::normalize($f['fdi'] ?? null),
                'teeth' => mb_substr((string) ($f['teeth'] ?? ''), 0, 24),
                'category' => (string) ($f['category'] ?? 'other'),
                'label' => mb_substr(trim((string) ($f['label'] ?? '')), 0, 200),
                'description' => mb_substr(trim((string) ($f['description'] ?? '')), 0, 1200),
                'certainty' => (string) ($f['certainty'] ?? ''),
                'review_question' => mb_substr(trim((string) ($f['review_question'] ?? '')), 0, 600),
                'review_status' => (string) ($f['review_status'] ?? ''),
            ], $findings),
        ];
        try {
            $bytes = strlen(json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw new EvidenceUnavailable('v6.request_encoding');
        }
        if ($bytes > self::MAX_PAYLOAD_BYTES) {
            throw new EvidenceUnavailable('v6.request_bytes');
        }

        return $payload;
    }

    private static function labels(array $findings): array
    {
        $out = [];
        foreach ($findings as $f) {
            $out[$f['id']] = ($f['teeth'] ?? '') !== '' ? $f['teeth'] : (($f['fdi'] ?? '') ?: null);
        }

        return $out;
    }

    // Separado para teste: transforma o plano do V6 no envelope §5.
    public static function assemblePlan(array $findingIds, array $answer, array $hosts, array $labels = []): array
    {
        $refs = [];
        $local = []; // índice 1-based da fonte no V6 => id da referência
        foreach (array_slice(is_array($answer['sources'] ?? null) ? $answer['sources'] : [], 0, 12) as $n => $s) {
            $ref = self::reference($s, $hosts);
            if ($ref === null) {
                continue;
            }
            $refs[$ref['catalog_id']] ??= $ref + ['id' => 'r'.(count($refs) + 1)];
            $local[$n + 1] = $refs[$ref['catalog_id']]['id'];
        }
        // Figuras verificadas do acervo (![Figura n: legenda](/gointelligence/figures/p/a/hash.png))
        // viram marcadores [[figura:n]]; só entram as de artigos entre as fontes.
        $figures = [];
        $raw = preg_replace_callback(
            '~!\[([^\]\r\n]{0,700})\]\(\s*(?:https://[a-z0-9.-]+)?/gointelligence/figures/([1-9]\d{0,9})/([1-9]\d{0,9})/([a-f0-9]{64})\.png\s*\)~',
            function ($m) use ($refs, &$figures) {
                $ref = $refs[$m[2].'/'.$m[3]] ?? null;
                if ($ref === null) {
                    return '';
                }
                $asset = $m[3].'/'.$m[4];
                $n = array_search($asset, array_column($figures, 'asset_id'), true);
                if ($n === false) {
                    $figures[] = ['id' => 'g'.(count($figures) + 1), 'reference_id' => $ref['id'], 'asset_id' => $asset,
                        'caption' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', $m[1])), 0, 700)];
                    $n = count($figures) - 1;
                }

                return "\n\n[[figura:".($n + 1)."]]\n\n";
            },
            (string) ($answer['answer'] ?? ''),
        );
        // Imagem fora do acervo verificado não é exibida; a linha "Artigo de origem"
        // do V6 sai (a legenda da figura já liga à fonte).
        $raw = preg_replace('/!\[[^\]\r\n]*\]\([^)\r\n]*\)/u', '', (string) $raw);
        $raw = preg_replace(['/[ \t]*Artigo de origem:?[ \t]*\S*[ \t]*$/miu', '/\[link removido[^\]\r\n]*\]/iu'], '', (string) $raw);
        $unsupported = 0;
        $truncated = false;
        $text = self::clean((string) $raw, $local, firstSection: false, max: 40000, unsupported: $unsupported, truncated: $truncated);
        // [f1] no texto vira "(achado 46)" e liga o item só aos achados citados.
        $mentioned = [];
        $exact = array_fill_keys($findingIds, true);
        $byLower = [];
        foreach ($findingIds as $id) {
            $lower = strtolower($id);
            // "f1" e "F1" são IDs distintos permitidos pelo contrato. O
            // fallback sem distinção de caixa só serve quando for unívoco.
            $byLower[$lower] = array_key_exists($lower, $byLower) ? null : $id;
        }
        // IDs alfanuméricos de até16 caracteres, inclusive "1f"/"f1000".
        // Colchetes puramente numéricos continuam sendo citações de fontes.
        $text = preg_replace_callback('/\[((?=[A-Za-z0-9_-]*[A-Za-z_-])[A-Za-z0-9_-]{1,16})\]/', function ($m) use ($exact, $byLower, $labels, &$mentioned) {
            $id = isset($exact[$m[1]]) ? $m[1] : ($byLower[strtolower($m[1])] ?? null);
            if ($id === null) {
                return $m[0];
            }
            $mentioned[$id] = true;

            return '(achado '.($labels[$id] ?? $id).')';
        }, $text);
        $limitations = [
            'Plano sugerido a partir do acervo DentalGO para apoio ao estudo. Depende de exame clínico e da decisão do profissional; confira as fontes antes de usar.',
        ];
        if ($text === '' || $local === []) {
            $empty = self::empty();
            if (($answer['status'] ?? null) === 'partial' || ($answer['complete'] ?? true) === false) {
                $empty['status'] = 'partial';
                foreach ($answer['warnings'] ?? [] as $w) {
                    $limitations[] = self::warning((string) $w);
                }
            }

            return array_merge($empty, ['limitations' => $limitations]);
        }
        // Só referências realmente citadas no texto entram na lista (G12).
        preg_match_all('/\[(\d{1,2}(?:\s*,\s*\d{1,2})*)\]/', $text, $cm);
        $citedNums = [];
        foreach ($cm[1] as $grp) {
            foreach (preg_split('/\s*,\s*/', $grp) as $n) {
                $citedNums['r'.$n] = true;
            }
        }
        foreach ($figures as $fig) { // a figura também cita o artigo de origem
            $citedNums[$fig['reference_id']] = true;
        }
        $cited = array_filter($refs, fn ($r) => isset($citedNums[$r['id']]));
        if ($cited === []) {
            $cited = $refs;
            $limitations[] = 'O texto não indicou a fonte de cada conduta; as referências abaixo são as consultadas.';
        }
        // Renumera para a ordem da lista final.
        $renumber = [];
        $final = [];
        foreach (array_values($cited) as $i => $r) {
            $renumber[substr($r['id'], 1)] = (string) ($i + 1);
            $final[] = ['id' => 'r'.($i + 1)] + $r;
        }
        foreach ($figures as $i => $fig) {
            $figures[$i]['reference_id'] = 'r'.($renumber[substr($fig['reference_id'], 1)] ?? '0');
        }
        $text = preg_replace_callback('/\[(\d{1,2}(?:\s*,\s*\d{1,2})*)\]/', fn ($m) => '['.implode(', ', array_map(fn ($n) => $renumber[$n] ?? $n, preg_split('/\s*,\s*/', $m[1]))).']', $text);
        if ($unsupported > 0) {
            $limitations[] = $unsupported.' trecho(s) citavam fonte que não passou na verificação e foram marcados como "fonte não verificada".';
        }
        $warnings = $answer['warnings'] ?? [];
        if ($truncated && ! in_array('answer_truncated', $warnings, true)) {
            $warnings[] = 'answer_truncated';
        }
        $partial = ($answer['status'] ?? 'ok') === 'partial' || ($answer['complete'] ?? true) === false || $unsupported > 0 || $warnings !== [];
        foreach ($warnings as $w) {
            $limitations[] = self::warning((string) $w);
        }

        return [
            'schema_version' => '1',
            'status' => $partial ? 'partial' : 'ok',
            'summary' => '',
            'items' => [[
                'finding_ids' => $mentioned ? array_keys($mentioned) : array_values($findingIds),
                'section' => 'treatment_context',
                'title' => 'Plano de tratamento sugerido',
                'text' => $text,
                'reference_ids' => array_column($final, 'id'),
            ]],
            'references' => array_values(array_map(fn ($r) => array_filter($r, fn ($v) => $v !== null && $v !== ''), $final)),
            'figures' => $figures,
            'limitations' => $limitations,
        ];
    }

    private static function warning(string $code): string
    {
        return match ($code) {
            'low_retrieval_confidence' => 'A busca no acervo teve baixa confiança para esta consulta.',
            'answer_truncated' => 'A resposta do acervo excedeu o limite e foi cortada; parte do plano pode faltar.',
            'retrieval_context_limited' => 'Todos os achados foram enviados à síntese, mas a janela da busca no acervo é menor que o contexto deste exame. A cobertura de fontes para cada achado não está garantida.',
            default => 'Aviso do acervo: '.preg_replace('/[^a-z_]/', '', $code).'.',
        };
    }

    // Baixa a figura verificada do V6 (asset_id = "artigo/hash"); null se indisponível.
    public function figure(string $assetId): ?string
    {
        if (! preg_match('~^([1-9]\d{0,9})/([a-f0-9]{64})$~D', $assetId, $m)) {
            return null;
        }
        $cfg = config('govision.evidence');
        try {
            $key = self::key($cfg['key_file'] ?? null);
            $res = Http::withHeaders(['X-GoVision-Key' => $key])->withOptions(['allow_redirects' => false])
                ->connectTimeout(5)->timeout(20)->get(rtrim((string) $cfg['v6_url'], '/').'/govision/figure/'.$m[1].'/'.$m[2].'.png');
        } catch (\Throwable) {
            return null;
        }
        $png = $res->successful() ? $res->body() : '';

        return strlen($png) > 8 && strlen($png) <= 8 * 1024 * 1024 && str_starts_with($png, "\x89PNG\r\n\x1a\n") ? $png : null;
    }

    public function describe(): array
    {
        return ['driver' => 'v6', 'schema' => 'go_vision_evidence_v1'];
    }

    private static function reference(mixed $s, array $hosts): ?array
    {
        if (! is_array($s)) {
            return null;
        }
        $article = (string) ($s['article_id'] ?? '');
        $product = (string) ($s['product_id'] ?? '');
        $title = self::str($s, ['title'], 500);
        if (mb_strlen(trim($title, " -–—.")) < 3) {
            $title = '';
        }
        if (! preg_match('/^[1-9]\d{0,17}$/D', $article) || ! preg_match('/^[1-9]\d{0,17}$/D', $product) || $title === '') {
            return null;
        }
        $path = self::articlePath(self::str($s, ['resolved_access_url', 'access_url', 'link', 'url'], 2000), $article, $hosts);
        if ($path === null) {
            return null;
        }
        $pages = [];
        foreach (array_slice(is_array($s['passages'] ?? null) ? $s['passages'] : [], 0, 30) as $p) {
            $a = $p['page_start'] ?? null;
            $b = $p['page_end'] ?? $a;
            if (is_int($a) && is_int($b) && $a > 0 && $b >= $a) {
                $pages[$a === $b ? (string) $a : $a.'–'.$b] = true;
            }
        }
        $authors = is_array($s['authors'] ?? null)
            ? implode(', ', array_filter($s['authors'], 'is_string'))
            : self::str($s, ['authors'], 500);

        return [
            'catalog_id' => $product.'/'.$article,
            'kind' => 'article',
            'title' => $title,
            'authors' => mb_substr($authors, 0, 300),
            'publication' => self::str($s, ['journal', 'journal_name'], 300),
            'locator' => $pages ? 'p. '.implode(', ', array_slice(array_keys($pages), 0, 6)) : null,
            'access_url' => $path,
        ];
    }

    // Só links https do próprio DentalGO, sem query/credenciais; devolve o caminho.
    private static function articlePath(string $value, string $article, array $hosts): ?string
    {
        if ($value === '' || preg_match('/[\\\\\x00-\x20]/', $value)) {
            return null;
        }
        $u = parse_url($value);
        if (! is_array($u) || ($u['scheme'] ?? '') !== 'https' || isset($u['user']) || isset($u['pass']) || isset($u['port']) || isset($u['query'])
            || ! in_array(strtolower($u['host'] ?? ''), $hosts, true)) {
            return null;
        }
        $path = $u['path'] ?? '';
        if (! str_starts_with($path, '/artigo/') || ! preg_match('~/'.preg_quote($article, '~').'(/|$)~', $path)) {
            return null;
        }

        return $path;
    }

    // Converte [n] do V6 para a numeração da referência e remove markdown.
    private static function clean(string $answer, array $local, bool $firstSection = true, int $max = 1800, int &$unsupported = 0, bool &$truncated = false): string
    {
        if ($firstSection) {
            // Fica só a primeira seção (o V6 abre com o sumário clínico).
            $sections = preg_split('/^\s{0,3}#{1,6}\s.*$/m', $answer, -1, PREG_SPLIT_NO_EMPTY);
            $t = trim((string) (array_values(array_filter(array_map('trim', $sections ?: [$answer])))[0] ?? ''));
        } else {
            // Plano: mantém títulos (#), listas e negrito para a diagramação;
            // cada título ganha uma linha em branco antes.
            $t = preg_replace('/^\s{0,3}(#{1,6})\s*(.+)$/m', "\n$1 $2", $answer);
        }
        // Citação em link markdown [n](url) vira [n]; outros links ficam só com o texto.
        $t = preg_replace('/\[(\d{1,2}(?:\s*[,–-]\s*\d{1,2})*)\]\([^)\s]*\)/u', '[$1]', $t);
        $t = preg_replace('/\[([^\]\n]{1,200})\]\([^)\s]*\)/u', '$1', (string) $t);
        $t = preg_replace($firstSection ? '/(\*\*|__|`)/' : '/`/', '', (string) $t);
        $t = preg_replace_callback('/\[(\d{1,2}(?:\s*[,–-]\s*\d{1,2})*)\]/u', function ($m) use ($local, &$unsupported) {
            $nums = [];
            foreach (preg_split('/\s*,\s*/', $m[1]) as $part) {
                if (preg_match('/^(\d+)\s*[–-]\s*(\d+)$/u', $part, $r)) {
                    $nums = array_merge($nums, range((int) $r[1], min((int) $r[2], (int) $r[1] + 12)));
                } else {
                    $nums[] = (int) $part;
                }
            }
            $ids = array_values(array_unique(array_filter(array_map(fn ($n) => $local[$n] ?? null, $nums))));

            if (! $ids) {
                $unsupported++;

                return '[fonte não verificada]';
            }

            return '['.implode(', ', array_map(fn ($id) => substr($id, 1), $ids)).']';
        }, (string) $t);
        $t = preg_replace("/[ \t]+\n/", "\n", (string) $t);
        $t = trim((string) preg_replace("/\n{3,}/", "\n\n", (string) $t));

        $truncated = mb_strlen($t) > $max;

        return $truncated ? rtrim(mb_substr($t, 0, $max)).'…' : $t;
    }

    private static function str(array $s, array $keys, int $max): string
    {
        foreach ($keys as $k) {
            if (is_string($s[$k] ?? null) && trim($s[$k]) !== '') {
                return mb_substr(trim($s[$k]), 0, $max);
            }
        }

        return '';
    }

    private static function empty(): array
    {
        return ['schema_version' => '1', 'status' => 'no_relevant_sources', 'summary' => '', 'items' => [], 'references' => [], 'figures' => [], 'limitations' => []];
    }

    private static function key(?string $file): string
    {
        if (! is_string($file) || $file === '' || ! is_readable($file)) {
            throw new EvidenceUnavailable('config');
        }
        $key = trim((string) file_get_contents($file));
        if ($key === '' || strlen($key) > 512 || preg_match('/\s/', $key)) {
            throw new EvidenceUnavailable('config');
        }

        return $key;
    }
}
