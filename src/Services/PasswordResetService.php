<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\App;
use MiniPassageiros\Api\Helpers\PasswordPolicyHelper;
use Respect\Validation\Validator as v;
use Twig\Environment;

final class PasswordResetService
{
    private const TOKEN_TTL_MINUTES = 60;
    private const MAX_REQUESTS_PER_30_MIN = 3;
    private const MAX_REQUESTS_PER_HOUR = 8;
    private const ELIGIBLE_TYPES = ['tutor', 'professor', 'admin'];

    private Connection $db;
    private Environment $twig;

    public function __construct(Connection $db, Environment $twig)
    {
        $this->db = $db;
        $this->twig = $twig;
    }

    /**
     * Pedido de recuperação — resposta sempre genérica para o cliente.
     */
    public function requestReset(string $email, ?string $requestIp = null): void
    {
        $email = trim($email);
        if ($email === '' || !v::email()->validate($email)) {
            $this->logResetEvent('invalid_email', $email);

            return;
        }

        $user = $this->db->fetchAssociative(
            'SELECT id, nome_completo, email, senha_hash, tipo_usuario, ativo FROM usuarios WHERE email = ? LIMIT 1',
            [$email]
        );

        if (!$user) {
            $this->logResetEvent('user_not_found', $email);

            return;
        }

        if (!$this->isEligibleUser($user)) {
            $tipo = strtolower((string) ($user['tipo_usuario'] ?? ''));
            $this->logResetEvent('ineligible', $email, 'tipo=' . $tipo);

            return;
        }

        if ($this->isRateLimited($email)) {
            return;
        }

        $userId = (int) $user['id'];
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $expiresAt = (new \DateTimeImmutable('+' . self::TOKEN_TTL_MINUTES . ' minutes'))->format('Y-m-d H:i:s');

        $this->db->beginTransaction();
        try {
            $this->invalidatePendingTokens($userId);
            $this->db->insert('password_reset_tokens', [
                'usuario_id' => $userId,
                'token_hash' => $tokenHash,
                'expires_at' => $expiresAt,
                'request_ip' => $requestIp !== null && $requestIp !== '' ? substr($requestIp, 0, 45) : null,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $this->logResetEvent('db_error', $email, $e->getMessage());

            return;
        }

        $resetUrl = $this->buildResetUrl($rawToken);
        $emailService = new NotificationEmailService($this->db, $this->twig);
        $result = $emailService->enviarRecuperacaoPalavraPasse($userId, $resetUrl);

        if (empty($result['ok'])) {
            try {
                $this->db->delete('password_reset_tokens', ['token_hash' => $tokenHash]);
            } catch (\Throwable $e) {
                $this->logResetEvent('cleanup_failed', $email, $e->getMessage());
            }

            $detail = (string) ($result['mensagem'] ?? 'envio falhou');
            if (!$this->isMailTransportConfigured()) {
                $detail .= ' (MAIL_HOST não configurado — defina SMTP em api/.env ou .env)';
            }
            $this->logResetEvent('email_failed', $email, $detail);

            return;
        }

        $this->logResetEvent('success', $email);
    }

    /**
     * Valida se o token de reset ainda pode ser usado (não usado, não expirado, utilizador elegível).
     */
    public function validateResetToken(string $rawToken): bool
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            return false;
        }

        $tokenHash = hash('sha256', $rawToken);

        try {
            $row = $this->db->fetchAssociative(
                'SELECT prt.id, u.senha_hash, u.tipo_usuario, u.ativo
                 FROM password_reset_tokens prt
                 INNER JOIN usuarios u ON u.id = prt.usuario_id
                 WHERE prt.token_hash = ?
                   AND prt.used_at IS NULL
                   AND prt.expires_at > NOW()
                 LIMIT 1',
                [$tokenHash]
            );

            if ($row === false) {
                return false;
            }

            return $this->isEligibleUser([
                'senha_hash' => $row['senha_hash'],
                'tipo_usuario' => $row['tipo_usuario'],
                'ativo' => $row['ativo'],
            ]);
        } catch (\Throwable $e) {
            $this->logResetEvent('validate_failed', '', $e->getMessage());

            return false;
        }
    }

