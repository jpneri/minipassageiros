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
        // Carrega .env da API (api/.env) e, se existir, também .env na raiz do projeto.
        $apiRoot = dirname(__DIR__, 2);
        $projectRoot = dirname($apiRoot);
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
