<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\DisciplinasHelper;

/**
 * Endpoints específicos do portal do professor para a Home.
 * Mantém a Home do aluno intacta (dados/rotas separados).
 */
class ProfessorHomeController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /professor/home/recentes
     * Lista as últimas atividades publicadas pelo professor autenticado.
     */
    public function listarRecentes(Request $request, Response $response): Response
    {
        $userId = (int) ($request->getAttribute('user_id') ?? 0);
        $tipoUsuario = (string) ($request->getAttribute('tipo_usuario') ?? '');

        if ($userId <= 0) {
            return $this->errorResponse($response, 'Não autenticado', 401);
        }
        if ($tipoUsuario !== 'professor') {
            return $this->errorResponse($response, 'Acesso negado. Apenas professores.', 403);
        }

        $limit = (int) (($request->getQueryParams()['limit'] ?? 3));
        if ($limit <= 0) {
            $limit = 3;
        }
        $limit = min($limit, 12);

        $rows = $this->db->fetchAllAssociative(
            'SELECT a.id, a.titulo, COALESCE(a.descricao, a.subtitulo, "") AS descricao, a.disciplina_id,
                    a.created_at,
                    d.nome AS disciplina_nome, d.cor AS disciplina_cor
             FROM atividades a
             INNER JOIN disciplinas d ON d.id = a.disciplina_id
             WHERE a.professor_id = ? AND a.eh_oficial = 0
             ORDER BY a.created_at DESC
             LIMIT ?',
            [$userId, $limit]
        );

        $atividades = array_map(static function (array $r): array {
            return [
                'atividade_id' => (int) ($r['id'] ?? 0),
                'titulo' => (string) ($r['titulo'] ?? ''),
                'descricao' => trim((string) ($r['descricao'] ?? '')) ?: null,
                'disciplina_id' => (int) ($r['disciplina_id'] ?? 0),
                'disciplina' => (string) ($r['disciplina_nome'] ?? ''),
                'disciplina_cor' => (string) ($r['disciplina_cor'] ?? ''),
                'created_at' => (string) ($r['created_at'] ?? ''),
            ];
        }, $rows);

        $atividades = $this->anexarDisciplinas($atividades);

        return $this->successResponse($response, ['atividades' => $atividades]);
    }

    /**
     * GET /professor/home/mais-acedidos
     * Ranking das atividades do professor por visualizações (utilizadores únicos).
     */
    public function listarMaisAcedidos(Request $request, Response $response): Response
    {
        $userId = (int) ($request->getAttribute('user_id') ?? 0);
        $tipoUsuario = (string) ($request->getAttribute('tipo_usuario') ?? '');

        if ($userId <= 0) {
            return $this->errorResponse($response, 'Não autenticado', 401);
        }
        if ($tipoUsuario !== 'professor') {
            return $this->errorResponse($response, 'Acesso negado. Apenas professores.', 403);
        }

        $limit = (int) (($request->getQueryParams()['limit'] ?? 5));
        if ($limit <= 0) {
            $limit = 5;
        }
        $limit = min($limit, 20);

        $rows = $this->db->fetchAllAssociative(
            'SELECT a.id, a.titulo, COALESCE(a.descricao, a.subtitulo, "") AS descricao, a.disciplina_id,
                    d.nome AS disciplina_nome, d.cor AS disciplina_cor,
                    COUNT(va.id) AS popularidade
             FROM atividades a
             INNER JOIN disciplinas d ON d.id = a.disciplina_id
             LEFT JOIN visualizacoes_atividades va ON va.atividade_id = a.id
             WHERE a.professor_id = ? AND a.eh_oficial = 0
             GROUP BY a.id, a.titulo, a.descricao, a.subtitulo, a.disciplina_id, d.nome, d.cor
             HAVING popularidade >= 1
             ORDER BY popularidade DESC
             LIMIT ?',
            [$userId, $limit]
        );

        $itens = array_map(static function (array $r): array {
            return [
                'atividade_id' => (int) ($r['id'] ?? 0),
                'titulo' => (string) ($r['titulo'] ?? ''),
                'descricao' => trim((string) ($r['descricao'] ?? '')) ?: null,
                'disciplina_id' => (int) ($r['disciplina_id'] ?? 0),
                'disciplina' => (string) ($r['disciplina_nome'] ?? ''),
                'disciplina_cor' => (string) ($r['disciplina_cor'] ?? ''),
                'popularidade' => (int) ($r['popularidade'] ?? 0),
            ];
        }, $rows);

        $itens = $this->anexarDisciplinas($itens);

        return $this->successResponse($response, ['maisAcedidos' => $itens]);
    }

    /**
     * GET /professor/home/mais-guardadas
     * Ranking das atividades do professor por "Na minha lista" (favoritos).
     */
    public function listarMaisGuardadas(Request $request, Response $response): Response
    {
        $userId = (int) ($request->getAttribute('user_id') ?? 0);
        $tipoUsuario = (string) ($request->getAttribute('tipo_usuario') ?? '');

        if ($userId <= 0) {
            return $this->errorResponse($response, 'Não autenticado', 401);
        }
        if ($tipoUsuario !== 'professor') {
            return $this->errorResponse($response, 'Acesso negado. Apenas professores.', 403);
        }

        $limit = (int) (($request->getQueryParams()['limit'] ?? 5));
        if ($limit <= 0) {
            $limit = 5;
        }
        $limit = min($limit, 20);

        $rows = $this->db->fetchAllAssociative(
            'SELECT a.id, a.titulo, COALESCE(a.descricao, a.subtitulo, "") AS descricao, a.disciplina_id,
                    d.nome AS disciplina_nome, d.cor AS disciplina_cor,
                    COUNT(uaf.id) AS total_guardadas
             FROM atividades a
             INNER JOIN disciplinas d ON d.id = a.disciplina_id
             INNER JOIN usuarios_atividades_favoritas uaf
                ON uaf.atividade_id = a.id AND uaf.disciplina_id = a.disciplina_id
             WHERE a.professor_id = ? AND a.eh_oficial = 0
             GROUP BY a.id, a.titulo, a.descricao, a.subtitulo, a.disciplina_id, d.nome, d.cor
             HAVING total_guardadas >= 1
             ORDER BY total_guardadas DESC
             LIMIT ?',
            [$userId, $limit]
        );

        $itens = array_map(static function (array $r): array {
            return [
                'atividade_id' => (int) ($r['id'] ?? 0),
                'titulo' => (string) ($r['titulo'] ?? ''),
                'descricao' => trim((string) ($r['descricao'] ?? '')) ?: null,
                'disciplina_id' => (int) ($r['disciplina_id'] ?? 0),
                'disciplina' => (string) ($r['disciplina_nome'] ?? ''),
                'disciplina_cor' => (string) ($r['disciplina_cor'] ?? ''),
                'total_guardadas' => (int) ($r['total_guardadas'] ?? 0),
            ];
        }, $rows);

        $itens = $this->anexarDisciplinas($itens);

        return $this->successResponse($response, ['maisGuardadas' => $itens]);
    }

    /**
     * Item 6 Fase 1: anexa `disciplinas` (array) a cada item, em lote (sem N+1).
     * Espera que cada item tenha `atividade_id`. Mantém intactos os campos
     * existentes (`disciplina_id`, `disciplina`, `disciplina_cor`) por compat.
     *
     * @param list<array<string, mixed>> $itens
     * @return list<array<string, mixed>>
     */
    private function anexarDisciplinas(array $itens): array
    {
        if (empty($itens)) {
            return $itens;
        }
        $ativIds = [];
        foreach ($itens as $it) {
            $aid = (int) ($it['atividade_id'] ?? 0);
            if ($aid > 0) {
                $ativIds[] = $aid;
            }
        }
        if (empty($ativIds)) {
            foreach ($itens as &$it) {
                $it['disciplinas'] = [];
            }
            unset($it);
            return $itens;
        }
        $map = DisciplinasHelper::obterDisciplinasPorAtividades($this->db, $ativIds);
        foreach ($itens as &$it) {
            $aid = (int) ($it['atividade_id'] ?? 0);
            $it['disciplinas'] = $map[$aid] ?? [];
        }
        unset($it);

        return $itens;
    }

    private function successResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data,
        ]));

        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }

    private function errorResponse(Response $response, string $message, int $statusCode = 500): Response
    {
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => [
                'message' => $message,
                'code' => $statusCode,
            ],
        ]));

        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }
}

