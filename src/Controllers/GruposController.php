<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class GruposController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /grupos - (Professor) Lista todos os seus grupos
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            $sql = "
                SELECT g.*, 
                       COUNT(ga.aluno_id) as total_alunos
                FROM grupos g
                LEFT JOIN grupo_alunos ga ON g.id = ga.grupo_id
                WHERE g.professor_criador_id = ?
                GROUP BY g.id
                ORDER BY g.criado_em DESC
            ";

            $grupos = $this->db->fetchAllAssociative($sql, [$userId]);

            return $this->successResponse($response, [
                'grupos' => $grupos
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /grupos - (Professor) Cria um novo grupo
     */
    public function criar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem criar grupos.', 403);
            }

            $data = $request->getParsedBody();

            $nomeGrupo = isset($data['nome']) ? trim((string) $data['nome']) : '';
            if ($nomeGrupo === '') {
                return $this->errorResponse($response, 'Nome do grupo é obrigatório', 400);
            }
            $lenNome = function_exists('mb_strlen') ? mb_strlen($nomeGrupo, 'UTF-8') : strlen($nomeGrupo);
            if ($lenNome > 48) {
                return $this->errorResponse($response, 'O nome do grupo não pode exceder 48 caracteres.', 400);
            }
            $data['nome'] = $nomeGrupo;

            $alunosIn = $data['alunos'] ?? [];
            if (!is_array($alunosIn)) {
                return $this->errorResponse($response, 'Lista de alunos inválida', 400);
            }
            $alunosIds = array_values(array_filter(array_map(static function ($id) {
                $n = (int) $id;

                return $n > 0 ? $n : 0;
            }, $alunosIn)));

            $disciplinaId = isset($data['disciplina_id']) ? (int) $data['disciplina_id'] : 0;
            if ($disciplinaId < 0) {
                $disciplinaId = 0;
            }
            if (array_key_exists('disciplina_id', $data)) {
                try {
                    $hasDiscCol = (bool) $this->db->fetchOne(
                        "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'grupos' AND COLUMN_NAME = 'disciplina_id' LIMIT 1"
                    );
                    if (!$hasDiscCol) {
                        $this->db->executeStatement('ALTER TABLE grupos ADD COLUMN disciplina_id INT NULL');
                    }
                } catch (\Throwable $e) {
                }
            }

            $this->db->beginTransaction();

            try {
                $insertGrupo = [
                    'nome' => $data['nome'],
                    'professor_criador_id' => $userId,
                ];
                if (array_key_exists('disciplina_id', $data)) {
                    $insertGrupo['disciplina_id'] = $disciplinaId;
                }
                try {
                    $this->db->insert('grupos', $insertGrupo);
                } catch (\Throwable $e) {
                    $this->db->insert('grupos', [
                        'nome' => $data['nome'],
                        'professor_criador_id' => $userId,
                    ]);
                }

                $grupoId = $this->db->lastInsertId();

                foreach ($alunosIds as $alunoId) {
                    $aluno = $this->db->fetchAssociative(
                        'SELECT id FROM usuarios WHERE id = ? AND tipo_usuario = "aluno" AND ativo = 1',
                        [$alunoId]
                    );

                    if ($aluno) {
                        $this->db->insert('grupo_alunos', [
                            'grupo_id' => $grupoId,
                            'aluno_id' => $alunoId
                        ]);
                    }
                }

                $nAlunosGrupo = (int) $this->db->fetchOne(
                    'SELECT COUNT(*) FROM grupo_alunos WHERE grupo_id = ?',
                    [(int) $grupoId]
                );
                if ($alunosIds !== [] && $nAlunosGrupo < 1) {
                    $this->db->rollBack();

                    return $this->errorResponse($response, 'Nenhum dos alunos selecionados pôde ser associado ao grupo.', 400);
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Grupo criado com sucesso',
                    'grupo_id' => $grupoId
                ], 201);

            } catch (\Exception $e) {
                $this->db->rollBack();
                throw $e;
            }

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /grupos/:id - (Professor) Detalhes de um grupo e seus membros
     */
    public function obter(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $grupoId = (int) $args['id'];

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            // Busca o grupo
            $grupo = $this->db->fetchAssociative(
                'SELECT * FROM grupos WHERE id = ? AND professor_criador_id = ?',
                [$grupoId, $userId]
            );

            if (!$grupo) {
                return $this->errorResponse($response, 'Grupo não encontrado', 404);
            }

            // Busca os alunos do grupo
            $sql = "
                SELECT u.id, u.nome_completo, u.email, u.codigo_unico,
                       pa.data_nascimento, e.nome as escola_nome
                FROM grupo_alunos ga
                INNER JOIN usuarios u ON ga.aluno_id = u.id
                LEFT JOIN perfis_alunos pa ON u.id = pa.usuario_id
                LEFT JOIN escolas e ON u.escola_id = e.id
                WHERE ga.grupo_id = ?
                ORDER BY u.nome_completo
            ";

            $alunos = $this->db->fetchAllAssociative($sql, [$grupoId]);

            $grupo['alunos'] = $alunos;

            return $this->successResponse($response, [
                'grupo' => $grupo
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * PUT /grupos/:id - (Professor) Atualiza um grupo
     */
    public function atualizar(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $grupoId = (int) $args['id'];

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem atualizar grupos.', 403);
            }

            // Verifica se o grupo existe e pertence ao professor
            $grupo = $this->db->fetchAssociative(
                'SELECT * FROM grupos WHERE id = ? AND professor_criador_id = ?',
                [$grupoId, $userId]
            );

            if (!$grupo) {
                return $this->errorResponse($response, 'Grupo não encontrado', 404);
            }

            $data = $request->getParsedBody();

            if (empty($data)) {
                return $this->errorResponse($response, 'Nenhum dado fornecido para atualização', 400);
            }

            $this->db->beginTransaction();

            try {
                // Atualiza o nome do grupo se fornecido
                if (isset($data['nome'])) {
                    $nomeUp = trim((string) $data['nome']);
                    if ($nomeUp === '') {
                        $this->db->rollBack();
                        return $this->errorResponse($response, 'Nome do grupo é obrigatório', 400);
                    }
                    $lenUp = function_exists('mb_strlen') ? mb_strlen($nomeUp, 'UTF-8') : strlen($nomeUp);
                    if ($lenUp > 48) {
                        $this->db->rollBack();
                        return $this->errorResponse($response, 'O nome do grupo não pode exceder 48 caracteres.', 400);
                    }
                    $this->db->update('grupos', ['nome' => $nomeUp], ['id' => $grupoId]);
                }

                if (array_key_exists('disciplina_id', $data)) {
                    $did = (int) ($data['disciplina_id'] ?? -1);
                    if ($did >= 0) {
                        $discAtual = array_key_exists('disciplina_id', $grupo) ? (int) ($grupo['disciplina_id'] ?? 0) : 0;
                        if ($discAtual !== $did) {
                            $nAtrib = (int) $this->db->fetchOne(
                                'SELECT COUNT(*) FROM atividades_atribuidas WHERE grupo_id = ?',
                                [$grupoId]
                            );
                            if ($nAtrib > 0) {
                                $this->db->rollBack();
                                return $this->errorResponse($response, 'Não é possível trocar a disciplina de um grupo que já possui atividades atribuídas.', 400);
                            }
                        }
                        $this->db->update('grupos', ['disciplina_id' => $did], ['id' => $grupoId]);
                    }
                }

                // Atualiza os membros se fornecidos
                if (isset($data['alunos']) && is_array($data['alunos'])) {
                    $idsAtualizacao = array_values(array_filter(array_map(static function ($id) {
                        $n = (int) $id;

                        return $n > 0 ? $n : 0;
                    }, $data['alunos'])));
                    if ($idsAtualizacao === []) {
                        $this->db->rollBack();

                        return $this->errorResponse($response, 'Seleciona pelo menos um aluno para o grupo.', 400);
                    }

                    // Remove todos os alunos atuais
                    $this->db->delete('grupo_alunos', ['grupo_id' => $grupoId]);

                    // Adiciona os novos alunos
                    foreach ($idsAtualizacao as $alunoId) {
                        // Verifica se o aluno existe e é realmente um aluno
                        $aluno = $this->db->fetchAssociative(
                            'SELECT id FROM usuarios WHERE id = ? AND tipo_usuario = "aluno" AND ativo = 1',
                            [$alunoId]
                        );

                        if ($aluno) {
                            $this->db->insert('grupo_alunos', [
                                'grupo_id' => $grupoId,
                                'aluno_id' => $alunoId
                            ]);
                        }
                    }

                    $nDepois = (int) $this->db->fetchOne(
                        'SELECT COUNT(*) FROM grupo_alunos WHERE grupo_id = ?',
                        [$grupoId]
                    );
                    if ($nDepois < 1) {
                        $this->db->rollBack();

                        return $this->errorResponse($response, 'Nenhum dos alunos selecionados pôde ser associado ao grupo.', 400);
                    }
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Grupo atualizado com sucesso'
                ]);

            } catch (\Exception $e) {
                $this->db->rollBack();
                throw $e;
            }

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /grupos/:id - (Professor) Exclui um grupo
     */
    public function excluir(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $grupoId = (int) $args['id'];
            $qp = method_exists($request, 'getQueryParams') ? (array) $request->getQueryParams() : [];
            $force = isset($qp['force']) && (string) $qp['force'] === '1';

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem excluir grupos.', 403);
            }

            // Verifica se o grupo existe e pertence ao professor
            $grupo = $this->db->fetchAssociative(
                'SELECT * FROM grupos WHERE id = ? AND professor_criador_id = ?',
                [$grupoId, $userId]
            );

            if (!$grupo) {
                return $this->errorResponse($response, 'Grupo não encontrado', 404);
            }

            // Se houver atribuições e não forçado, pedir confirmação.
            $atribuicoes = $this->db->fetchAllAssociative(
                'SELECT id, atividade_id, aluno_id, grupo_id FROM atividades_atribuidas WHERE grupo_id = ?',
                [$grupoId]
            );
            if (!empty($atribuicoes) && !$force) {
                return $this->errorResponse($response, 'Este grupo possui atividades atribuídas. Confirma para desvincular as atividades e excluir o grupo.', 400);
            }

            $this->db->beginTransaction();
            try {
                if (!empty($atribuicoes) && $force) {
                    $alunosGrupo = $this->db->fetchFirstColumn(
                        'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                        [$grupoId]
                    );
                    foreach ($atribuicoes as $a) {
                        $atividadeId = (int) ($a['atividade_id'] ?? 0);
                        if ($atividadeId <= 0) continue;
                        $alunoId = (int) ($a['aluno_id'] ?? 0);
                        if ($alunoId > 0) {
                            \MiniPassageiros\Api\Helpers\NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alunoId, $atividadeId, $grupoId);
                        } else {
                            foreach ($alunosGrupo as $alId) {
                                $alId = (int) $alId;
                                if ($alId <= 0) continue;
                                \MiniPassageiros\Api\Helpers\NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alId, $atividadeId, $grupoId);
                            }
                        }
                    }
                    $this->db->delete('atividades_atribuidas', ['grupo_id' => $grupoId]);
                }
                $this->db->delete('grupo_alunos', ['grupo_id' => $grupoId]);
                $this->db->delete('grupos', ['id' => $grupoId]);
                $this->db->commit();
            } catch (\Throwable $e) {
                $this->db->rollBack();
                throw $e;
            }

            return $this->successResponse($response, [
                'message' => 'Grupo eliminado com sucesso'
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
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
