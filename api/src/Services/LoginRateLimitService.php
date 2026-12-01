<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;

/**
 * Limita tentativas de login por e-mail e IP.
 */
final class LoginRateLimitService
{
    private const MAX_PER_EMAIL_15MIN = 10;
    private const MAX_PER_IP_HOUR = 30;

    public function __construct(private Connection $db)
    {
        $this->ensureTable();
    }

    public function isLimited(string $email, string $ip): bool
    {
        $email = strtolower(trim($email));
        $ip = trim($ip);
        if ($email === '') {
            return false;
        }

        try {
            if ($this->countRecent('email', $email, 15) >= self::MAX_PER_EMAIL_15MIN) {
                return true;
            }
            if ($ip !== '' && $this->countRecent('ip', $ip, 60) >= self::MAX_PER_IP_HOUR) {
                return true;
            }
        } catch (\Throwable) {
            return true;
        }

        return false;
    }

    public function recordAttempt(string $email, string $ip, bool $success): void
    {
        $email = strtolower(trim($email));
        $ip = trim($ip);
        if ($email === '') {
            return;
        }

        try {
            $this->db->insert('login_attempts', [
                'email' => $email,
                'ip_address' => $ip !== '' ? $ip : null,
                'success' => $success ? 1 : 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // Não bloquear login se a tabela falhar
        }
    }

    private function countRecent(string $field, string $value, int $minutes): int
    {
        if ($field === 'email') {
            return (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM login_attempts
                 WHERE email = ? AND success = 0
                   AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)',
                [$value, $minutes]
            );
        }

        return (int) $this->db->fetchOne(
            'SELECT COUNT(*) FROM login_attempts
             WHERE ip_address = ? AND success = 0
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)',
            [$value, $minutes]
        );
    }

    private function ensureTable(): void
    {
        try {
            $this->db->executeStatement(
                'CREATE TABLE IF NOT EXISTS login_attempts (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(255) NOT NULL,
                    ip_address VARCHAR(45) NULL,
                    success TINYINT(1) NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL,
                    INDEX idx_login_attempts_email_created (email, created_at),
                    INDEX idx_login_attempts_ip_created (ip_address, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );
        } catch (\Throwable) {
            // Tabela pode já existir ou sem permissão CREATE — tentativas falham aberto
        }
    }
}
