<?php

namespace App\GoVision\Ceph;

// Cefalometria lateral, análise essencial (Steiner + Tweed). Pontos em pixels da imagem;
// ângulos calculados com o espaçamento de pixel (quando o DICOM informa) para não distorcer.
// Valores de referência são gerais para adultos e variam por população: servem de orientação.
final class CephAnalysis
{
    public const VERSION = 'steiner_tweed_v1';

    // chave => [sigla, nome, onde marcar]
    public const LANDMARKS = [
        'S' => ['S', 'Sela', 'Centro geométrico da sela túrcica.'],
        'N' => ['N', 'Násio', 'Ponto mais anterior da sutura frontonasal.'],
        'Or' => ['Or', 'Orbitário', 'Ponto mais inferior da margem da órbita.'],
        'Po' => ['Po', 'Pório', 'Ponto mais superior do meato acústico externo.'],
        'ANS' => ['ENA', 'Espinha nasal anterior', 'Ponta da espinha nasal anterior.'],
        'PNS' => ['ENP', 'Espinha nasal posterior', 'Ponta da espinha nasal posterior.'],
        'A' => ['A', 'Ponto A', 'Ponto mais profundo da concavidade anterior da maxila.'],
        'U1a' => ['U1a', 'Ápice do incisivo superior', 'Ápice da raiz do incisivo central superior.'],
        'U1t' => ['U1t', 'Borda do incisivo superior', 'Borda incisal do incisivo central superior.'],
        'L1t' => ['L1t', 'Borda do incisivo inferior', 'Borda incisal do incisivo central inferior.'],
        'L1a' => ['L1a', 'Ápice do incisivo inferior', 'Ápice da raiz do incisivo central inferior.'],
        'B' => ['B', 'Ponto B', 'Ponto mais profundo da concavidade anterior da mandíbula.'],
        'Pog' => ['Pog', 'Pogônio', 'Ponto mais anterior do mento ósseo.'],
        'Gn' => ['Gn', 'Gnátio', 'Ponto entre o pogônio e o mentoniano.'],
        'Me' => ['Me', 'Mentoniano', 'Ponto mais inferior da sínfise.'],
        'Go' => ['Go', 'Gônio', 'Ponto mais posterior e inferior do ângulo da mandíbula.'],
    ];

    // chave => [nome, média, desvio, unidade, pontos necessários, leitura baixo, leitura alto]
    public const MEASURES = [
        'SNA' => ['SNA', 82, 2, '°', ['S', 'N', 'A'], 'maxila retruída', 'maxila protruída'],
        'SNB' => ['SNB', 80, 2, '°', ['S', 'N', 'B'], 'mandíbula retruída', 'mandíbula protruída'],
        'ANB' => ['ANB', 2, 2, '°', ['S', 'N', 'A', 'B'], 'tendência de Classe III', 'tendência de Classe II'],
        'SN_GoMe' => ['SN.GoMe', 32, 5, '°', ['S', 'N', 'Go', 'Me'], 'padrão horizontal', 'padrão vertical'],
        'FMA' => ['FMA (FH.MP)', 25, 5, '°', ['Po', 'Or', 'Go', 'Me'], 'ângulo do plano mandibular baixo', 'ângulo do plano mandibular alto'],
        'IMPA' => ['IMPA', 90, 5, '°', ['L1a', 'L1t', 'Go', 'Me'], 'incisivo inferior retroinclinado', 'incisivo inferior vestibularizado'],
        'U1_SN' => ['1.SN', 103, 6, '°', ['U1a', 'U1t', 'S', 'N'], 'incisivo superior retroinclinado', 'incisivo superior vestibularizado'],
        'INTERINC' => ['Interincisal', 131, 6, '°', ['U1a', 'U1t', 'L1a', 'L1t'], 'incisivos vestibularizados', 'incisivos verticalizados'],
        'PP_SN' => ['SN.PP', 8, 3, '°', ['S', 'N', 'ANS', 'PNS'], 'plano palatino inclinado para cima na frente', 'plano palatino inclinado para baixo na frente'],
    ];

