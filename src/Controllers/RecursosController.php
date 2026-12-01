<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class RecursosController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /recursos - Lista todos os recursos educacionais disponíveis
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            $queryParams = $request->getQueryParams();
            $filtros = [];

            $sql = "
                SELECT r.*, u.nome_completo as criador_nome,
                       GROUP_CONCAT(d.nome SEPARATOR ', ') as disciplinas
                FROM recursos_educacionais r
                INNER JOIN usuarios u ON r.criador_id = u.id
                LEFT JOIN recurso_disciplinas rd ON r.id = rd.recurso_id
                LEFT JOIN disciplinas d ON rd.disciplina_id = d.id
                WHERE r.disponivel = 1
            ";

            $params = [];

            // Filtros opcionais
            if (!empty($queryParams['tipo_midia'])) {
                $sql .= " AND r.tipo_midia = ?";
                $params[] = $queryParams['tipo_midia'];
            }

            if (!empty($queryParams['ciclo_escolar'])) {
                $sql .= " AND (r.ciclo_escolar = ? OR r.ciclo_escolar = 'ambos')";
                $params[] = $queryParams['ciclo_escolar'];
            }

            if (!empty($queryParams['disciplina'])) {
                $sql .= " AND d.nome LIKE ?";
                $params[] = '%' . $queryParams['disciplina'] . '%';
            }

            if (!empty($queryParams['busca'])) {
                $sql .= " AND (r.titulo LIKE ? OR r.descricao LIKE ?)";
                $busca = '%' . $queryParams['busca'] . '%';
                $params[] = $busca;
                $params[] = $busca;
            }

            $sql .= " GROUP BY r.id ORDER BY r.criado_em DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $recursos = $this->db->fetchAllAssociative($sql, $params);

            // Conta total de registros
            $countSql = str_replace(
                "SELECT r.*, u.nome_completo as criador_nome, GROUP_CONCAT(d.nome SEPARATOR ', ') as disciplinas",
                "SELECT COUNT(DISTINCT r.id)",
                $sql
            );
            $countSql = preg_replace('/ORDER BY.*$/', '', $countSql);
            $countSql = preg_replace('/LIMIT.*$/', '', $countSql);

            $total = $this->db->fetchOne($countSql, array_slice($params, 0, -2));

            return $this->successResponse($response, [
                'recursos' => $recursos,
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
     * GET /recursos/:id - Obtém os detalhes de um recurso específico
     */
    public function obter(Request $request, Response $response, array $args): Response
    {
        try {
            $recursoId = (int) $args['id'];

            $sql = "
                SELECT r.*, u.nome_completo as criador_nome,
                       GROUP_CONCAT(d.id, ':', d.nome SEPARATOR '|') as disciplinas
                FROM recursos_educacionais r
                INNER JOIN usuarios u ON r.criador_id = u.id
                LEFT JOIN recurso_disciplinas rd ON r.id = rd.recurso_id
                LEFT JOIN disciplinas d ON rd.disciplina_id = d.id
                WHERE r.id = ? AND r.disponivel = 1
                GROUP BY r.id
            ";

            $recurso = $this->db->fetchAssociative($sql, [$recursoId]);

            if (!$recurso) {
                return $this->errorResponse($response, 'Recurso não encontrado', 404);
            }

            // Processa as disciplinas
            $disciplinas = [];
            if (!empty($recurso['disciplinas'])) {
                $disciplinasRaw = explode('|', $recurso['disciplinas']);
                foreach ($disciplinasRaw as $disciplina) {
                    $parts = explode(':', $disciplina);
                    if (count($parts) === 2) {
                        $disciplinas[] = [
                            'id' => (int) $parts[0],
                            'nome' => $parts[1]
                        ];
                    }
                }
            }
            $recurso['disciplinas'] = $disciplinas;

            return $this->successResponse($response, [
                'recurso' => $recurso
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /recursos - (Admin) Faz upload de um novo recurso
     */
    public function criar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem criar recursos.', 403);
            }

            $data = $request->getParsedBody();

            if (empty($data['titulo']) || empty($data['tipo_midia']) || empty($data['url_recurso']) || empty($data['ciclo_escolar'])) {
                return $this->errorResponse($response, 'Título, tipo de mídia, URL do recurso e ciclo escolar são obrigatórios', 400);
            }

            // Recursos educativos são compostos apenas por ficheiros para download
            // (PDF, vídeo ou imagem). Links externos foram desativados por decisão de produto.
            $tiposValidos = ['pdf', 'video', 'imagem'];
            if (!in_array($data['tipo_midia'], $tiposValidos, true)) {
                return $this->errorResponse($response, 'Tipo de mídia inválido. Permitidos: pdf, video, imagem.', 400);
            }

            // Validação do ciclo escolar
            $ciclosValidos = ['1_ciclo', '2_ciclo', 'ambos'];
            if (!in_array($data['ciclo_escolar'], $ciclosValidos)) {
                return $this->errorResponse($response, 'Ciclo escolar inválido', 400);
            }

            $this->db->beginTransaction();

            try {
                // Insere o recurso
                $this->db->insert('recursos_educacionais', [
                    'titulo' => $data['titulo'],
                    'descricao' => $data['descricao'] ?? null,
                    'tipo_midia' => $data['tipo_midia'],
                    'url_recurso' => $data['url_recurso'],
                    'ciclo_escolar' => $data['ciclo_escolar'],
                    'criador_id' => $userId,
                    'disponivel' => true
                ]);

                $recursoId = $this->db->lastInsertId();

                // Associa disciplinas se fornecidas
                if (!empty($data['disciplinas']) && is_array($data['disciplinas'])) {
                    foreach ($data['disciplinas'] as $disciplinaId) {
                        $this->db->insert('recurso_disciplinas', [
                            'recurso_id' => $recursoId,
                            'disciplina_id' => (int) $disciplinaId
                        ]);
                    }
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Recurso criado com sucesso',
                    'recurso_id' => $recursoId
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
     * PUT /recursos/:id - (Admin) Atualiza um recurso existente
     */
    public function atualizar(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $recursoId = (int) $args['id'];

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem atualizar recursos.', 403);
            }

            // Verifica se o recurso existe
            $recurso = $this->db->fetchAssociative(
                'SELECT * FROM recursos_educacionais WHERE id = ?',
                [$recursoId]
            );

            if (!$recurso) {
                return $this->errorResponse($response, 'Recurso não encontrado', 404);
            }

            $data = $request->getParsedBody();

            if (empty($data)) {
                return $this->errorResponse($response, 'Nenhum dado fornecido para atualização', 400);
            }

            // Mesma restrição aplicada na criação: apenas ficheiros para download.
            if (isset($data['tipo_midia'])) {
                $tiposValidos = ['pdf', 'video', 'imagem'];
                if (!in_array($data['tipo_midia'], $tiposValidos, true)) {
                    return $this->errorResponse($response, 'Tipo de mídia inválido. Permitidos: pdf, video, imagem.', 400);
                }
            }

            if (isset($data['ciclo_escolar'])) {
                $ciclosValidos = ['1_ciclo', '2_ciclo', 'ambos'];
                if (!in_array($data['ciclo_escolar'], $ciclosValidos, true)) {
                    return $this->errorResponse($response, 'Ciclo escolar inválido', 400);
                }
            }

            $this->db->beginTransaction();

            try {
                // Campos permitidos para atualização
                $allowedFields = ['titulo', 'descricao', 'tipo_midia', 'url_recurso', 'ciclo_escolar', 'disponivel'];
                $updateData = [];

                foreach ($allowedFields as $field) {
                    if (isset($data[$field])) {
                        $updateData[$field] = $data[$field];
                    }
                }

                if (!empty($updateData)) {
                    $this->db->update('recursos_educacionais', $updateData, ['id' => $recursoId]);
                }

                // Atualiza disciplinas se fornecidas
                if (isset($data['disciplinas']) && is_array($data['disciplinas'])) {
                    // Remove associações existentes
                    $this->db->delete('recurso_disciplinas', ['recurso_id' => $recursoId]);

                    // Adiciona novas associações
                    foreach ($data['disciplinas'] as $disciplinaId) {
                        $this->db->insert('recurso_disciplinas', [
                            'recurso_id' => $recursoId,
                            'disciplina_id' => (int) $disciplinaId
                        ]);
                    }
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Recurso atualizado com sucesso'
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
