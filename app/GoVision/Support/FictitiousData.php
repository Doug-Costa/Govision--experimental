<?php

namespace App\GoVision\Support;

// O demonstrador aceita somente dados fictícios (decisão do usuário em 02/12/2026).
// CPF: recusa números com dígitos verificadores válidos (podem ser reais).
// E-mail: somente domínios reservados para teste.
final class FictitiousData
{
    public const EMAIL_DOMAINS = ['exemplo.com.br', 'example.com', 'example.org', 'example.net'];

    public static function digits(?string $v): string
    {
        return preg_replace('/\D+/', '', (string) $v);
    }

    public static function isValidCpf(string $cpf): bool
    {
        $cpf = self::digits($cpf);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }
        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * (($t + 1) - $i);
            }
            if ((int) $cpf[$t] !== ((10 * $sum) % 11) % 10) {
                return false;
            }
        }

        return true;
    }

    public static function isFictitiousEmail(string $email): bool
    {
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : strtolower(substr($email, $at + 1));

        return in_array($domain, self::EMAIL_DOMAINS, true) || str_ends_with($domain, '.test') || str_ends_with($domain, '.invalid');
    }
}
