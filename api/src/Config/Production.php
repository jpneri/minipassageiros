<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Config;

/**
 * Configuração da aplicação — valores lidos de .env (sem segredos no código).
 */
class Production
{
    /**
     * Configurações do banco de dados
     *
     * @return array<string, mixed>
     */
    public static function getDatabaseConfig(): array
    {
        $password = Env::isProduction()
            ? Env::requireInProduction('DB_PASSWORD')
            : (Env::get('DB_PASSWORD') ?? '');

        return [
            'dbname' => Env::get('DB_NAME', 'mini_passageiros_db') ?? 'mini_passageiros_db',
            'user' => Env::get('DB_USER', 'root') ?? 'root',
            'password' => $password,
            'host' => Env::get('DB_HOST', '') ?? '',
            'port' => Env::getInt('DB_PORT', 3306),
            'driver' => 'pdo_mysql',
            'charset' => 'utf8mb4',
            'options' => [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci',
            ],
        ];
    }

    /**
     * Configurações da aplicação
     *
     * @return array<string, mixed>
     */
    public static function getAppConfig(): array
    {
        $authLifetime = Env::getInt('JWT_EXPIRATION', 7 * 3600);
        if ($authLifetime < 3600) {
            $authLifetime = 3600;
        }

        $jwtSecret = Env::isProduction()
            ? Env::requireInProduction('JWT_SECRET')
            : (Env::get('JWT_SECRET', 'your-super-secret-jwt-key-change-this-in-production') ?? '');

        if (Env::isProduction()) {
            Env::requireInProduction('CRM_ATIVIDADES_SENHA');
        }

        $corsOrigins = Env::csvList('CORS_ALLOWED_ORIGINS', Env::isProduction() ? '' : '*');
        if ($corsOrigins === []) {
            $corsOrigins = Env::isProduction() ? [] : ['*'];
        }

        return [
            'app' => [
                'name' => Env::get('APP_NAME', 'Mini Passageiros API') ?? 'Mini Passageiros API',
                'version' => Env::get('APP_VERSION', '1.0.0') ?? '1.0.0',
                'environment' => Env::get('APP_ENV', 'production') ?? 'production',
                'debug' => Env::getBool('APP_DEBUG', !Env::isProduction()),
                'timezone' => Env::get('APP_TIMEZONE', 'America/Sao_Paulo') ?? 'America/Sao_Paulo',
                'url' => Env::get('APP_URL', '') ?? '',
            ],
            'session' => [
                'lifetime' => $authLifetime,
            ],
            'jwt' => [
                'secret' => $jwtSecret,
                'algorithm' => Env::get('JWT_ALGORITHM', 'HS256') ?? 'HS256',
                'expiration' => $authLifetime,
                'refresh_before' => Env::getInt('JWT_REFRESH_BEFORE', 30 * 60),
                'max_session_age' => Env::getInt('JWT_MAX_SESSION_AGE', 24 * 3600),
            ],
            'cors' => [
                'allowed_origins' => $corsOrigins,
                'allowed_methods' => Env::csvList(
                    'CORS_ALLOWED_METHODS',
                    'GET,POST,PUT,DELETE,PATCH,OPTIONS'
                ),
                'allowed_headers' => Env::csvList(
                    'CORS_ALLOWED_HEADERS',
                    'Content-Type,Authorization,X-Requested-With'
                ),
            ],
            'upload' => [
                'max_file_size' => Env::getInt('UPLOAD_MAX_SIZE', 10485760),
                'allowed_types' => Env::csvList(
                    'UPLOAD_ALLOWED_TYPES',
                    'pdf,jpg,jpeg,png,mp4,webm'
                ),
                'upload_path' => Env::get('UPLOAD_PATH', __DIR__ . '/../../storage/uploads/') ?? '',
            ],
            'crm' => [
                'atividades_senha' => Env::get('CRM_ATIVIDADES_SENHA', '') ?? '',
            ],
        ];
    }
}
