<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\DisciplinasHelper;

class DisciplinasController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /disciplinas - Lista todas as disciplinas
     * Retorna uma listagem simples dos dados da tabela disciplinas
     * Requer autenticação (token JWT)
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            // Buscar todas as disciplinas
            $disciplinas = $this->db->fetchAllAssociative(
                'SELECT * FROM disciplinas ORDER BY id ASC'
            );

            return $this->successResponse($response, [
                'disciplinas' => $disciplinas
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /disciplinas/:id - Obtém uma disciplina específica com suas atividades
     * Requer autenticação (token JWT)
     */
    public function obter(Request $request, Response $response, array $args): Response
    {
        try {
            $disciplinaId = (int) $args['id'];
            $userId = $request->getAttribute('user_id'); // Sempre disponível (rota protegida)

            // Buscar disciplina
            $disciplina = $this->db->fetchAssociative(
                'SELECT * FROM disciplinas WHERE id = ?',
                [$disciplinaId]
            );

            if (!$disciplina) {
                return $this->errorResponse($response, 'Disciplina não encontrada', 404);
            }

            // Buscar atividades: disciplina_id direto ou via atividades_disciplinas (múltiplas disciplinas)
            $atividades = $this->db->fetchAllAssociative(
                'SELECT a.* FROM atividades a
                 LEFT JOIN atividades_disciplinas ad ON ad.atividade_id = a.id AND ad.disciplina_id = ?
                 WHERE a.disciplina_id = ? OR ad.disciplina_id IS NOT NULL
                 GROUP BY a.id
                 ORDER BY a.id ASC',
                [$disciplinaId, $disciplinaId]
            );

            // Para cada atividade, buscar itens de aprendizado e verificar favoritos
            foreach ($atividades as &$atividade) {
                $aprendizado = $this->db->fetchAllAssociative(
                    'SELECT item FROM atividades_aprendizado 
                     WHERE atividade_id = ? AND disciplina_id = ? 
                     ORDER BY ordem ASC',
                    [$atividade['id'], $disciplinaId]
                );

                $atividade['o_que_vais_aprender'] = array_column($aprendizado, 'item');

                $naMinhaLista = false;
                if ($userId) {
                    $favorito = $this->db->fetchAssociative(
                        'SELECT id FROM usuarios_atividades_favoritas 
                         WHERE usuario_id = ? AND atividade_id = ? AND disciplina_id = ?',
                        [$userId, $atividade['id'], $disciplinaId]
                    );
                    $naMinhaLista = $favorito !== false;
                }
                $atividade['naMinhaLista'] = $naMinhaLista;
            }
            unset($atividade);

            /* Item 6 Fase 1: enriquecer cada atividade com `disciplinas` (multi-disciplina).
               Em lote para evitar N+1. Mantemos `disciplina_id` para compat. */
            if (!empty($atividades)) {
                $ativIds = array_map(static fn($a) => (int) $a['id'], $atividades);
                $discMap = DisciplinasHelper::obterDisciplinasPorAtividades($this->db, $ativIds);
                foreach ($atividades as &$atividadeEnrich) {
                    $aid = (int) $atividadeEnrich['id'];
                    $atividadeEnrich['disciplinas'] = $discMap[$aid] ?? [];
                }
                unset($atividadeEnrich);
            }

            $disciplina['atividades'] = $atividades;

            return $this->successResponse($response, [
                'disciplina' => $disciplina
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /disciplinas/:id/atividades
     * Retorna atividades de uma disciplina usando apenas campos da tabela atividades.
     */
    public function listarAtividades(Request $request, Response $response, array $args): Response
    {
        try {
            $disciplinaId = (int) ($args['id'] ?? 0);
            if ($disciplinaId < 0) {
                return $this->errorResponse($response, 'ID da disciplina inválido', 400);
            }

            // Fase 2.1 (Jun 2026): filtra atividades em rascunho — alunos nunca devem
            // ver atividades nao publicadas. Excepcao: o proprio professor dono
            // continua a ver as suas (campo `professor_id`). Admin/CRM (sem
            // user_type='aluno') tambem ve tudo. Padrao igual ao usado em
            // `cursos.eh_rascunho` (DestaquesController, HomeController, etc.).
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            $userType = (string) ($request->getAttribute('user_type') ?? '');
            $aplicaFiltroRascunho = ($userType === 'aluno');

            $sql = 'SELECT a.id, a.disciplina_id, a.titulo, a.subtitulo, a.descricao, a.ano_letivo_id, a.tema, a.conteudo_json, a.conteudo_html, a.miniatura_atividade, a.imagem_conteudo, a.professor_id, a.created_at, a.updated_at,
                        a.modo_aprender, a.modo_praticar, a.anexos,
                        u.nome_completo AS professor_nome
                 FROM atividades a
                 LEFT JOIN usuarios u ON u.id = a.professor_id
                 LEFT JOIN atividades_disciplinas ad ON ad.atividade_id = a.id AND ad.disciplina_id = ?
                 WHERE (a.disciplina_id = ? OR ad.disciplina_id IS NOT NULL)';

            $params = [$disciplinaId, $disciplinaId];

            if ($aplicaFiltroRascunho) {
                $sql .= ' AND (COALESCE(a.eh_rascunho, 0) = 0 OR a.professor_id = ?)';
                $params[] = $userId;
            }

            $sql .= ' GROUP BY a.id ORDER BY a.id ASC';

            $atividades = $this->db->fetchAllAssociative($sql, $params);

            /* Item 6 Fase 1: anexa lista completa de disciplinas a cada atividade. */
            if (!empty($atividades)) {
                $ativIds = array_map(static fn($a) => (int) $a['id'], $atividades);
                $discMap = DisciplinasHelper::obterDisciplinasPorAtividades($this->db, $ativIds);
                foreach ($atividades as &$atividadeEnrich) {
                    $aid = (int) $atividadeEnrich['id'];
                    $atividadeEnrich['disciplinas'] = $discMap[$aid] ?? [];
                }
                unset($atividadeEnrich);
            }

            return $this->successResponse($response, [
                'disciplina_id' => $disciplinaId,
                'atividades' => $atividades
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
