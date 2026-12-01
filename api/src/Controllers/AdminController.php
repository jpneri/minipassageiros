<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class AdminController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /admin/usuarios - Lista todos os usuários com filtros
     */
    public function listarUsuarios(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            // Fase 2 — S3.T1: anexamos `tutor_nome` e `tutor_id` por LEFT JOIN
            // a `usuarios` (u.tutor_id), para a UI poder mostrar badge
            // "Conta directa" (tutor_id IS NULL) vs "Gerido por <Nome>".
            // Os alunos-criança da Fase 2 (criados via /perfis) terão tutor_id
            // preenchido; alunos legados e tutores directos terão tutor_id = NULL.
            $sql = "
                SELECT u.*, e.nome as escola_nome,
                       pp.disciplinas_ensinadas,
                       pa.data_nascimento,
                       tu.nome_completo AS _tutor_nome,
                       u.tutor_id AS _tutor_id
                FROM usuarios u
                LEFT JOIN escolas e ON u.escola_id = e.id
                LEFT JOIN perfis_professores pp ON u.id = pp.usuario_id
                LEFT JOIN perfis_alunos pa ON u.id = pa.usuario_id
                LEFT JOIN usuarios tu       ON u.tutor_id = tu.id
                WHERE 1=1
            ";

            $params = [];

            // Filtros
            if (!empty($queryParams['tipo_usuario'])) {
                $sql .= " AND u.tipo_usuario = ?";
                $params[] = $queryParams['tipo_usuario'];
            }

            if (isset($queryParams['ativo'])) {
                $ativo = filter_var($queryParams['ativo'], FILTER_VALIDATE_BOOLEAN);
                $sql .= " AND u.ativo = ?";
                $params[] = $ativo ? 1 : 0;
            }

            if (!empty($queryParams['escola_id'])) {
                $sql .= " AND u.escola_id = ?";
                $params[] = $queryParams['escola_id'];
            }

            if (!empty($queryParams['busca'])) {
                $sql .= " AND (u.nome_completo LIKE ? OR u.email LIKE ? OR u.codigo_unico LIKE ?)";
                $busca = '%' . $queryParams['busca'] . '%';
                $params[] = $busca;
                $params[] = $busca;
                $params[] = $busca;
            }

            $sql .= " ORDER BY u.criado_em DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $usuarios = $this->db->fetchAllAssociative($sql, $params);

            // Remove senhas dos resultados
            foreach ($usuarios as &$usuario) {
                unset($usuario['senha_hash']);
            }

            // Conta total de registros
            $countSql = str_replace(
                "SELECT u.*, e.nome as escola_nome,\n                       pp.disciplinas_ensinadas,\n                       pa.data_nascimento,\n                       tu.nome_completo AS _tutor_nome,\n                       u.tutor_id AS _tutor_id",
                "SELECT COUNT(*)",
                $sql
            );
            $countSql = preg_replace('/ORDER BY.*$/', '', $countSql);
            $countSql = preg_replace('/LIMIT.*$/', '', $countSql);

            $total = $this->db->fetchOne($countSql, array_slice($params, 0, -2));

            return $this->successResponse($response, [
                'usuarios' => $usuarios,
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
     * PUT /admin/usuarios/:id/status - Ativa ou desativa um usuário
     */
    public function alterarStatusUsuario(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $usuarioId = (int) $args['id'];

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem alterar o estado de utilizadores.', 403);
            }

            $data = $request->getParsedBody();

            if (!isset($data['ativo'])) {
                return $this->errorResponse($response, 'Campo "ativo" é obrigatório', 400);
            }

            $ativo = filter_var($data['ativo'], FILTER_VALIDATE_BOOLEAN);

            // Verifica se o usuário existe
            $usuario = $this->db->fetchAssociative(
                'SELECT * FROM usuarios WHERE id = ?',
                [$usuarioId]
            );

            if (!$usuario) {
                return $this->errorResponse($response, 'Utilizador não encontrado', 404);
            }

            // Não permite desativar a si mesmo
            if ($usuarioId == $userId) {
                return $this->errorResponse($response, 'Não pode desativar a sua própria conta', 400);
            }

            $this->db->update('usuarios', 
                ['ativo' => $ativo ? 1 : 0], 
                ['id' => $usuarioId]
            );

            $acao = $ativo ? 'ativado' : 'desativado';

            return $this->successResponse($response, [
                'message' => "Utilizador {$acao} com sucesso"
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /admin/denuncias - Lista todas as denúncias de conteúdo
     */
    public function listarDenuncias(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            $sql = "
                SELECT d.*, 
                       u.nome_completo as denunciante_nome, u.email as denunciante_email,
                       a.titulo as atividade_titulo, a.professor_id as atividade_criador_id,
                       uc.nome_completo as atividade_criador_nome
                FROM denuncias d
                INNER JOIN usuarios u ON d.denunciante_id = u.id
                INNER JOIN atividades a ON d.atividade_id = a.id
                LEFT JOIN usuarios uc ON a.professor_id = uc.id
                WHERE 1=1
            ";

            $params = [];

            // Filtros
            if (!empty($queryParams['status'])) {
                $sql .= " AND d.status = ?";
                $params[] = $queryParams['status'];
            }

            $sql .= " ORDER BY d.criado_em DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $denuncias = $this->db->fetchAllAssociative($sql, $params);

            // Conta total de registros
            $countSql = str_replace(
                "SELECT d.*, u.nome_completo as denunciante_nome, u.email as denunciante_email, a.titulo as atividade_titulo, a.professor_id as atividade_criador_id, uc.nome_completo as atividade_criador_nome",
                "SELECT COUNT(*)",
                $sql
            );
            $countSql = preg_replace('/ORDER BY.*$/', '', $countSql);
            $countSql = preg_replace('/LIMIT.*$/', '', $countSql);

            $total = $this->db->fetchOne($countSql, array_slice($params, 0, -2));

            return $this->successResponse($response, [
                'denuncias' => $denuncias,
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
     * POST /admin/atividades - Cria uma nova atividade oficial (template)
     */
    public function criarAtividadeOficial(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem criar atividades oficiais.', 403);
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
                'eh_oficial' => true
            ]);

            $atividadeId = $this->db->lastInsertId();

            return $this->successResponse($response, [
                'message' => 'Atividade oficial criada com sucesso',
                'atividade_id' => $atividadeId
            ], 201);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /admin/relatorios/geral - Obtém estatísticas de uso da plataforma
     */
    public function relatorioGeral(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'admin') {
                return $this->errorResponse($response, 'Acesso negado. Apenas administradores podem acessar esta rota.', 403);
            }

            // Estatísticas de usuários
            $totalUsuarios = $this->db->fetchOne('SELECT COUNT(*) FROM usuarios');
            $usuariosAtivos = $this->db->fetchOne('SELECT COUNT(*) FROM usuarios WHERE ativo = 1');
            $totalProfessores = $this->db->fetchOne('SELECT COUNT(*) FROM usuarios WHERE tipo_usuario = "professor" AND ativo = 1');
            $totalAlunos = $this->db->fetchOne('SELECT COUNT(*) FROM usuarios WHERE tipo_usuario = "aluno" AND ativo = 1');

            // Estatísticas de atividades
            $totalAtividades = $this->db->fetchOne('SELECT COUNT(*) FROM atividades');
            $atividadesOficiais = $this->db->fetchOne('SELECT COUNT(*) FROM atividades WHERE eh_oficial = 1');
            $atividadesProfessores = $this->db->fetchOne('SELECT COUNT(*) FROM atividades WHERE eh_oficial = 0');

            // Estatísticas de atribuições
            $totalAtribuicoes = $this->db->fetchOne('SELECT COUNT(*) FROM atividades_atribuidas');
            $atribuicoesConcluidas = $this->db->fetchOne('SELECT COUNT(*) FROM atividades_atribuidas WHERE status_geral = "concluido"');

            // Estatísticas de vínculos
            $totalVinculos = $this->db->fetchOne('SELECT COUNT(*) FROM vinculos_tutor_aprendiz WHERE status = "ativo"');

            // Estatísticas de recursos
            $totalRecursos = $this->db->fetchOne('SELECT COUNT(*) FROM recursos_educacionais WHERE disponivel = 1');

            // Estatísticas de denúncias
            $totalDenuncias = $this->db->fetchOne('SELECT COUNT(*) FROM denuncias');
            $denunciasAbertas = $this->db->fetchOne('SELECT COUNT(*) FROM denuncias WHERE status = "aberta"');

            // Usuários por escola
            $usuariosPorEscola = $this->db->fetchAllAssociative('
                SELECT e.nome as escola_nome, COUNT(u.id) as total_usuarios
                FROM escolas e
                LEFT JOIN usuarios u ON e.id = u.escola_id AND u.ativo = 1
                GROUP BY e.id, e.nome
                ORDER BY total_usuarios DESC
                LIMIT 10
            ');

            // Atividades mais utilizadas
            $atividadesMaisUtilizadas = $this->db->fetchAllAssociative('
                SELECT a.titulo, COUNT(aa.id) as total_atribuicoes
                FROM atividades a
                LEFT JOIN atividades_atribuidas aa ON a.id = aa.atividade_id
                GROUP BY a.id, a.titulo
                ORDER BY total_atribuicoes DESC
                LIMIT 10
            ');

            return $this->successResponse($response, [
                'estatisticas' => [
                    'usuarios' => [
                        'total' => (int) $totalUsuarios,
                        'ativos' => (int) $usuariosAtivos,
                        'professores' => (int) $totalProfessores,
                        'alunos' => (int) $totalAlunos
                    ],
                    'atividades' => [
                        'total' => (int) $totalAtividades,
                        'oficiais' => (int) $atividadesOficiais,
                        'professores' => (int) $atividadesProfessores
                    ],
                    'atribuicoes' => [
                        'total' => (int) $totalAtribuicoes,
                        'concluidas' => (int) $atribuicoesConcluidas,
                        'taxa_conclusao' => $totalAtribuicoes > 0 ? round(($atribuicoesConcluidas / $totalAtribuicoes) * 100, 2) : 0
                    ],
                    'vinculos' => [
                        'total_ativos' => (int) $totalVinculos
                    ],
                    'recursos' => [
                        'total_disponiveis' => (int) $totalRecursos
                    ],
                    'denuncias' => [
                        'total' => (int) $totalDenuncias,
                        'abertas' => (int) $denunciasAbertas
                    ]
                ],
                'ranking' => [
                    'usuarios_por_escola' => $usuariosPorEscola,
                    'atividades_mais_utilizadas' => $atividadesMaisUtilizadas
                ]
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
