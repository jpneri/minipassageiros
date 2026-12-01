<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Helpers\EmailEnderecoResolver;
use Twig\Environment;

final class NotificationEmailTriggerService
{
    private Connection $db;
    private NotificationEmailService $emailService;
    private EmailEnderecoResolver $resolver;
    private int $minIntervalMinutes;
    /** @var array<string, bool> */
    private array $emailLogColumns = [];

    public function __construct(Connection $db, Environment $twig, int $minIntervalMinutes = 60)
    {
        $this->db = $db;
        $this->emailService = new NotificationEmailService($db, $twig);
        $this->resolver = new EmailEnderecoResolver($db);
        $intervalFromEnv = (int) (getenv('NOTIFICATION_EMAIL_MIN_INTERVAL_MINUTES') ?: 0);
        $interval = $intervalFromEnv > 0 ? $intervalFromEnv : $minIntervalMinutes;
        $this->minIntervalMinutes = max(1, $interval);
    }

    public function onCreated(int $notificacaoId, int $destinatarioId): array
    {
        return $this->dispatch($notificacaoId, $destinatarioId, false);
    }

    public function onUpdated(int $notificacaoId, int $destinatarioId): array
    {
        return $this->dispatch($notificacaoId, $destinatarioId, true);
    }

    private function dispatch(int $notificacaoId, int $destinatarioId, bool $isUpdate): array
    {
        if ($notificacaoId <= 0 || $destinatarioId <= 0) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Parâmetros inválidos para gatilho.'];
        }

        $meta = $this->fetchNotificacaoMeta($notificacaoId, $destinatarioId);
        if ($meta === null) {
            return ['ok' => false, 'status' => 'erro', 'mensagem' => 'Notificação não encontrada para gatilho.'];
        }
        $tipoNotificacao = (string) ($meta['tipo_notificacao'] ?? '');
        $payloadHashAtual = $this->buildPayloadHash($meta);

        if (!$this->hasEmailLogTable()) {
            return $this->emailService->enviarNotificacaoParaUsuario($notificacaoId, $destinatarioId);
        }

        $lastSentAt = $this->lastSentAt($notificacaoId, $destinatarioId);
        $lastPayloadHash = $this->lastPayloadHash($notificacaoId, $destinatarioId);
        if ($lastSentAt !== null) {
            if (!$isUpdate) {
                $this->registrarIgnorado($notificacaoId, $destinatarioId, 'Gatilho ignorado: e-mail já enviado para esta notificação.');
                return ['ok' => false, 'status' => 'ignorado', 'mensagem' => 'E-mail já enviado para esta notificação.'];
            }
            if ($tipoNotificacao === 'novas_atividades_ano_letivo' && $lastPayloadHash !== null && $lastPayloadHash === $payloadHashAtual) {
                $this->registrarIgnorado($notificacaoId, $destinatarioId, 'Gatilho ignorado: payload sem alteração relevante.');
                return [
                    'ok' => false,
                    'status' => 'ignorado',
                    'mensagem' => 'Reenvio ignorado: conteúdo inalterado.',
                ];
            }
            if ($tipoNotificacao !== 'novas_atividades_ano_letivo' && !$this->shouldAlwaysSend($tipoNotificacao)) {
                $minutes = (int) floor((time() - strtotime($lastSentAt)) / 60);
                if ($minutes < $this->minIntervalMinutes) {
                    $this->registrarIgnorado(
                        $notificacaoId,
                        $destinatarioId,
                        'Gatilho ignorado: intervalo mínimo entre reenvios ainda não atingido.'
                    );
                    return [
                        'ok' => false,
                        'status' => 'ignorado',
                        'mensagem' => 'Reenvio bloqueado por anti-spam (aguardar intervalo mínimo).',
                    ];
                }
            }
        }

        $result = $this->emailService->enviarNotificacaoParaUsuario($notificacaoId, $destinatarioId);
        if (($result['ok'] ?? false) === true) {
            $this->updateLastSentMeta($notificacaoId, $destinatarioId, $tipoNotificacao, $payloadHashAtual);
        }

