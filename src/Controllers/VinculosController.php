<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;

class VinculosController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /vinculos/professores - Lista os professores vinculados a um aluno
     */
    public function getProfessores(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'aluno') {
                return $this->errorResponse($response, 'Acesso negado. Apenas alunos podem acessar esta rota.', 403);
            }

            $sql = "
                SELECT v.id, v.status, v.criado_em, v.atualizado_em,
                       u.id as professor_id, u.nome_completo, u.email, u.codigo_unico,
                       pp.disciplinas_ensinadas, e.nome as escola_nome
                FROM vinculos_tutor_aprendiz v
                INNER JOIN usuarios u ON v.professor_id = u.id
                LEFT JOIN perfis_professores pp ON u.id = pp.usuario_id
                LEFT JOIN escolas e ON u.escola_id = e.id
                WHERE v.aluno_id = ? AND v.status = 'ativo'
                ORDER BY u.nome_completo
            ";

            $professores = $this->db->fetchAllAssociative($sql, [$userId]);

            return $this->successResponse($response, [
                'professores' => $professores
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /vinculos/alunos - Lista os alunos vinculados a um professor
     */
    public function getAlunos(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            $sql = "
                SELECT v.id, v.status, v.criado_em, v.atualizado_em,
                       u.id as aluno_id, u.nome_completo, u.email, u.codigo_unico,
                       pa.data_nascimento, e.nome as escola_nome
                FROM vinculos_tutor_aprendiz v
                INNER JOIN usuarios u ON v.aluno_id = u.id
                LEFT JOIN perfis_alunos pa ON u.id = pa.usuario_id
                LEFT JOIN escolas e ON u.escola_id = e.id
                WHERE v.professor_id = ? AND v.status = 'ativo'
                ORDER BY u.nome_completo
            ";

            $alunos = $this->db->fetchAllAssociative($sql, [$userId]);

            return $this->successResponse($response, [
                'alunos' => $alunos
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /vinculos/solicitar - Envia um pedido de vínculo
     */
    public function solicitarVinculo(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $data = $request->getParsedBody();

            if (empty($data['codigo_unico'])) {
                return $this->errorResponse($response, 'Código único é obrigatório', 400);
            }

            // Busca o usuário pelo código único
            $usuarioAlvo = $this->db->fetchAssociative(
                'SELECT id, tipo_usuario, nome_completo FROM usuarios WHERE codigo_unico = ? AND ativo = 1',
                [$data['codigo_unico']]
            );

            if (!$usuarioAlvo) {
                return $this->errorResponse($response, 'Utilizador não encontrado', 404);
            }

            // Verifica se não está tentando se vincular a si mesmo
            if ($usuarioAlvo['id'] == $userId) {
                return $this->errorResponse($response, 'Não é possível se vincular a si mesmo', 400);
            }

            // Define professor e aluno baseado no tipo de usuário
            $professorId = null;
            $alunoId = null;

            if ($tipoUsuario === 'professor' && $usuarioAlvo['tipo_usuario'] === 'aluno') {
                $professorId = $userId;
                $alunoId = $usuarioAlvo['id'];
            } elseif ($tipoUsuario === 'aluno' && $usuarioAlvo['tipo_usuario'] === 'professor') {
                $professorId = $usuarioAlvo['id'];
                $alunoId = $userId;
            } else {
                return $this->errorResponse($response, 'Apenas professores podem se vincular a alunos e vice-versa', 400);
            }

            // Verifica se já existe um vínculo
            $vinculoExistente = $this->db->fetchAssociative(
                'SELECT id, status FROM vinculos_tutor_aprendiz WHERE professor_id = ? AND aluno_id = ?',
                [$professorId, $alunoId]
            );

            if ($vinculoExistente) {
                if ($vinculoExistente['status'] === 'pendente') {
                    return $this->errorResponse($response, 'Já existe um pedido de vínculo pendente', 400);
                } elseif ($vinculoExistente['status'] === 'ativo') {
                    return $this->errorResponse($response, 'Vínculo já existe e está ativo', 400);
                }
            }

            // Cria o pedido de vínculo
            $this->db->insert('vinculos_tutor_aprendiz', [
                'professor_id' => $professorId,
                'aluno_id' => $alunoId,
                'status' => 'pendente'
            ]);

            $vinculoId = $this->db->lastInsertId();

            // Cria notificação
            $this->criarNotificacao(
                $alunoId,
                'novo_pedido_vinculo',
                "Novo pedido de vínculo de {$usuarioAlvo['nome_completo']}",
                "/vinculos"
            );

            return $this->successResponse($response, [
                'message' => 'Pedido de vínculo enviado com sucesso',
                'vinculo_id' => $vinculoId
            ], 201);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /vinculos/:id/aceitar - Aceita um pedido de vínculo
     */
    public function aceitarVinculo(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $vinculoId = (int) $args['id'];

            // Busca o vínculo
            $vinculo = $this->db->fetchAssociative(
                'SELECT * FROM vinculos_tutor_aprendiz WHERE id = ?',
                [$vinculoId]
            );

            if (!$vinculo) {
                return $this->errorResponse($response, 'Vínculo não encontrado', 404);
            }

            // Verifica se o usuário pode aceitar este vínculo
            if ($vinculo['aluno_id'] != $userId && $vinculo['professor_id'] != $userId) {
                return $this->errorResponse($response, 'Acesso negado', 403);
            }

            if ($vinculo['status'] !== 'pendente') {
                return $this->errorResponse($response, 'Este vínculo não está pendente', 400);
            }

            // Atualiza o status do vínculo
            $this->db->update('vinculos_tutor_aprendiz', 
                ['status' => 'ativo'], 
                ['id' => $vinculoId]
            );

            // Cria notificação para o outro usuário
            $outroUsuarioId = $vinculo['aluno_id'] == $userId ? $vinculo['professor_id'] : $vinculo['aluno_id'];
            $this->criarNotificacao(
                $outroUsuarioId,
                'vinculo_aceito',
                'Seu pedido de vínculo foi aceito',
                "/vinculos"
            );

            return $this->successResponse($response, [
                'message' => 'Vínculo aceito com sucesso'
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /vinculos/:id - Remove um vínculo
     */
    public function removerVinculo(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $vinculoId = (int) $args['id'];

            // Busca o vínculo
            $vinculo = $this->db->fetchAssociative(
                'SELECT * FROM vinculos_tutor_aprendiz WHERE id = ?',
                [$vinculoId]
            );

            if (!$vinculo) {
                return $this->errorResponse($response, 'Vínculo não encontrado', 404);
            }

            // Verifica se o usuário pode remover este vínculo
            if ($vinculo['aluno_id'] != $userId && $vinculo['professor_id'] != $userId) {
                return $this->errorResponse($response, 'Acesso negado', 403);
            }

            // Remove o vínculo
            $this->db->delete('vinculos_tutor_aprendiz', ['id' => $vinculoId]);

            return $this->successResponse($response, [
                'message' => 'Vínculo removido com sucesso'
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Cria uma notificação
     */
    private function criarNotificacao(int $destinatarioId, string $tipo, string $mensagem, string $link = null): void
    {
        // Jun 2026: prefs de notificação são do tutor para alunos-criança.
        if (!PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($this->db, $destinatarioId, $tipo)) {
            return;
        }
        NotificacaoHelper::inserirNotificacaoValidada($this->db, [
            'destinatario_id' => $destinatarioId,
            'tipo_notificacao' => $tipo,
            'mensagem' => $mensagem,
            'link_relacionado' => $link,
            'lida' => false
        ]);
    }

    /**
     * Cria uma resposta de sucesso
     */
    private function successResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data
        ]));
        
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * Cria uma resposta de erro
     */
    private function errorResponse(Response $response, string $message, int $statusCode = 500): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => [
                'message' => $message,
                'code' => $statusCode
            ]
        ]));
        
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }
}
