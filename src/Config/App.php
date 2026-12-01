<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Config;

use MiniPassageiros\Api\Config\Production;

class App
{
    /**
     * Carrega as variáveis de ambiente
     */
    public static function loadEnvironment(): void
    {
        $projectRoot = dirname(__DIR__, 2);
        $apiRoot = $projectRoot . '/api';
        if (class_exists(\Dotenv\Dotenv::class)) {
            if (is_file($apiRoot . '/.env')) {
                \Dotenv\Dotenv::createImmutable($apiRoot)->safeLoad();
            }
            if (is_file($projectRoot . '/.env')) {
                \Dotenv\Dotenv::createImmutable($projectRoot)->safeLoad();
            }
        }

        if (!getenv('APP_ENV')) {
            putenv('APP_ENV=production');
        }
    }

    /**
     * Obtém a configuração da aplicação
     */
    public static function getConfig(): array
    {
        // Usa configurações fixas do servidor de produção
        return Production::getAppConfig();
    }

    /**
     * Configura o timezone da aplicação
     */
    public static function setTimezone(): void
    {
        $config = self::getConfig();
        $tz = isset($config['app']['timezone']) ? trim((string) $config['app']['timezone']) : '';
        $tz = $tz !== '' ? $tz : 'UTC';
        try {
            new \DateTimeZone($tz);
            date_default_timezone_set($tz);
        } catch (\Throwable $e) {
            date_default_timezone_set('UTC');
        }
    }

    /**
     * Alinha cookie e GC da sessão PHP ao TTL do JWT (antes de session_start).
     */
    public static function configureSession(): void
    {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }

        $config = self::getConfig();
        $lifetime = (int) ($config['session']['lifetime'] ?? $config['jwt']['expiration'] ?? 3600);
        if ($lifetime <= 0) {
            $lifetime = 3600;
        }

        ini_set('session.gc_maxlifetime', (string) $lifetime);

        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');

        session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Configura o tratamento de erros
     */
    public static function setErrorHandling(): void
    {
        $config = self::getConfig();
        
        if ($config['app']['debug']) {
            error_reporting(E_ALL);
            ini_set('display_errors', '1');
        } else {
            error_reporting(0);
            ini_set('display_errors', '0');
        }
    }
}