    /**
     * @throws \Exception
     */
    public function resetPassword(string $rawToken, string $senha, string $confirmarSenha): void
    {
        $rawToken = trim($rawToken);
        if ($rawToken === '') {
            throw new \Exception('Link inválido ou expirado.', 400);
        }

        if ($senha !== $confirmarSenha) {
            throw new \Exception('A confirmação não coincide com a nova palavra-passe.', 400);
        }

        if (!PasswordPolicyHelper::isValid($senha)) {
            throw new \Exception(PasswordPolicyHelper::validationMessage(), 400);
        }

        $tokenHash = hash('sha256', $rawToken);
        $row = $this->db->fetchAssociative(
            'SELECT prt.id, prt.usuario_id,
                    u.senha_hash, u.tipo_usuario, u.ativo
             FROM password_reset_tokens prt
             INNER JOIN usuarios u ON u.id = prt.usuario_id
             WHERE prt.token_hash = ?
               AND prt.used_at IS NULL
               AND prt.expires_at > NOW()
             LIMIT 1',
            [$tokenHash]
        );

        if ($row === false) {
            throw new \Exception('Link inválido ou expirado.', 400);
        }

        $user = [
            'id' => $row['usuario_id'],
            'senha_hash' => $row['senha_hash'],
            'tipo_usuario' => $row['tipo_usuario'],
            'ativo' => $row['ativo'],
        ];

        if (!$this->isEligibleUser($user)) {
            throw new \Exception('Link inválido ou expirado.', 400);
        }

        $userId = (int) $row['usuario_id'];
        $senhaHash = PasswordPolicyHelper::hashPassword($senha);

        $this->db->beginTransaction();
        try {
            $this->db->update('usuarios', [
                'senha_hash' => $senhaHash,
                'atualizado_em' => date('Y-m-d H:i:s'),
            ], ['id' => $userId]);

            $this->db->update('password_reset_tokens', [
                'used_at' => date('Y-m-d H:i:s'),
            ], ['id' => (int) $row['id']]);

            $this->invalidatePendingTokens($userId);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $user
     */
    public function isEligibleUser(array $user): bool
    {
        if (empty($user['ativo'])) {
            return false;
        }

        $hash = (string) ($user['senha_hash'] ?? '');
        if ($hash === '' || $hash === '!') {
            return false;
        }

        $tipo = strtolower((string) ($user['tipo_usuario'] ?? ''));

        return in_array($tipo, self::ELIGIBLE_TYPES, true);
    }

    private function isRateLimited(string $email): bool
    {
        try {
            $count30Min = $this->countRecentResetRequests($email, 30);
            if ($count30Min >= self::MAX_REQUESTS_PER_30_MIN) {
                $this->logResetEvent('rate_limited_30min', $email, 'count=' . $count30Min);

                return true;
            }

            $countHour = $this->countRecentResetRequests($email, 60);
            if ($countHour >= self::MAX_REQUESTS_PER_HOUR) {
                $this->logResetEvent('rate_limited_hour', $email, 'count=' . $countHour);

                return true;
            }

            return false;
        } catch (\Throwable $e) {
            $this->logResetEvent('rate_limit_check_failed', $email, $e->getMessage());

            return true;
        }
    }

    private function countRecentResetRequests(string $email, int $minutes): int
    {
        return (int) $this->db->fetchOne(
            'SELECT COUNT(*)
             FROM password_reset_tokens prt
             INNER JOIN usuarios u ON u.id = prt.usuario_id
             WHERE u.email = ?
               AND prt.created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE)',
            [$email, $minutes]
        );
    }

    private function invalidatePendingTokens(int $userId): void
    {
        $this->db->executeStatement(
            'UPDATE password_reset_tokens
             SET used_at = NOW()
             WHERE usuario_id = ? AND used_at IS NULL',
            [$userId]
        );
    }

    private function buildResetUrl(string $rawToken): string
    {
        $config = App::getConfig();
        $appUrl = rtrim((string) ($config['app']['url'] ?? ''), '/');
        $baseUrl = $appUrl !== '' ? $appUrl : MP_APP_URL;

        return $baseUrl . '/redefinir-palavra-passe?token=' . rawurlencode($rawToken);
    }

    private function isMailTransportConfigured(): bool
    {
        return trim((string) (getenv('MAIL_HOST') ?: '')) !== '';
    }

    private function logResetEvent(string $reason, string $email, ?string $detail = null): void
    {
        $message = '[password-reset] reason=' . $reason . ' email=' . $this->maskEmail($email);
        if ($detail !== null && $detail !== '') {
            $message .= ' detail=' . $detail;
        }
        error_log($message);
    }

    private function maskEmail(string $email): string
    {
        $email = trim($email);
        if ($email === '' || strpos($email, '@') === false) {
            return '(invalid)';
        }

        [$local, $domain] = explode('@', $email, 2);
        if ($local === '') {
            return '*@' . $domain;
        }

        $visible = substr($local, 0, 1);
        if (strlen($local) > 1) {
            $visible .= '***';
        }

        return $visible . '@' . $domain;
    }
}
