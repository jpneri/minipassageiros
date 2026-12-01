<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

final class PasswordPolicyHelper
{
    /**
     * @return array{len: bool, upper: bool, lower: bool, number: bool, symbol: bool}
     */
    public static function checks(string $senha): array
    {
        return [
            'len' => strlen($senha) >= 8,
            'upper' => (bool) preg_match('/[A-Z]/', $senha),
            'lower' => (bool) preg_match('/[a-z]/', $senha),
            'number' => (bool) preg_match('/[0-9]/', $senha),
            'symbol' => (bool) preg_match('/[^A-Za-z0-9]/', $senha),
        ];
    }

    public static function isValid(string $senha): bool
    {
        $checks = self::checks($senha);

        return $checks['len']
            && $checks['upper']
            && $checks['lower']
            && $checks['number']
            && $checks['symbol'];
    }

    public static function validationMessage(): string
    {
        return 'A palavra-passe deve ter 8+ caracteres, letra maiúscula, letra minúscula, número e símbolo.';
    }

    public static function hashPassword(string $plainPassword): string
    {
        return password_hash($plainPassword, PASSWORD_DEFAULT);
    }
}
