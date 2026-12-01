<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;

class AtividadesController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /atividades/oficiais - Lista todas as atividades oficiais (templates prontos)
     */
    public function listarOficiais(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            $sql = "
                SELECT a.*, u.nome_completo as criador_nome
                FROM atividades a
                INNER JOIN usuarios u ON a.professor_id = u.id
                WHERE a.eh_oficial = 1
            ";

            $params = [];

            // Filtros opcionais
            if (!empty($queryParams['tipo_template'])) {
                $sql .= " AND a.tipo_template = ?";
                $params[] = $queryParams['tipo_template'];
            }

            if (!empty($queryParams['nivel_complexidade'])) {
                $sql .= " AND a.nivel_complexidade = ?";
                $params[] = $queryParams['nivel_complexidade'];
            }

            if (!empty($queryParams['busca'])) {
                $sql .= " AND (a.titulo LIKE ? OR a.descricao LIKE ?)";
                $busca = '%' . $queryParams['busca'] . '%';
                $params[] = $busca;
                $params[] = $busca;
            }

            $sql .= " ORDER BY a.created_at DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $atividades = $this->db->fetchAllAssociative($sql, $params);

            // Conta total de registros
            $countSql = str_replace("SELECT a.*, u.nome_completo as criador_nome", "SELECT COUNT(*)", $sql);
            $countSql = preg_replace('/ORDER BY.*$/', '', $countSql);
            $countSql = preg_replace('/LIMIT.*$/', '', $countSql);

            $total = $this->db->fetchOne($countSql, array_slice($params, 0, -2));

            return $this->successResponse($response, [
                'atividades' => $atividades,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit,
                    'total' => (int) $total,
                    'pages' => ceil($total / $limit)
                ]
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /atividades/minhas - Lista as atividades criadas pelo professor
     */
    public function listarMinhas(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            $sql = "
                SELECT a.*, 
                       COUNT(aa.id) as total_atribuicoes,
                       COUNT(CASE WHEN aa.status_geral = 'concluido' THEN 1 END) as concluidas
                FROM atividades a
                LEFT JOIN atividades_atribuidas aa ON a.id = aa.atividade_id
                WHERE a.professor_id = ? AND COALESCE(a.eh_oficial, 0) = 0
                GROUP BY a.id
            ";

            $params = [(int) $userId];

            // Filtros opcionais
            if (!empty($queryParams['tipo_template'])) {
                $sql .= " AND a.tipo_template = ?";
                $params[] = $queryParams['tipo_template'];
            }

            if (!empty($queryParams['nivel_complexidade'])) {
                $sql .= " AND a.nivel_complexidade = ?";
                $params[] = $queryParams['nivel_complexidade'];
            }

            $sql .= " ORDER BY a.created_at DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $atividades = $this->db->fetchAllAssociative($sql, $params);

            return $this->successResponse($response, [
                'atividades' => $atividades,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit
                ]
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /atividades/:id - Obtém os detalhes de uma atividade
     */
    public function obter(Request $request, Response $response, array $args): Response
    {
        try {
            $atividadeId = (int) $args['id'];

            $sql = "
                SELECT a.*, a.conteudo_json AS conteudo, u.nome_completo as criador_nome
                FROM atividades a
                INNER JOIN usuarios u ON a.professor_id = u.id
                WHERE a.id = ?
            ";

            $atividade = $this->db->fetchAssociative($sql, [$atividadeId]);

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            // Decodifica o conteúdo JSON (compat: expõe como "conteudo" na API)
            $atividade['conteudo'] = json_decode((string) ($atividade['conteudo'] ?? ''), true);

            return $this->successResponse($response, [
                'atividade' => $atividade
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /atividades - (Professor) Cria uma nova atividade a partir de um template
     */
    public function criar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem criar atividades.', 403);
            }

            $data = $request->getParsedBody();

            if (empty($data['titulo']) || empty($data['tipo_template']) || empty($data['nivel_complexidade']) || empty($data['conteudo'])) {
                return $this->errorResponse($response, 'Título, tipo de template, nível de complexidade e conteúdo são obrigatórios', 400);
            }

            // Validação do tipo de template
            $tiposValidos = ['quiz', 'memoria', 'arraste_solte', 'ligue_pontos', 'opiniao'];
            if (!in_array($data['tipo_template'], $tiposValidos)) {
                return $this->errorResponse($response, 'Tipo de template inválido', 400);
            }

            // Validação do nível de complexidade
            $niveisValidos = ['baixa', 'media', 'alta'];
            if (!in_array($data['nivel_complexidade'], $niveisValidos)) {
                return $this->errorResponse($response, 'Nível de complexidade inválido', 400);
            }

            // Validação do conteúdo JSON
            if (!is_array($data['conteudo'])) {
                return $this->errorResponse($response, 'Conteúdo deve ser um objeto JSON válido', 400);
            }

            $this->db->insert('atividades', [
                'titulo' => $data['titulo'],
                'descricao' => $data['descricao'] ?? null,
                'tipo_template' => $data['tipo_template'],
                'nivel_complexidade' => $data['nivel_complexidade'],
                'conteudo_json' => json_encode($data['conteudo']),
                'professor_id' => $userId,
                'eh_oficial' => false
            ]);

            $atividadeId = $this->db->lastInsertId();

            return $this->successResponse($response, [
                'message' => 'Atividade criada com sucesso',
                'atividade_id' => $atividadeId
            ], 201);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /atividades/:id - (Professor) Exclui uma atividade que ele criou
     *
     * Query opcional: remover_atribuicoes=1 — remove todas as atribuições desta atividade (deste professor) e elimina a atividade.
     * Sem esse parâmetro, se existirem atribuições, responde 409.
     */
    public function excluir(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = (int) $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $atividadeId = (int) $args['id'];

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem excluir atividades.', 403);
            }

            // Verifica se a atividade existe e pertence ao professor
            $atividade = $this->db->fetchAssociative(
                'SELECT * FROM atividades WHERE id = ? AND professor_id = ? AND eh_oficial = 0',
                [$atividadeId, $userId]
            );

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada ou sem permissão para a eliminar', 404);
            }

            $forcarRemocao = $this->parseRemoverAtribuicoesFlag($request);
            $nAtrib = (int) ($this->db->fetchOne(
                'SELECT COUNT(*) FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                [$atividadeId, $userId]
            ) ?? 0);

            if ($nAtrib > 0 && !$forcarRemocao) {
                return $this->errorResponse(
                    $response,
                    'Existem atribuições a alunos ou grupos. Para eliminar a atividade, repita o pedido com remover_atribuicoes=1 (as atribuições serão removidas).',
                    409
                );
            }

            if ($nAtrib > 0 && $forcarRemocao) {
                $rows = $this->db->fetchAllAssociative(
                    'SELECT aluno_id, grupo_id, atividade_id FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                    [$atividadeId, $userId]
                );
                $this->db->beginTransaction();
                try {
                    foreach ($rows as $row) {
                        $alunoId = (int) ($row['aluno_id'] ?? 0);
                        $grupoId = (int) ($row['grupo_id'] ?? 0);
                        $atvId = (int) ($row['atividade_id'] ?? 0);
                        if ($alunoId > 0 && $atvId > 0) {
                            NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alunoId, $atvId, null);
                        } elseif ($grupoId > 0 && $atvId > 0) {
                            $alunosGrupo = $this->db->fetchFirstColumn(
                                'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                                [$grupoId]
                            );
                            foreach ($alunosGrupo as $alId) {
                                $alId = (int) $alId;
                                if ($alId <= 0) {
                                    continue;
                                }
                                NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alId, $atvId, $grupoId);
                            }
                        }
                    }
                    $this->db->executeStatement(
                        'DELETE FROM atividades_atribuidas WHERE atividade_id = ? AND professor_id = ?',
                        [$atividadeId, $userId]
                    );
                    $this->db->delete('atividades', ['id' => $atividadeId]);
                    $this->db->commit();
                } catch (\Throwable $e) {
                    $this->db->rollBack();
                    throw $e;
                }
            } else {
                $this->db->delete('atividades', ['id' => $atividadeId]);
            }

            return $this->successResponse($response, [
                'message' => 'Atividade excluída com sucesso',
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    private function parseRemoverAtribuicoesFlag(Request $request): bool
    {
        $q = $request->getQueryParams();
        if (!isset($q['remover_atribuicoes'])) {
            return false;
        }
        $v = $q['remover_atribuicoes'];
        if (is_bool($v)) {
            return $v;
        }
        $s = strtolower(trim((string) $v));

        return in_array($s, ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * POST /atividades/:id/denunciar - Denuncia uma atividade por conteúdo impróprio
     */
    public function denunciar(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $atividadeId = (int) $args['id'];
            $data = $request->getParsedBody();

            if (empty($data['motivo'])) {
                return $this->errorResponse($response, 'Motivo da denúncia é obrigatório', 400);
            }

            // Verifica se a atividade existe
            $atividade = $this->db->fetchAssociative(
                'SELECT * FROM atividades WHERE id = ?',
                [$atividadeId]
            );

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            // Verifica se o usuário já denunciou esta atividade
            $denunciaExistente = $this->db->fetchAssociative(
                'SELECT id FROM denuncias WHERE denunciante_id = ? AND atividade_id = ?',
                [$userId, $atividadeId]
            );

            if ($denunciaExistente) {
                return $this->errorResponse($response, 'Já denunciou esta atividade', 400);
            }

            $this->db->insert('denuncias', [
                'denunciante_id' => $userId,
                'atividade_id' => $atividadeId,
                'motivo' => $data['motivo'],
                'status' => 'aberta'
            ]);

            return $this->successResponse($response, [
                'message' => 'Denúncia registrada com sucesso'
            ], 201);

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
