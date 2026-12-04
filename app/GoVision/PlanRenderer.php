<?php

namespace App\GoVision;

use App\Models\GoVision\AnalysisRun;
use Illuminate\Support\HtmlString;

// Diagrama o plano do V6 (Markdown simples) em HTML seguro: tudo é escapado
// antes; só títulos, listas, tabelas, negrito/itálico, separadores, citações
// [n] (link para a referência) e marcadores [[figura:n]] viram HTML.
// Serve para a tela e para o relatório/PDF.
final class PlanRenderer
{
    public static function html(string $text, array $evidence, AnalysisRun $run): HtmlString
    {
        $figures = [];
        foreach ($evidence['figures'] ?? [] as $fig) {
            $figures[(string) ($fig['id'] ?? '')] = $fig;
        }
        $refs = [];
        foreach ($evidence['references'] ?? [] as $r) {
            $refs[substr((string) $r['id'], 1)] = $r;
        }
        $out = [];
        $para = [];
        $list = null; // ['ul'|'ol', [itens]]
        $table = [];
        $flushPara = function () use (&$para, &$out, $refs) {
            if ($para) {
                $out[] = '<p>'.implode('<br>', array_map(fn ($l) => self::inline($l, $refs), $para)).'</p>';
                $para = [];
            }
        };
        $flushList = function () use (&$list, &$out, $refs) {
            if ($list) {
                $start = $list[0] === 'ol' && $list[2] > 1 ? ' start="'.$list[2].'"' : '';
                $out[] = '<'.$list[0].' class="plan-list"'.$start.'>'.implode('', array_map(fn ($l) => '<li>'.self::inline($l, $refs).'</li>', $list[1])).'</'.$list[0].'>';
                $list = null;
            }
        };
        $flushTable = function () use (&$table, &$out, $refs) {
            if ($table) {
                $rows = array_values(array_filter($table, fn ($r) => ! preg_match('/^\|?[\s:|-]+\|?$/', $r)));
                $cells = fn ($r) => array_map('trim', explode('|', trim(trim($r), '|')));
                $html = '<div class="plan-table-wrap"><table class="plan-table">';
                foreach ($rows as $i => $r) {
                    $tag = $i === 0 ? 'th' : 'td';
                    if ($i === 0) {
                        $html .= '<thead><tr>'.implode('', array_map(fn ($c) => '<th scope="col">'.self::inline($c, $refs).'</th>', $cells($r))).'</tr></thead><tbody>';
                    } else {
                        $html .= '<tr>'.implode('', array_map(fn ($c) => "<{$tag}>".self::inline($c, $refs)."</{$tag}>", $cells($r))).'</tr>';
                    }
                }
                $out[] = $html.($rows ? '</tbody>' : '').'</table></div>';
                $table = [];
            }
        };
        $flushAll = function () use ($flushPara, $flushList, $flushTable) {
            $flushPara();
            $flushList();
            $flushTable();
        };

        foreach (preg_split('/\R/u', $text) as $line) {
            $t = trim($line);
            if ($t === '') {
                $flushAll();

                continue;
            }
            if (preg_match('/^\[\[figura:(\d{1,2})\]\]$/', $t, $m)) {
                $flushAll();
                $fig = $figures['g'.$m[1]] ?? null;
                if ($fig) {
                    $out[] = self::figure($fig, $refs, $run);
                }

                continue;
            }
            if (str_starts_with($t, '|')) {
                $flushPara();
                $flushList();
                $table[] = $t;

                continue;
            }
            $flushTable();
            if (preg_match('/^(#{1,6})\s+(.+)$/u', $t, $m)) {
                $flushAll();
                $level = strlen($m[1]) <= 2 ? 3 : 4;
                $out[] = "<h{$level} class=\"plan-h\">".self::inline(trim($m[2], " #*"), $refs)."</h{$level}>";

                continue;
            }
            if (preg_match('/^(?:-{3,}|\*{3,}|_{3,})$/', $t)) {
                $flushAll();
                $out[] = '<hr class="plan-hr">';

                continue;
            }
            $bullet = preg_match('/^[-*•]\s+(.+)$/u', $t, $bm) ? $bm[1] : null;
            $num = $bullet === null && preg_match('/^(\d{1,2})[.)]\s+(.+)$/u', $t, $nm) ? $nm : null;
            if ($bullet !== null || $num !== null) {
                $flushPara();
                $kind = $bullet !== null ? 'ul' : 'ol';
                if ($list && $list[0] !== $kind) {
                    $flushList();
                }
                $list ??= [$kind, [], $num ? (int) $num[1] : 1];
                $list[1][] = $bullet ?? $num[2];

                continue;
            }
            $flushList();
            $para[] = $t;
        }
        $flushAll();

        return new HtmlString(implode("\n", $out));
    }

    private static function inline(string $s, array $refs): string
    {
        $s = e($s);
        $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s);
        $s = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/u', '<em>$1</em>', (string) $s);
        $s = str_replace('[fonte não verificada]', '<span class="plan-unverified">fonte não verificada</span>', (string) $s);
        $s = preg_replace('/\(achado ([^()]{1,40})\)/u', '<span class="plan-finding">achado $1</span>', (string) $s);

        return (string) preg_replace_callback('/\[(\d{1,2}(?:\s*,\s*\d{1,2})*)\]/', function ($m) use ($refs) {
            $links = array_map(function ($n) use ($refs) {
                return isset($refs[$n]) ? '<a href="#ref-'.$n.'" title="'.e($refs[$n]['title']).'">'.$n.'</a>' : $n;
            }, preg_split('/\s*,\s*/', $m[1]));

            return '<sup class="cite">['.implode(', ', $links).']</sup>';
        }, (string) $s);
    }

    private static function figure(array $fig, array $refs, AnalysisRun $run): string
    {
        $hash = substr((string) $fig['asset_id'], -64);
        $n = substr((string) $fig['reference_id'], 1);
        $src = route('gv.files.figure', [$run, $hash]);
        $caption = e((string) ($fig['caption'] ?? ''));
        $source = isset($refs[$n]) ? ' <span class="muted">Fonte <a href="#ref-'.$n.'">['.$n.']</a>: '.e($refs[$n]['title']).'.</span>' : '';

        return '<figure class="plan-figure"><a href="'.e($src).'" data-lightbox="plano" data-caption="'.$caption.'">'
            .'<img src="'.e($src).'" alt="'.$caption.'" loading="lazy"></a>'
            .'<figcaption>'.$caption.$source.'</figcaption></figure>';
    }

    // Link absoluto do artigo no DentalGO (vale no PDF salvo também).
    public static function articleUrl(string $path): string
    {
        $origin = (string) config('govision_portal.origin');

        return rtrim($origin !== '' ? $origin : request()->getSchemeAndHttpHost(), '/').$path;
    }
}
