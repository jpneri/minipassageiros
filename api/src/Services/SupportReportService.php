<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Services;

use Doctrine\DBAL\Connection;
use Exception;
use Twig\Environment;

final class SupportReportService
{
    private const VALID_TYPES = ['bug', 'broken', 'suggestion', 'other'];

    private const MAX_SUBJECT_LEN = 120;

    private const MAX_DESC_LEN = 2000;

    private const MAX_PAGE_URL_LEN = 2048;

    private const MAX_REPORTS_PER_USER_HOUR = 5;

    private const MAX_REPORTS_PER_IP_HOUR = 10;

    private Connection $db;

    private Environment $twig;

    public function __construct(Connection $db, Environment $twig)
    {
        $this->db = $db;
        $this->twig = $twig;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array{referencia: string, tipo: string, id: int}
     */
    public function submit(
        int $userId,
        ?int $geridoPorTutorId,
        string $requestIp,
        array $payload
    ): array {
        if ($userId <= 0) {
            throw new Exception('Utilizador não autenticado.', 401);
        }

        $tipo = strtolower(trim((string) ($payload['tipo'] ?? '')));
        if (!in_array($tipo, self::VALID_TYPES, true)) {
            throw new Exception('Tipo de reporte inválido.', 400);
        }

        $assunto = trim((string) ($payload['assunto'] ?? ''));
        $descricao = trim((string) ($payload['descricao'] ?? ''));
        $paginaUrl = trim((string) ($payload['pagina_url'] ?? $payload['paginaUrl'] ?? ''));

        if ($assunto === '' || $descricao === '') {
            throw new Exception('Assunto e descrição são obrigatórios.', 400);
        }

        if (mb_strlen($assunto) > self::MAX_SUBJECT_LEN) {
            throw new Exception('Assunto demasiado longo (máx. ' . self::MAX_SUBJECT_LEN . ' caracteres).', 400);
        }

        if (mb_strlen($descricao) > self::MAX_DESC_LEN) {
            throw new Exception('Descrição demasiado longa (máx. ' . self::MAX_DESC_LEN . ' caracteres).', 400);
        }

        if ($paginaUrl !== '' && mb_strlen($paginaUrl) > self::MAX_PAGE_URL_LEN) {
            $paginaUrl = mb_substr($paginaUrl, 0, self::MAX_PAGE_URL_LEN);
        }

        $this->assertNotRateLimited($userId, $requestIp);

        $contexto = $this->buildContext($userId, $geridoPorTutorId);

        $this->db->beginTransaction();
        try {
            $this->db->insert('support_reports', [
                'usuario_id' => $userId,
                'tipo' => $tipo,
                'assunto' => $assunto,
                'descricao' => $descricao,
                'pagina_url' => $paginaUrl !== '' ? $paginaUrl : null,
                'contexto_json' => '{}',
                'request_ip' => $requestIp !== '' ? $requestIp : null,
                'criado_em' => date('Y-m-d H:i:s'),
            ]);

            $reportId = (int) $this->db->lastInsertId();
            if ($reportId <= 0) {
                $reportId = (int) $this->db->fetchOne('SELECT LAST_INSERT_ID()');
            }
            if ($reportId <= 0) {
                throw new Exception('Não foi possível registar o reporte.', 500);
            }

            $referencia = $this->formatReferencia($reportId);
            $contexto['referencia'] = $referencia;
            $contextoJson = json_encode($contexto, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($contextoJson === false) {
                $contextoJson = json_encode(['referencia' => $referencia], JSON_UNESCAPED_UNICODE);
            }

            $this->db->update('support_reports', [
                'referencia' => $referencia,
                'contexto_json' => $contextoJson,
            ], ['id' => $reportId]);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            if ($e instanceof Exception) {
                throw $e;
            }
            throw new Exception('Não foi possível registar o reporte.', 500);
        }

        $reportRow = [
            'id' => $reportId,
            'referencia' => $referencia,
            'tipo' => $tipo,
            'tipo_label' => $this->tipoLabel($tipo),
            'assunto' => $assunto,
            'descricao' => $descricao,
            'pagina_url' => $paginaUrl,
            'criado_em' => date('Y-m-d H:i:s'),
            'request_ip' => $requestIp,
            'usuario_id' => $userId,
        ];

        $mailer = new NotificationEmailService($this->db, $this->twig);
        $mailer->enviarReporteSuporteEquipa($reportRow, $contexto);
        $mailer->enviarConfirmacaoReporteUtilizador($userId, $referencia, $assunto, $this->tipoLabel($tipo));

        return [
            'referencia' => $referencia,
            'tipo' => $tipo,
            'id' => $reportId,
        ];
    }

    public function formatReferencia(int $id): string
    {
        return 'MP-' . str_pad((string) max(0, $id), 6, '0', STR_PAD_LEFT);
    }

    public function tipoLabel(string $tipo): string
    {
        return match ($tipo) {
            'bug' => 'Bug',
            'broken' => 'Não funciona',
            'suggestion' => 'Sugestão',
            'other' => 'Outro',
            default => ucfirst($tipo),
        };
    }

    private function assertNotRateLimited(int $userId, string $requestIp): void
    {
        try {
            $countUser = (int) $this->db->fetchOne(
                'SELECT COUNT(*)
                 FROM support_reports
                 WHERE usuario_id = ?
                   AND criado_em >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
                [$userId]
            );
            if ($countUser >= self::MAX_REPORTS_PER_USER_HOUR) {
                throw new Exception('Limite de reportes atingido. Tenta novamente dentro de uma hora.', 429);
            }

            if ($requestIp !== '') {
                $countIp = (int) $this->db->fetchOne(
                    'SELECT COUNT(*)
                     FROM support_reports
                     WHERE request_ip = ?
                       AND criado_em >= DATE_SUB(NOW(), INTERVAL 1 HOUR)',
                    [$requestIp]
                );
                if ($countIp >= self::MAX_REPORTS_PER_IP_HOUR) {
                    throw new Exception('Limite de reportes atingido. Tenta novamente dentro de uma hora.', 429);
                }
            }
        } catch (Exception $e) {
            if ((int) $e->getCode() === 429) {
                throw $e;
            }
            throw new Exception('Não foi possível processar o reporte neste momento.', 503);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildContext(int $userId, ?int $geridoPorTutorId): array
    {
        $user = $this->db->fetchAssociative(
            'SELECT id, nome_completo, email, tipo_usuario, codigo_unico, tutor_id
             FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1',
            [$userId]
        );
        if ($user === false) {
            throw new Exception('Utilizador não encontrado.', 404);
        }

        $tipo = strtolower((string) ($user['tipo_usuario'] ?? ''));
        $context = [
            'usuario_id' => $userId,
            'nome' => (string) ($user['nome_completo'] ?? ''),
            'email' => (string) ($user['email'] ?? ''),
            'tipo_usuario' => $tipo,
            'tipo_label' => match ($tipo) {
                'professor' => 'Professor',
                'tutor' => 'Tutor',
                'aluno', 'estudante' => 'Aluno',
                default => $tipo !== '' ? ucfirst($tipo) : 'Utilizador',
            },
            'codigo_unico' => (string) ($user['codigo_unico'] ?? ''),
        ];

        $tutorId = ($geridoPorTutorId !== null && $geridoPorTutorId > 0)
            ? $geridoPorTutorId
            : (isset($user['tutor_id']) ? (int) $user['tutor_id'] : 0);

        if ($tutorId > 0) {
            $tutor = $this->db->fetchAssociative(
                'SELECT id, nome_completo, email, codigo_unico
                 FROM usuarios WHERE id = ? AND ativo = 1 LIMIT 1',
                [$tutorId]
            );
            if ($tutor !== false) {
                $context['tutor'] = [
                    'id' => (int) $tutor['id'],
                    'nome' => (string) ($tutor['nome_completo'] ?? ''),
                    'email' => (string) ($tutor['email'] ?? ''),
                    'codigo_unico' => (string) ($tutor['codigo_unico'] ?? ''),
                ];
            }

            try {
                $perfil = $this->db->fetchAssociative(
                    'SELECT pc.nome, pc.ciclo_escolar, pc.avatar
                     FROM perfis_crianca pc
                     WHERE pc.usuario_id = ? AND pc.ativo = 1 LIMIT 1',
                    [$userId]
                );
                if ($perfil !== false) {
                    $context['perfil'] = [
                        'nome' => (string) ($perfil['nome'] ?? ''),
                        'ciclo_escolar' => (string) ($perfil['ciclo_escolar'] ?? ''),
                        'avatar' => (string) ($perfil['avatar'] ?? ''),
                    ];
                }
            } catch (\Throwable $e) {
            }
        }

        return $context;
    }
}