    /**
     * @param  array<string, array{0: float, 1: float}>  $p  pontos em pixel [x, y]
     * @param  ?array{0: float, 1: float}  $spacing  mm/pixel [linha, coluna]
     */
    public static function measure(array $p, ?array $spacing = null): array
    {
        $sx = $spacing[1] ?? 1.0;
        $sy = $spacing[0] ?? 1.0;
        $pt = fn (string $k) => [$p[$k][0] * $sx, $p[$k][1] * $sy];
        $vec = fn (string $from, string $to) => [$pt($to)[0] - $pt($from)[0], $pt($to)[1] - $pt($from)[1]];
        $ang = function (array $u, array $v): ?float {
            $n = hypot($u[0], $u[1]) * hypot($v[0], $v[1]);

            return $n > 0 ? rad2deg(acos(max(-1, min(1, ($u[0] * $v[0] + $u[1] * $v[1]) / $n)))) : null;
        };
        // Ângulo entre duas retas (0–90°), sem sentido.
        $lines = fn (array $u, array $v) => ($a = $ang($u, $v)) === null ? null : min($a, 180 - $a);

        $calc = [
            'SNA' => fn () => $ang($vec('N', 'S'), $vec('N', 'A')),
            'SNB' => fn () => $ang($vec('N', 'S'), $vec('N', 'B')),
            'ANB' => fn () => self::signedAnb($ang($vec('N', 'S'), $vec('N', 'A')), $ang($vec('N', 'S'), $vec('N', 'B'))),
            'SN_GoMe' => fn () => $lines($vec('S', 'N'), $vec('Go', 'Me')),
            'FMA' => fn () => $lines($vec('Po', 'Or'), $vec('Go', 'Me')),
            'IMPA' => fn () => $ang($vec('L1a', 'L1t'), $vec('Me', 'Go')),
            'U1_SN' => fn () => $ang($vec('U1a', 'U1t'), $vec('N', 'S')),
            'INTERINC' => fn () => $ang($vec('U1t', 'U1a'), $vec('L1t', 'L1a')),
            'PP_SN' => fn () => $lines($vec('S', 'N'), $vec('PNS', 'ANS')),
        ];

        $out = [];
        foreach (self::MEASURES as $key => [$name, $mean, $sd, $unit, $needs, $low, $high]) {
            if (array_diff($needs, array_keys($p))) {
                continue;
            }
            $v = $calc[$key]();
            if ($v === null) {
                continue;
            }
            $v = round($v, 1);
            $z = ($v - $mean) / $sd;
            $out[$key] = ['name' => $name, 'value' => $v, 'unit' => $unit, 'mean' => $mean, 'sd' => $sd,
                'flag' => $z < -1 ? 'low' : ($z > 1 ? 'high' : 'normal'),
                'reading' => $z < -1 ? $low : ($z > 1 ? $high : 'dentro da faixa')];
        }

        return $out;
    }

    private static function signedAnb(?float $sna, ?float $snb): ?float
    {
        return $sna === null || $snb === null ? null : $sna - $snb;
    }

    /**
     * Valida pontos recebidos do navegador. Retorna [pontos, erro].
     *
     * @return array{0: array, 1: ?string}
     */
    public static function normalize(mixed $in, int $w, int $h): array
    {
        if (! is_array($in)) {
            return [[], 'Pontos em formato inválido.'];
        }
        $out = [];
        foreach ($in as $k => $xy) {
            if (! is_string($k) || ! isset(self::LANDMARKS[$k])) {
                return [[], 'Ponto desconhecido.'];
            }
            $x = is_array($xy) ? ($xy[0] ?? null) : null;
            $y = is_array($xy) ? ($xy[1] ?? null) : null;
            if (! is_numeric($x) || ! is_numeric($y) || $x < 0 || $y < 0 || $x > $w || $y > $h) {
                return [[], 'Ponto '.self::LANDMARKS[$k][0].' fora da imagem.'];
            }
            $out[$k] = [round((float) $x, 1), round((float) $y, 1)];
        }

        return [$out, null];
    }

    // Resumo compacto para a consolidação da fase (GPT): só medidas e leitura, sem coordenadas.
    public static function forPhase(array $measures, int $version, int $points): array
    {
        return [
            'analysis' => self::VERSION, 'version' => $version, 'landmarks_marked' => $points, 'marked_by' => 'profissional',
            'measures' => array_values(array_map(fn ($m) => ['name' => $m['name'], 'value' => $m['value'].$m['unit'],
                'reference' => $m['mean'].' ± '.$m['sd'].$m['unit'], 'reading' => $m['reading']], $measures)),
        ];
    }
}
