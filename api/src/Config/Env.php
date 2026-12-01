<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Config;

/**
 * Leitura centralizada de variáveis de ambiente (.env / servidor).
 */
final class Env
{
    public static function get(string $key, ?string $default = null): ?string
    {
        $v = getenv($key);
        if ($v !== false && $v !== '') {
            return (string) $v;
        }
        if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
            return (string) $_ENV[$key];
        }

        return $default;
    }

    public static function getBool(string $key, bool $default = false): bool
    {
        $v = self::get($key);
        if ($v === null) {
            return $default;
        }

        return in_array(strtolower($v), ['1', 'true', 'yes', 'on'], true);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        $v = self::get($key);
        if ($v === null || !is_numeric($v)) {
            return $default;
        }

        return (int) $v;
    }

    public static function isProduction(): bool
    {
        return strtolower((string) (self::get('APP_ENV', 'production') ?? 'production')) === 'production';
    }

    /**
     * Em produção, variáveis obrigatórias não podem estar vazias.
     */
    public static function requireInProduction(string $key): string
    {
        $v = trim((string) (self::get($key) ?? ''));
        if (self::isProduction() && $v === '') {
            throw new \RuntimeException(
                'Variável de ambiente obrigatória em produção não configurada: ' . $key
            );
        }

        return $v;
    }

    /**
     * @return list<string>
     */
    public static function csvList(string $key, string $default = '*'): array
    {
        $raw = trim((string) (self::get($key, $default) ?? $default));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => $s !== ''));
    }
}
