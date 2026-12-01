<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use MiniPassageiros\Api\Config\Database;

class FavoritosController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * POST /favoritos/atividades - Adiciona uma atividade aos favoritos
     * Requer autenticação (token JWT)
     * Body: { "atividade_id": int, "disciplina_id": int }
     */
    public function adicionarAtividade(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $data = json_decode($request->getBody()->getContents(), true);

            // Validar campos obrigatórios
            if (!isset($data['atividade_id']) || !isset($data['disciplina_id'])) {
                return $this->errorResponse($response, 'atividade_id e disciplina_id são obrigatórios', 400);
            }

            $atividadeId = (int) $data['atividade_id'];
            $disciplinaId = (int) $data['disciplina_id'];

            // Verificar se a atividade existe e está vinculada a esta disciplina (direto ou atividades_disciplinas)
            $atividade = $this->db->fetchAssociative(
                'SELECT a.id FROM atividades a
                 WHERE a.id = ?
                   AND (a.disciplina_id = ? OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = a.id AND ad.disciplina_id = ?))',
                [$atividadeId, $disciplinaId, $disciplinaId]
            );

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            // Verificar se já está nos favoritos
            $favoritoExistente = $this->db->fetchAssociative(
                'SELECT id FROM usuarios_atividades_favoritas 
                 WHERE usuario_id = ? AND atividade_id = ? AND disciplina_id = ?',
                [$userId, $atividadeId, $disciplinaId]
            );

            if ($favoritoExistente) {
                return $this->errorResponse($response, 'Atividade já está nos favoritos', 409);
            }

            // Adicionar aos favoritos
            $this->db->insert('usuarios_atividades_favoritas', [
                'usuario_id' => $userId,
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId
            ]);

            return $this->successResponse($response, [
                'message' => 'Atividade adicionada aos favoritos com sucesso',
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId
            ], 201);

        } catch (ForeignKeyConstraintViolationException $e) {
            return $this->errorResponse(
                $response,
                'Não foi possível favoritar. A chave estrangeira de favoritos ainda aponta para tabela legada. Execute a migration de correção da FK (usuarios_atividades_favoritas -> atividades).',
                500
            );
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /favoritos/atividades/{disciplina_id}/{atividade_id} - Remove uma atividade dos favoritos
     * Requer autenticação (token JWT)
     */
    public function removerAtividade(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $disciplinaId = (int) $args['disciplina_id'];
            $atividadeId = (int) $args['atividade_id'];

            // Verificar se está nos favoritos
            $favorito = $this->db->fetchAssociative(
                'SELECT id FROM usuarios_atividades_favoritas 
                 WHERE usuario_id = ? AND atividade_id = ? AND disciplina_id = ?',
                [$userId, $atividadeId, $disciplinaId]
            );

            if (!$favorito) {
                return $this->errorResponse($response, 'Atividade não está nos favoritos', 404);
            }

            // Remover dos favoritos
            $this->db->delete('usuarios_atividades_favoritas', [
                'usuario_id' => $userId,
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId
            ]);

            return $this->successResponse($response, [
                'message' => 'Atividade removida dos favoritos com sucesso',
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /favoritos/cursos - Adiciona um curso aos favoritos
     * Requer autenticação (token JWT)
     * Body: { "curso_id": int }
     */
    public function adicionarCurso(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $data = json_decode($request->getBody()->getContents(), true);

            // Validar campos obrigatórios
            if (!isset($data['curso_id'])) {
                return $this->errorResponse($response, 'curso_id é obrigatório', 400);
            }

            $cursoId = (int) $data['curso_id'];

            // Verificar se o curso existe e se aluno pode favoritar (sem rascunhos)
            $curso = $this->db->fetchAssociative(
                'SELECT id, COALESCE(eh_rascunho, 0) AS eh_rascunho FROM cursos WHERE id = ?',
                [$cursoId]
            );

            if (!$curso) {
                return $this->errorResponse($response, 'Curso não encontrado', 404);
            }

            $userTipo = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            if ($userTipo === 'aluno' && (int) ($curso['eh_rascunho'] ?? 0) === 1) {
                return $this->errorResponse($response, 'Este percurso não está disponível.', 403);
            }

            // Verificar se já está nos favoritos
            $favoritoExistente = $this->db->fetchAssociative(
                'SELECT id FROM usuarios_cursos_favoritos 
                 WHERE usuario_id = ? AND curso_id = ?',
                [$userId, $cursoId]
            );

            if ($favoritoExistente) {
                return $this->errorResponse($response, 'Curso já está nos favoritos', 409);
            }

            // Adicionar aos favoritos
            $this->db->insert('usuarios_cursos_favoritos', [
                'usuario_id' => $userId,
                'curso_id' => $cursoId
            ]);

            return $this->successResponse($response, [
                'message' => 'Curso adicionado aos favoritos com sucesso',
                'curso_id' => $cursoId
            ], 201);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * DELETE /favoritos/cursos/{curso_id} - Remove um curso dos favoritos
     * Requer autenticação (token JWT)
     */
    public function removerCurso(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $cursoId = (int) $args['curso_id'];

            // Verificar se está nos favoritos
            $favorito = $this->db->fetchAssociative(
                'SELECT id FROM usuarios_cursos_favoritos 
                 WHERE usuario_id = ? AND curso_id = ?',
                [$userId, $cursoId]
            );

            if (!$favorito) {
                return $this->errorResponse($response, 'Curso não está nos favoritos', 404);
            }

            // Remover dos favoritos
            $this->db->delete('usuarios_cursos_favoritos', [
                'usuario_id' => $userId,
                'curso_id' => $cursoId
            ]);

            return $this->successResponse($response, [
                'message' => 'Curso removido dos favoritos com sucesso',
                'curso_id' => $cursoId
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /favoritos/atividades - Lista todas as atividades favoritas do usuário
     * Requer autenticação (token JWT)
     */
    public function listarAtividades(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            // Buscar atividades favoritas usando a query especificada
            // Incluindo JOIN com disciplinas para obter nome e cor
            $favoritos = $this->db->fetchAllAssociative(
                'SELECT 
                    a.id,
                    a.titulo,
                    a.subtitulo,
                    a.tema,
                    a.descricao,
                    uaf.atividade_id,
                    uaf.disciplina_id,
                    uaf.created_at,
                    d.nome AS disciplina_nome,
                    d.cor AS disciplina_cor
                 FROM 
                    atividades a
                 INNER JOIN 
                    usuarios_atividades_favoritas uaf ON a.id = uaf.atividade_id 
                                                      AND a.disciplina_id = uaf.disciplina_id
                 INNER JOIN
                    disciplinas d ON uaf.disciplina_id = d.id
                 WHERE 
                    uaf.usuario_id = ?
                 ORDER BY uaf.created_at DESC',
                [$userId]
            );
            
            // Adicionar campos opcionais com valores padrão vazios
            // (essas colunas podem não existir na tabela real)
            foreach ($favoritos as &$favorito) {
                $favorito['ano'] = '';
                $favorito['professor'] = '';
            }

            return $this->successResponse($response, [
                'atividades' => $favoritos
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /favoritos/cursos - Lista todos os cursos favoritos do usuário
     * Requer autenticação (token JWT)
     */
    public function listarCursos(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            // Buscar cursos favoritos usando a query especificada (alunos não veem favoritos em rascunho)
            $userType = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            $sql = 'SELECT 
                    c.id,
                    c.nome,
                    c.ano,
                    c.tema,
                    c.professor,
                    ucf.created_at AS favoritado_em
                 FROM 
                    cursos c
                 INNER JOIN 
                    usuarios_cursos_favoritos ucf ON c.id = ucf.curso_id
                 WHERE 
                    ucf.usuario_id = ?';
            $params = [$userId];
            if ($userType === 'aluno') {
                $sql .= ' AND COALESCE(c.eh_rascunho, 0) = 0';
            }
            $sql .= ' ORDER BY ucf.created_at DESC';

            $favoritos = $this->db->fetchAllAssociative($sql, $params);
            
            // Formatar resposta para incluir curso_id (usado pelo controller)
            foreach ($favoritos as &$favorito) {
                $favorito['curso_id'] = (int) $favorito['id'];
            }

            return $this->successResponse($response, [
                'cursos' => $favoritos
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
