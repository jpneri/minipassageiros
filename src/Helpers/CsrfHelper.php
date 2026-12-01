<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Helpers;

/**
 * Token CSRF baseado em sessão PHP (portal web).
 */
final class CsrfHelper
{
    private const SESSION_KEY = '_mp_csrf_token';

    public static function ensureSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    public static function getToken(): string
    {
        self::ensureSession();
        if (empty($_SESSION[self::SESSION_KEY]) || !is_string($_SESSION[self::SESSION_KEY])) {
            $_SESSION[self::SESSION_KEY] = bin2hex(random_bytes(32));
        }

        return $_SESSION[self::SESSION_KEY];
    }

    public static function validate(?string $submitted): bool
    {
        self::ensureSession();
        $expected = $_SESSION[self::SESSION_KEY] ?? '';
        if (!is_string($expected) || $expected === '' || $submitted === null || $submitted === '') {
            return false;
        }

        return hash_equals($expected, $submitted);
    }

    public static function inputField(): string
    {
        $token = htmlspecialchars(self::getToken(), ENT_QUOTES, 'UTF-8');

        return '<input type="hidden" name="_csrf" value="' . $token . '">';
    }
}