        return $result;
    }

    private function shouldAlwaysSend(string $tipoNotificacao): bool
    {
        return in_array($tipoNotificacao, ['resultado_atividade', 'novo_pedido_vinculo', 'vinculo_aceito'], true);
    }

    private function hasEmailLogColumn(string $column): bool
    {
        if (array_key_exists($column, $this->emailLogColumns)) {
            return $this->emailLogColumns[$column];
        }
        try {
            $found = $this->db->fetchOne(
                'SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                ['notificacoes_email_envios', $column]
            );
            $this->emailLogColumns[$column] = ((int) $found) > 0;
        } catch (\Throwable $e) {
            $this->emailLogColumns[$column] = false;
        }
        return $this->emailLogColumns[$column];
    }

    private function fetchNotificacaoMeta(int $notificacaoId, int $destinatarioId): ?array
    {
        try {
            $row = $this->db->fetchAssociative(
                'SELECT id, tipo_notificacao, mensagem, link_relacionado, dados_extra
                 FROM notificacoes WHERE id = ? AND destinatario_id = ? LIMIT 1',
                [$notificacaoId, $destinatarioId]
            );
            return $row === false ? null : $row;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function buildPayloadHash(array $meta): string
    {
        $payload = [
            'tipo_notificacao' => (string) ($meta['tipo_notificacao'] ?? ''),
            'mensagem' => (string) ($meta['mensagem'] ?? ''),
            'link_relacionado' => (string) ($meta['link_relacionado'] ?? ''),
            'dados_extra' => (string) ($meta['dados_extra'] ?? ''),
        ];
        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    private function lastPayloadHash(int $notificacaoId, int $destinatarioId): ?string
    {
        if (!$this->hasEmailLogColumn('payload_hash')) {
            return null;
        }
        try {
            $value = $this->db->fetchOne(
                'SELECT payload_hash FROM notificacoes_email_envios
                 WHERE notificacao_id = ? AND destinatario_id = ? AND status = ?
                 ORDER BY id DESC LIMIT 1',
                [$notificacaoId, $destinatarioId, 'enviado']
            );
            if ($value === false || $value === null || $value === '') {
                return null;
            }
            return (string) $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function updateLastSentMeta(int $notificacaoId, int $destinatarioId, string $tipoNotificacao, string $payloadHash): void
    {
        $set = [];
        $params = [];
        if ($this->hasEmailLogColumn('tipo_notificacao')) {
            $set[] = 'tipo_notificacao = ?';
            $params[] = $tipoNotificacao;
        }
        if ($this->hasEmailLogColumn('payload_hash')) {
            $set[] = 'payload_hash = ?';
            $params[] = $payloadHash;
        }
        if ($set === []) {
            return;
        }
        try {
            $sql = 'UPDATE notificacoes_email_envios SET ' . implode(', ', $set)
                . ' WHERE notificacao_id = ? AND destinatario_id = ? AND status = ? ORDER BY id DESC LIMIT 1';
            $params[] = $notificacaoId;
            $params[] = $destinatarioId;
            $params[] = 'enviado';
            $this->db->executeStatement($sql, $params);
        } catch (\Throwable $e) {
        }
    }

    private function hasEmailLogTable(): bool
    {
        try {
            $this->db->fetchOne('SELECT 1 FROM notificacoes_email_envios LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function lastSentAt(int $notificacaoId, int $destinatarioId): ?string
    {
        try {
            $value = $this->db->fetchOne(
                'SELECT MAX(enviado_em) FROM notificacoes_email_envios
                 WHERE notificacao_id = ? AND destinatario_id = ? AND status = ?',
                [$notificacaoId, $destinatarioId, 'enviado']
            );
            if ($value === false || $value === null || $value === '') {
                return null;
            }
            return (string) $value;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function registrarIgnorado(int $notificacaoId, int $destinatarioId, string $erro): void
    {
        try {
            // Fase 2: o email registado no log deve ser o real (= tutor) quando
            // o destinatário é um aluno-criança, para auditoria coerente com
            // os envios efectivos.
            $email = $this->resolver->emailParaEnvio($destinatarioId);
            $payload = [
                'notificacao_id' => $notificacaoId,
                'destinatario_id' => $destinatarioId,
                'email_destino' => $email,
                'status' => 'ignorado',
                'erro' => $erro,
                'enviado_em' => null,
            ];
            if ($this->hasEmailLogColumn('tipo_notificacao') || $this->hasEmailLogColumn('payload_hash')) {
                $meta = $this->fetchNotificacaoMeta($notificacaoId, $destinatarioId);
                if ($meta !== null) {
                    if ($this->hasEmailLogColumn('tipo_notificacao')) {
                        $payload['tipo_notificacao'] = (string) ($meta['tipo_notificacao'] ?? '');
                    }
                    if ($this->hasEmailLogColumn('payload_hash')) {
                        $payload['payload_hash'] = $this->buildPayloadHash($meta);
                    }
                }
            }
            $this->db->insert('notificacoes_email_envios', $payload);
        } catch (\Throwable $e) {
        }
    }
}

