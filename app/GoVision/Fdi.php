<?php

namespace App\GoVision;

// Numeração FDI/ISO 3950 (auditoria G02): permanentes nos quadrantes 1–4 com
// posições 1–8; decíduos nos quadrantes 5–8 com posições 1–5. Regra única para
// modelo, relatório, revisão e integração.
final class Fdi
{
    public static function valid(mixed $t): bool
    {
        return is_string($t) && preg_match('/^(?:[1-4][1-8]|[5-8][1-5])$/D', $t) === 1;
    }

    public static function normalize(mixed $t): ?string
    {
        $t = is_string($t) ? trim($t) : (is_int($t) ? (string) $t : null);

        return self::valid($t) ? $t : null;
    }

    public static function deciduous(string $t): bool
    {
        return $t[0] >= '5';
    }
}
