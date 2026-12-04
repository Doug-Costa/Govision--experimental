<?php

namespace App\GoVision;

use App\Models\GoVision\AnalysisRun;
use Illuminate\Support\Facades\Storage;

// Renderiza a prévia anotada (PNG) com a MESMA regra do visualizador: rótulo
// colorido pela categoria, afastado da arcada, e seta até o ponto marcado.
// Só desenha marcações revisadas; sem elas, devolve null e o relatório usa o
// original (§6). Cache por versão de revisão.
final class AnnotationRenderer
{
    // Código de cores do protótipo (vermelho, amarelo, azul, verde, neutro).
    public const COLORS = [
        'lesion' => [255, 107, 107], 'position' => [245, 197, 66], 'restorative' => [90, 180, 255],
        'support' => [74, 222, 128], 'other' => [212, 212, 216],
    ];

    // Muda quando o desenho muda: o cache nunca reaproveita PNG de outra versão.
    public const VERSION = 4;

    public static function edge(float $cx, float $cy, float $tw, float $th, float $px, float $py): array
    {
        $dx = $px - $cx;
        $dy = $py - $cy;
        if (abs($dx) < 0.001 && abs($dy) < 0.001) {
            return [$cx, $cy];
        }
        $t = min(abs($dx) > 0.001 ? ($tw / 2) / abs($dx) : INF, abs($dy) > 0.001 ? ($th / 2) / abs($dy) : INF, 1.0);

        return [$cx + $dx * $t, $cy + $dy * $t];
    }

    public static function render(AnalysisRun $run, ?array $annotations = null): ?string
    {
        $marks = array_values(array_filter($annotations ?? $run->annotations ?? [], fn ($a) => ($a['review_status'] ?? null) === 'reviewed'));
        if ($marks === []) {
            return null;
        }
        $disk = Storage::disk(config('govision.disk'));
        $exam = $run->exam;
        $key = substr(sha1(json_encode($marks)), 0, 12);
        $path = $exam->runDir($run->id).'/annotated-r'.self::VERSION.'-'.$key.'.png';
        if ($disk->exists($path)) {
            return $disk->get($path);
        }
        $im = imagecreatefromstring($disk->get($exam->originalPath()));
        imagealphablending($im, true);
        $w = imagesx($im);
        $h = imagesy($im);
        $k = max(1.0, $w / 900);
        $shadow = imagecolorallocatealpha($im, 0, 0, 0, 60);
        foreach ($marks as $m) {
            [$r, $g, $b] = self::COLORS[$m['category'] ?? 'other'] ?? self::COLORS['other'];
            $color = imagecolorallocate($im, $r, $g, $b);
            $x = (float) $m['coords']['x'];
            $y = (float) $m['coords']['y'];
            $px = $x * $w;
            $py = $y * $h;
            $dx = $x < 0.5 ? -1 : 1;
            $dy = $y < 0.55 ? -1 : 1;
            $side = abs($x - 0.5) > 0.22;

            // A fonte bitmap do GD só tem ASCII: travessão vira hífen.
            $label = preg_replace('/[^ -~]/', '', strtr((string) ($m['label'] ?? ''), ['–' => '-', '—' => '-']));
            $font = 5;
            $tw0 = imagefontwidth($font) * strlen($label) + 10;
            $th0 = imagefontheight($font) + 8;
            $scale = max(1, (int) round($k * 1.3));
            $tw = $tw0 * $scale;
            $th = $th0 * $scale;
            // Rótulo onde o revisor colocou; senão, para fora da arcada.
            if (isset($m['coords']['lx'], $m['coords']['ly'])) {
                $lx = (float) $m['coords']['lx'] * $w;
                $ly = (float) $m['coords']['ly'] * $h;
            } else {
                $lx = $side ? $px + $dx * 70 * $k : $px;
                $ly = $side ? $py : $py + $dy * 75 * $k;
            }
            $lx = max($tw / 2 + 4, min($w - $tw / 2 - 4, $lx));
            $ly = max($th / 2 + 4, min($h - $th / 2 - 4, $ly));
            // A seta sai da borda do rótulo na direção do ponto (mesma regra do SVG).
            [$sx, $sy] = self::edge($lx, $ly, $tw, $th, $px, $py);

            // Seta com contorno escuro para contraste.
            imagesetthickness($im, (int) max(3, round(4 * $k)));
            imageline($im, (int) $sx, (int) $sy, (int) $px, (int) $py, $shadow);
            imagesetthickness($im, (int) max(2, round(2 * $k)));
            imageline($im, (int) $sx, (int) $sy, (int) $px, (int) $py, $color);
            $ang = atan2($py - $sy, $px - $sx);
            $len = 10 * $k;
            imagefilledpolygon($im, [
                (int) $px, (int) $py,
                (int) ($px - $len * cos($ang - 0.45)), (int) ($py - $len * sin($ang - 0.45)),
                (int) ($px - $len * cos($ang + 0.45)), (int) ($py - $len * sin($ang + 0.45)),
            ], $color);

            // Rótulo: fonte bitmap do GD ampliada sem suavização.
            $tag = imagecreatetruecolor($tw0, $th0);
            imagefill($tag, 0, 0, imagecolorallocate($tag, 17, 24, 39));
            imagerectangle($tag, 0, 0, $tw0 - 1, $th0 - 1, imagecolorallocate($tag, $r, $g, $b));
            imagestring($tag, $font, 5, 4, $label, imagecolorallocate($tag, $r, $g, $b));
            imagecopyresized($im, $tag, (int) ($lx - $tw / 2), (int) ($ly - $th / 2), 0, 0, $tw, $th, $tw0, $th0);
            imagedestroy($tag);
        }
        ob_start();
        imagepng($im, null, 6);
        $png = (string) ob_get_clean();
        imagedestroy($im);
        $disk->put($path, $png);

        return $png;
    }
}
