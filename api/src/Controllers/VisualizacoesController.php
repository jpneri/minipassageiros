<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

/**
 * Controller para registo de visualizações (cursos e atividades).
 * Usa INSERT ... ON DUPLICATE KEY UPDATE para que (usuario_id, item) seja único:
 * primeira vez insere; visitas seguintes atualizam ultima_visualizacao.
 */
class VisualizacoesController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * POST /visualizacoes/cursos - Regista visualização de um curso pelo utilizador autenticado.
     * Body: { "curso_id": int }
     * Se já existir (usuario_id, curso_id), atualiza ultima_visualizacao.
     */
    public function registarCurso(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Não autenticado', 401);
            }

            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?? [];
            }
            $cursoId = (int) ($data['curso_id'] ?? 0);
            if ($cursoId < 0) {
                return $this->errorResponse($response, 'curso_id inválido', 400);
            }

            $tipo = strtolower((string) ($request->getAttribute('user_type') ?? ''));
            $st = $this->db->fetchAssociative(
                'SELECT COALESCE(eh_rascunho, 0) AS eh FROM cursos WHERE id = ?',
                [$cursoId]
            );
            if ($st === false) {
                return $this->errorResponse($response, 'Curso não encontrado', 404);
            }
            if ($tipo === 'aluno' && (int) ($st['eh'] ?? 0) === 1) {
                return $this->errorResponse($response, 'Curso não disponível', 403);
            }

            $sql = "INSERT INTO visualizacoes_cursos (usuario_id, curso_id, ultima_visualizacao)
                    VALUES (:usuario_id, :curso_id, NOW())
                    ON DUPLICATE KEY UPDATE ultima_visualizacao = NOW()";
            $this->db->executeStatement($sql, [
                'usuario_id' => $userId,
                'curso_id' => $cursoId
            ]);

            return $this->successResponse($response, [
                'message' => 'Visualização registada',
                'curso_id' => $cursoId
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /visualizacoes/atividades - Regista visualização de uma atividade pelo utilizador autenticado.
     * Body: { "atividade_id": int }
     * Se já existir (usuario_id, atividade_id), atualiza ultima_visualizacao.
     */
    public function registarAtividade(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Não autenticado', 401);
            }

            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?? [];
            }
            $atividadeId = (int) ($data['atividade_id'] ?? 0);
            if ($atividadeId < 0) {
                return $this->errorResponse($response, 'atividade_id inválido', 400);
            }

            // Visualização só conta como progresso para alunos. Professor que inspeciona
            // a atividade que ele próprio criou (ou de colegas) não deve registar.
            // Devolvemos 200 com `persistido: false` para o frontend poder ignorar o resultado
            // sem ter de discriminar erro de "ignorado por política".
            $tipoUsuario = strtolower((string) (
                $request->getAttribute('user_type')
                ?? $request->getAttribute('tipo_usuario')
                ?? ''
            ));
            if ($tipoUsuario !== 'aluno') {
                return $this->successResponse($response, [
                    'message' => 'Visualização não registada (apenas alunos)',
                    'atividade_id' => $atividadeId,
                    'persistido' => false,
                ]);
            }

            $sql = "INSERT INTO visualizacoes_atividades (usuario_id, atividade_id, ultima_visualizacao)
                    VALUES (:usuario_id, :atividade_id, NOW())
                    ON DUPLICATE KEY UPDATE ultima_visualizacao = NOW()";
            $this->db->executeStatement($sql, [
                'usuario_id' => $userId,
                'atividade_id' => $atividadeId
            ]);

            return $this->successResponse($response, [
                'message' => 'Visualização registada',
                'atividade_id' => $atividadeId,
                'persistido' => true,
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /mais-acedidos - Lista os 5 itens mais acedidos (cursos e atividades) por popularidade.
     * Usa LEFT JOIN e COUNT(v.id) AS total_views; popularidade = SUM(total_views).
     * Só retorna itens com pelo menos 5 utilizadores únicos (popularidade >= 5).
     * Retorna array vazio se não houver dados ou em caso de erro.
     */
    public function listarMaisAcedidos(Request $request, Response $response): Response
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT 
                    item_nome, 
                    tipo, 
                    item_descricao,
                    item_id,
                    disciplina_id,
                    SUM(total_views) AS popularidade
                FROM (
                    SELECT 
                        c.nome AS item_nome, 
                        'Curso' AS tipo,
                        COALESCE(c.tema, '') AS item_descricao,
                        c.id AS item_id,
                        NULL AS disciplina_id,
                        COUNT(v.id) AS total_views
                    FROM cursos c
                    LEFT JOIN visualizacoes_cursos v ON c.id = v.curso_id
                    WHERE COALESCE(c.eh_rascunho, 0) = 0
                    GROUP BY c.id, c.nome, c.tema

                    UNION ALL

                    SELECT 
                        a.titulo AS item_nome, 
                        'Atividade' AS tipo,
                        COALESCE(a.descricao, a.subtitulo, '') AS item_descricao,
                        a.id AS item_id,
                        a.disciplina_id,
                        COUNT(va.id) AS total_views
                    FROM atividades a
                    LEFT JOIN visualizacoes_atividades va ON a.id = va.atividade_id
                    GROUP BY a.id, a.titulo, a.descricao, a.subtitulo, a.disciplina_id
                ) AS ranking_geral
                GROUP BY item_nome, tipo, item_descricao, item_id, disciplina_id
                HAVING popularidade >= 5
                ORDER BY popularidade DESC
                LIMIT 5"
            );
        } catch (\Exception $e) {
            $rows = [];
        }

        $maisAcedidos = [];
        foreach ($rows as $row) {
            $popularidade = (int) ($row['popularidade'] ?? 0);
            if ($popularidade < 5) {
                continue;
            }
            $itemId = (int) ($row['item_id'] ?? 0);
            $disciplinaId = isset($row['disciplina_id']) && $row['disciplina_id'] !== null ? (int) $row['disciplina_id'] : null;
            
            $maisAcedidos[] = [
                'titulo' => $row['item_nome'] ?? '',
                'tipo' => $row['tipo'] ?? '',
                'descricao' => !empty($row['item_descricao']) ? trim($row['item_descricao']) : null,
                'item_id' => $itemId,
                'disciplina_id' => $disciplinaId,
                'popularidade' => $popularidade,
            ];
        }

        return $this->successResponse($response, ['maisAcedidos' => $maisAcedidos]);
    }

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

    private function errorResponse(Response $response, string $message, int $statusCode = 500): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => ['message' => $message, 'code' => $statusCode]
        ]));
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }
}
