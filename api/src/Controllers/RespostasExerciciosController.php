<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Service\ImageMultiRegions;
use MiniPassageiros\Api\Util\CoordenadaCorretaMerge;

class RespostasExerciciosController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /respostas
     * Lista as respostas (envios) do utilizador autenticado a partir de usuarios_atividades_respostas,
     * com JOIN a atividades, disciplinas e anos_letivos para exibir na tela "Minhas Respostas".
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $sql = <<<'SQL'
                SELECT
                    uar.id,
                    uar.usuario_id,
                    uar.atividade_id AS atividadeId,
                    uar.disciplina_id AS disciplinaId,
                    uar.data_envio,
                    uar.nota,
                    uar.total_questoes,
                    uar.corretas,
                    a.titulo AS atividade,
                    a.tema,
                    d.nome AS disciplina,
                    d.slug AS disciplinaSlug,
                    al.nome AS ano_nome
                FROM usuarios_atividades_respostas uar
                INNER JOIN atividades a ON a.id = uar.atividade_id
                INNER JOIN disciplinas d ON d.id = uar.disciplina_id
                LEFT JOIN anos_letivos al ON al.id = uar.ano_letivo_id
                WHERE uar.usuario_id = ?
                ORDER BY uar.data_envio DESC
                SQL;

            $rows = $this->db->fetchAllAssociative($sql, [$userId]);
            $list = $this->mapRowsToRespostasList($rows);

            return $this->successResponse($response, ['respostas' => $list]);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'usuarios_atividades_respostas') !== false || ($e->getPrevious() && strpos($e->getPrevious()->getMessage(), 'usuarios_atividades_respostas') !== false)) {
                return $this->successResponse($response, ['respostas' => []]);
            }
            $msg = $e->getMessage();
            if ($e->getPrevious()) {
                $msg .= ' | ' . $e->getPrevious()->getMessage();
            }
            return $this->errorResponse($response, $msg, 500);
        }
    }

    /**
     * GET /professores/alunos/{aluno_id}/respostas
     * Lista respostas de um aluno (mesmo formato que GET /respostas) quando o utilizador é professor
     * com vínculo tutor/aprendiz ativo com esse aluno.
     */
    public function listarParaProfessor(Request $request, Response $response, array $args): Response
    {
        try {
            $professorId = $request->getAttribute('user_id');
            $userType = strtolower((string) ($request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type') ?? ''));
            if (!$professorId || $userType !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado.', 403);
            }

            $alunoId = (int) ($args['aluno_id'] ?? 0);
            if ($alunoId < 1) {
                return $this->errorResponse($response, 'Identificador de aluno inválido.', 400);
            }

            $temVinculo = (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM vinculos_tutor_aprendiz WHERE professor_id = ? AND aluno_id = ? AND status = ?',
                [$professorId, $alunoId, 'ativo']
            );
            if ($temVinculo < 1) {
                return $this->errorResponse($response, 'Sem vínculo ativo com este aluno.', 403);
            }

            $sql = <<<'SQL'
                SELECT
                    uar.id,
                    uar.usuario_id,
                    uar.atividade_id AS atividadeId,
                    uar.disciplina_id AS disciplinaId,
                    uar.data_envio,
                    uar.nota,
                    uar.total_questoes,
                    uar.corretas,
                    a.titulo AS atividade,
                    a.tema,
                    d.nome AS disciplina,
                    d.slug AS disciplinaSlug,
                    al.nome AS ano_nome
                FROM usuarios_atividades_respostas uar
                INNER JOIN atividades a ON a.id = uar.atividade_id
                INNER JOIN disciplinas d ON d.id = uar.disciplina_id
                LEFT JOIN anos_letivos al ON al.id = uar.ano_letivo_id
                WHERE uar.usuario_id = ?
                ORDER BY uar.data_envio DESC
                SQL;

            $rows = $this->db->fetchAllAssociative($sql, [$alunoId]);
            $list = $this->mapRowsToRespostasList($rows);

            $aproveitamentoDisciplinas = $this->aproveitamentoAtribuicoesPorDisciplinaProfessorAluno($professorId, $alunoId);

            return $this->successResponse($response, [
                'respostas' => $list,
                'aproveitamento_por_disciplina' => $aproveitamentoDisciplinas,
            ]);
        } catch (\Exception $e) {
            if (strpos($e->getMessage(), 'usuarios_atividades_respostas') !== false || ($e->getPrevious() && strpos($e->getPrevious()->getMessage(), 'usuarios_atividades_respostas') !== false)) {
                return $this->successResponse($response, ['respostas' => [], 'aproveitamento_por_disciplina' => []]);
            }
            $msg = $e->getMessage();
            if ($e->getPrevious()) {
                $msg .= ' | ' . $e->getPrevious()->getMessage();
            }
            return $this->errorResponse($response, $msg, 500);
        }
    }

    /**
     * GET /professores/atividades/:atividade_id/respostas-meus-alunos
     * Apenas o professor dono da atividade (atividades.professor_id).
     * Inclui envios de alunos com vínculo tutor/aprendiz ativo OU atribuição (aluno ou grupo) deste professor à mesma atividade.
     *
     * Query opcional: disciplina_id — filtra uar.disciplina_id (contexto da página de detalhes).
     */
    public function listarRespostasMeusAlunosPorAtividadeDono(Request $request, Response $response, array $args): Response
    {
        try {
            $professorId = (int) ($request->getAttribute('user_id') ?? 0);
            $userType = strtolower((string) ($request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type') ?? ''));
            if ($professorId < 1 || $userType !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado.', 403);
            }

            $atividadeId = (int) ($args['atividade_id'] ?? 0);
            if ($atividadeId < 1) {
                return $this->errorResponse($response, 'Identificador de atividade inválido.', 400);
            }

            $queryParams = $request->getQueryParams();
            $disciplinaFiltro = isset($queryParams['disciplina_id']) ? (int) $queryParams['disciplina_id'] : 0;

            $atividade = $this->db->fetchAssociative(
                'SELECT id, professor_id FROM atividades WHERE id = ? LIMIT 1',
                [$atividadeId]
            );
            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada.', 404);
            }
            $donoId = isset($atividade['professor_id']) && $atividade['professor_id'] !== '' && $atividade['professor_id'] !== null
                ? (int) $atividade['professor_id'] : 0;
            if ($donoId < 1 || $donoId !== $professorId) {
                return $this->errorResponse($response, 'Apenas o autor desta atividade pode consultar estas respostas.', 403);
            }

            $sql = <<<'SQL'
                SELECT
                    uar.id,
                    uar.usuario_id AS aluno_id,
                    u.nome_completo AS nome_aluno,
                    e.nome AS escola_nome,
                    COALESCE(al_ar.nome, al_u.nome, '') AS ano_nome,
                    uar.data_envio,
                    uar.nota
                FROM usuarios_atividades_respostas uar
                INNER JOIN atividades a ON a.id = uar.atividade_id
                INNER JOIN usuarios u ON u.id = uar.usuario_id AND u.tipo_usuario = 'aluno'
                LEFT JOIN escolas e ON e.id = u.escola_id
                LEFT JOIN anos_letivos al_ar ON al_ar.id = uar.ano_letivo_id
                LEFT JOIN anos_letivos al_u ON al_u.id = u.ano_letivo_id
                WHERE uar.atividade_id = ?
                  AND a.professor_id = ?
                  AND (
                    EXISTS (
                        SELECT 1 FROM vinculos_tutor_aprendiz v
                        WHERE v.professor_id = ?
                          AND v.aluno_id = uar.usuario_id
                          AND v.status = 'ativo'
                    )
                    OR EXISTS (
                        SELECT 1 FROM atividades_atribuidas aa
                        WHERE aa.professor_id = ?
                          AND aa.atividade_id = uar.atividade_id
                          AND (
                            aa.aluno_id = uar.usuario_id
                            OR (
                                aa.grupo_id IS NOT NULL
                                AND EXISTS (
                                    SELECT 1 FROM grupo_alunos ga
                                    WHERE ga.grupo_id = aa.grupo_id AND ga.aluno_id = uar.usuario_id
                                )
                            )
                          )
                    )
                  )
                SQL;

            $params = [$atividadeId, $professorId, $professorId, $professorId];
            if ($disciplinaFiltro > 0) {
                $sql .= ' AND uar.disciplina_id = ?';
                $params[] = $disciplinaFiltro;
            }
            $sql .= ' ORDER BY uar.data_envio DESC, u.nome_completo ASC';

            $rows = $this->db->fetchAllAssociative($sql, $params);
            $list = $this->mapRowsToRespostasAlunosAtividade($rows);

            return $this->successResponse($response, ['respostas' => $list]);
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if ($e->getPrevious()) {
                $msg .= ' | ' . $e->getPrevious()->getMessage();
            }
            return $this->errorResponse($response, $msg, 500);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function mapRowsToRespostasAlunosAtividade(array $rows): array
    {
        $list = [];
        foreach ($rows as $r) {
            $dataEnvio = $r['data_envio'] ?? null;
            $dataFormatada = $dataEnvio ? (new \DateTime((string) $dataEnvio))->format('d/m/Y') : '';
            $anoNome = trim((string) ($r['ano_nome'] ?? ''));
            $anoDisplay = $anoNome;
            if (preg_match('/^(\d+)a$/i', $anoNome, $m)) {
                $anoDisplay = $m[1] . 'º ano';
            } elseif ($anoNome !== '' && preg_match('/^(\d+)/', $anoNome, $m)) {
                $anoDisplay = $m[1] . 'º ano';
            }

            $notaRaw = $r['nota'] ?? null;
            $notaOut = $notaRaw === null
                ? '-'
                : (string) NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($notaRaw);

            $list[] = [
                'id' => (int) ($r['id'] ?? 0),
                'alunoId' => (int) ($r['aluno_id'] ?? 0),
                'nome' => trim((string) ($r['nome_aluno'] ?? '')),
                'escola' => trim((string) ($r['escola_nome'] ?? '')) ?: '—',
                'ano' => $anoDisplay !== '' ? $anoDisplay : '—',
                'data' => $dataFormatada,
                'dataEnvioRaw' => $dataEnvio ? (string) $dataEnvio : '',
                'nota' => $notaOut,
            ];
        }

        return $list;
    }

    /**
     * Taxa de conclusão por disciplina: atribuições deste professor a este aluno (igual métrica «Minhas atividades»).
     *
     * @return list<array{disciplina_id: int, disciplina: string, total_atribuicoes: int, concluidas: int}>
     */
    private function aproveitamentoAtribuicoesPorDisciplinaProfessorAluno(int $professorId, int $alunoId): array
    {
        if ($professorId < 1 || $alunoId < 1) {
            return [];
        }

        try {
            $sql = <<<'SQL'
                SELECT d.id AS disciplina_id,
                       d.nome AS disciplina,
                       COUNT(aa.id) AS total_atribuicoes,
                       SUM(CASE WHEN LOWER(TRIM(aa.status_geral)) = 'concluido' THEN 1 ELSE 0 END) AS concluidas
                FROM atividades_atribuidas aa
                INNER JOIN atividades a ON a.id = aa.atividade_id
                INNER JOIN disciplinas d ON d.id = a.disciplina_id
                WHERE aa.professor_id = ? AND aa.aluno_id = ?
                GROUP BY d.id, d.nome
                HAVING COUNT(aa.id) > 0
                ORDER BY d.nome ASC
                SQL;

            $agg = $this->db->fetchAllAssociative($sql, [$professorId, $alunoId]);
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];
        foreach ($agg as $row) {
            $did = (int) ($row['disciplina_id'] ?? 0);
            $nome = trim((string) ($row['disciplina'] ?? ''));
            $total = (int) ($row['total_atribuicoes'] ?? 0);
            $conc = (int) ($row['concluidas'] ?? 0);
            if ($nome === '' || $total <= 0) {
                continue;
            }
            $out[] = [
                'disciplina_id' => $did,
                'disciplina' => $nome,
                'total_atribuicoes' => $total,
                'concluidas' => $conc,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function mapRowsToRespostasList(array $rows): array
    {
        $list = [];
        foreach ($rows as $r) {
            $dataEnvio = $r['data_envio'] ?? null;
            $dataFormatada = $dataEnvio ? (new \DateTime($dataEnvio))->format('d/m/Y') : '';
            $anoNome = $r['ano_nome'] ?? '';
            $anoSlug = preg_replace('/[^0-9]/', '', $anoNome);
            if ($anoNome && $anoSlug === '' && preg_match('/(\d+)/', $anoNome, $m)) {
                $anoSlug = $m[1];
            }
            $anoDisplay = $anoNome;
            if (preg_match('/^(\d+)a$/i', trim($anoNome), $m)) {
                $anoDisplay = $m[1] . 'º ano';
            } elseif (preg_match('/^(\d+)/', trim($anoNome), $m)) {
                $anoDisplay = $m[1] . 'º ano';
            }

            $notaRaw = $r['nota'] ?? null;
            $notaOut = $notaRaw === null
                ? '-'
                : (string) NotificacaoHelper::normalizarNotaArmazenadaParaEscala100($notaRaw);
            $list[] = [
                'id' => (int) $r['id'],
                'atividade' => $r['atividade'] ?? '',
                'data' => $dataFormatada,
                'disciplina' => $r['disciplina'] ?? '',
                'disciplinaSlug' => $r['disciplinaSlug'] ?? '',
                'disciplinaId' => (int) $r['disciplinaId'],
                'atividadeId' => (int) $r['atividadeId'],
                'ano' => $anoDisplay,
                'anoSlug' => $anoSlug,
                'tema' => $r['tema'] ?? '',
                'nota' => $notaOut,
                'professor' => 'meus',
            ];
        }

        return $list;
    }

    /**
     * GET /exercicios/respostas/{disciplina_id}/{atividade_id}
     * Respostas gravadas do utilizador (exercicios_respostas), ordenadas por exercicio_id e id DESC.
     * Não inclui gabarito (coordenada_correta) — isso está em atividades_exercicios / JSON da atividade.
     * Array vazio é esperado se ainda não houve submissão ou não há linhas para este utilizador.
     */
    public function listarPorAtividade(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $disciplinaId = (int) ($args['disciplina_id'] ?? 0);
            $atividadeId = (int) ($args['atividade_id'] ?? 0);
            if ($disciplinaId < 0 || $atividadeId < 0) {
                return $this->errorResponse($response, 'disciplina_id e atividade_id são obrigatórios e devem ser >= 0', 400);
            }

            $sql = <<<'SQL'
                SELECT er.id,
                       er.exercicio_id,
                       er.tipo_exercicio,
                       er.resposta_escolha,
                       er.resposta_booleana,
                       er.coordenada_x,
                       er.coordenada_y,
                       er.coordenadas_json,
                       er.resposta_ordem_json,
                       er.relacionamentos_json,
                       er.frase_completa,
                       er.lacunas_json,
                       er.status_resposta,
                       er.created_at
                FROM exercicios_respostas er
                WHERE er.usuario_id = ?
                  AND er.disciplina_id = ?
                  AND er.atividade_id = ?
                ORDER BY er.exercicio_id ASC, er.id DESC
                SQL;

            $rows = $this->db->fetchAllAssociative($sql, [$userId, $disciplinaId, $atividadeId]);
            return $this->successResponse($response, ['respostas' => $rows]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /exercicios/coordenadas-corretas-por-ids
     * Body: { "ids": [1,2,3] } — lê atividades_exercicios (SELECT * + aliases tipo coordenadas_corretas) para revisão/aprender.
     */
    public function coordenadasCorretasPorIds(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?? [];
            }
            $ids = $data['ids'] ?? $data['exercicio_ids'] ?? [];
            if (!is_array($ids)) {
                return $this->errorResponse($response, 'ids deve ser um array de inteiros', 400);
            }
            $ids = array_values(array_unique(array_filter(array_map(static fn ($v) => (int) $v, $ids), static fn ($v) => $v > 0)));
            if (count($ids) > 80) {
                return $this->errorResponse($response, 'Máximo 80 exercícios por pedido', 400);
            }
            if ($ids === []) {
                return $this->successResponse($response, ['por_id' => new \stdClass()]);
            }
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = 'SELECT * FROM atividades_exercicios WHERE id IN (' . $placeholders . ')';
            $rows = $this->db->fetchAllAssociative($sql, $ids);
            $porId = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $row = CoordenadaCorretaMerge::mergeIntoCoordenadaCorreta($row);
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $rawCoord = $row['coordenada_correta'] ?? null;
                $lista = ImageMultiRegions::coordenadaCorretaListForClient($rawCoord);
                $porId[(string) $id] = $lista;
            }

            return $this->successResponse($response, ['por_id' => $porId]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /exercicios/respostas
     * Body: { disciplina_id, atividade_id, respostas: [ { exercicio_id, tipo_exercicio, resposta_escolha?, resposta_booleana?, coordenada_x?, coordenada_y?, resposta_ordem_json?, relacionamentos_json?, frase_completa?, lacunas_json? } ] }
     * Insere um registo em exercicios_respostas por cada exercício; apenas o campo relevante ao tipo é preenchido.
     * Também insere um resumo em usuarios_atividades_respostas (relacionado).
     */
    public function salvar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?? [];
            }

            $disciplinaId = (int) ($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0);
            $atividadeId = (int) ($data['atividade_id'] ?? $data['atividadeId'] ?? 0);
            $respostas = $data['respostas'] ?? [];
            // Modo da submissão (aprender|praticar): usado para gravar progresso permanente
            // em usuarios_atividades_progresso. Valor ausente/inválido é ignorado.
            $modoEnviado = strtolower(trim((string) ($data['modo'] ?? $data['modo_exercicio'] ?? '')));
            $modo = in_array($modoEnviado, ['aprender', 'praticar'], true) ? $modoEnviado : null;
            $respostasByPage = $data['respostas_by_page'] ?? $data['respostasByPage'] ?? null;
            if (is_string($respostasByPage)) {
                $decoded = json_decode($respostasByPage, true);
                $respostasByPage = is_array($decoded) ? $decoded : null;
            }

            if ($disciplinaId < 0 || $atividadeId < 0) {
                return $this->errorResponse($response, 'disciplina_id e atividade_id são obrigatórios e devem ser >= 0', 400);
            }

            // Se enviou respostas_by_page (objeto: número da página → resposta), converter para respostas usando ordem_exercicios
            if ($respostasByPage !== null && is_array($respostasByPage)) {
                $respostas = $this->converterRespostasByPageParaArray($disciplinaId, $atividadeId, $respostasByPage);
            }

            if (!is_array($respostas)) {
                return $this->errorResponse($response, 'respostas deve ser um array (ou envie respostas_by_page no formato { "3": "B", "4": "true", ... })', 400);
            }

            $tiposValidos = ['introducao', 'video', 'multiple_choice', 'true_false', 'drag_order', 'map_drag', 'image_multi_points', 'column_matching', 'text_input', 'fill_blanks'];

            // Tipos que NÃO gravam em exercicios_respostas (apenas conteúdo, sem resposta a corrigir)
            $tiposSemResposta = ['video', 'introducao'];

            $this->db->beginTransaction();
            try {
                $inseridos = 0;
                $acertouCount = 0;
                $totalRespondidas = 0;
                foreach ($respostas as $item) {
                    $exercicioId = (int) ($item['exercicio_id'] ?? $item['exercicioId'] ?? 0);
                    $tipoExercicio = $item['tipo_exercicio'] ?? $item['tipo'] ?? '';
                    $tipoExercicio = strtolower(trim((string) $tipoExercicio));

                    if ($exercicioId <= 0) {
                        continue;
                    }
                    if (!in_array($tipoExercicio, $tiposValidos, true)) {
                        $tipoExercicio = 'introducao';
                    }

                    // Não inserir respostas para exercícios do tipo video e introducao
                    if (in_array($tipoExercicio, $tiposSemResposta, true)) {
                        continue;
                    }

                    $row = [
                        'usuario_id' => $userId,
                        'disciplina_id' => $disciplinaId,
                        'atividade_id' => $atividadeId,
                        'exercicio_id' => $exercicioId,
                        'tipo_exercicio' => $tipoExercicio,
                        'resposta_escolha' => null,
                        'resposta_booleana' => null,
                        'coordenada_x' => null,
                        'coordenada_y' => null,
                        'coordenadas_json' => null,
                        'resposta_ordem_json' => null,
                        'relacionamentos_json' => null,
                        'frase_completa' => null,
                        'lacunas_json' => null,
                        'status_resposta' => null,
                    ];

                    if (isset($item['resposta_escolha']) && $item['resposta_escolha'] !== null && $item['resposta_escolha'] !== '') {
                        $row['resposta_escolha'] = (string) $item['resposta_escolha'];
                    }
                    if (isset($item['resposta_booleana'])) {
                        $row['resposta_booleana'] = $item['resposta_booleana'] ? 1 : 0;
                    }
                    if (isset($item['coordenada_x']) && $item['coordenada_x'] !== null) {
                        $row['coordenada_x'] = (int) $item['coordenada_x'];
                    }
                    if (isset($item['coordenada_y']) && $item['coordenada_y'] !== null) {
                        $row['coordenada_y'] = (int) $item['coordenada_y'];
                    }
                    if (isset($item['coordenadas_json'])) {
                        $val = $item['coordenadas_json'];
                        $row['coordenadas_json'] = is_string($val) ? $val : json_encode($val);
                    }
                    if (isset($item['resposta_ordem_json'])) {
                        $val = $item['resposta_ordem_json'];
                        $row['resposta_ordem_json'] = is_string($val) ? $val : json_encode($val);
                    }
                    if (isset($item['relacionamentos_json'])) {
                        $val = $item['relacionamentos_json'];
                        $row['relacionamentos_json'] = is_string($val) ? $val : json_encode($val);
                    }
                    if (isset($item['frase_completa']) && $item['frase_completa'] !== null && $item['frase_completa'] !== '') {
                        $row['frase_completa'] = (string) $item['frase_completa'];
                    }
                    if (isset($item['lacunas_json'])) {
                        $val = $item['lacunas_json'];
                        $row['lacunas_json'] = is_string($val) ? $val : json_encode($val);
                    }

                    // status_resposta: usar o valor enviado pelo frontend (congruente com a página final); senão calcular no backend
                    $statusEnviado = $item['status_resposta'] ?? $item['statusResposta'] ?? null;
                    if ($statusEnviado === 'acertou' || $statusEnviado === 'errou') {
                        $row['status_resposta'] = $statusEnviado;
                    } else {
                        $exercicioRow = $this->buscarExercicioGeral($exercicioId);
                        $row['status_resposta'] = $this->computarStatusResposta($exercicioRow, $tipoExercicio, $item, $row);
                    }

                    $totalRespondidas++;
                    if (($row['status_resposta'] ?? '') === 'acertou') {
                        $acertouCount++;
                    }

                    try {
                        $this->db->insert('exercicios_respostas', $row);
                        $inseridos++;
                    } catch (\Throwable $e) {
                        $msgInsert = strtolower((string) $e->getMessage());
                        $erroFkExercicio = str_contains($msgInsert, 'fk_uer_exercicio')
                            || str_contains($msgInsert, 'exercicio_id')
                            || str_contains($msgInsert, 'foreign key');
                        if (!$erroFkExercicio) {
                            throw $e;
                        }
                        // Compatibilidade: em alguns ambientes o FK de exercicios_respostas
                        // ainda aponta para exercicios_geral. Nesses casos, mantém o fluxo
                        // e grava pelo menos o resumo em usuarios_atividades_respostas.
                    }
                }

                // Resumo na tabela usuarios_atividades_respostas (relacionada com exercicios_respostas)
                if ($totalRespondidas > 0) {
                    $nota = $totalRespondidas > 0 ? round(($acertouCount / $totalRespondidas) * 100, 1) : 0.0;
                    $atividadeRow = $this->db->fetchAssociative('SELECT ano_letivo_id FROM atividades WHERE id = ?', [$atividadeId]);
                    $anoLetivoId = $atividadeRow !== false && isset($atividadeRow['ano_letivo_id']) ? (int) $atividadeRow['ano_letivo_id'] : null;
                    try {
                        $this->db->insert('usuarios_atividades_respostas', [
                            'usuario_id' => $userId,
                            'atividade_id' => $atividadeId,
                            'disciplina_id' => $disciplinaId,
                            'ano_letivo_id' => $anoLetivoId ?: null,
                            'data_envio' => date('Y-m-d H:i:s'),
                            'nota' => $nota,
                            'total_questoes' => $totalRespondidas,
                            'corretas' => $acertouCount,
                        ]);
                    } catch (\Throwable $e) {
                        // Em ambientes com chave única por usuário+atividade+disciplina,
                        // atualiza o registro existente em vez de ignorar a nova tentativa.
                        $msg = strtolower((string) $e->getMessage());
                        $isDuplicate = str_contains($msg, 'duplicate')
                            || str_contains($msg, 'unique')
                            || str_contains($msg, '23000')
                            || str_contains($msg, 'unique_usuario_atividade')
                            || str_contains($msg, 'idx_usuario_atividade');
                        if ($isDuplicate) {
                            $this->db->update(
                                'usuarios_atividades_respostas',
                                [
                                    'ano_letivo_id' => $anoLetivoId ?: null,
                                    'data_envio' => date('Y-m-d H:i:s'),
                                    'nota' => $nota,
                                    'total_questoes' => $totalRespondidas,
                                    'corretas' => $acertouCount,
                                ],
                                [
                                    'usuario_id' => $userId,
                                    'atividade_id' => $atividadeId,
                                    'disciplina_id' => $disciplinaId,
                                ]
                            );
                        } else {
                            // Tabela pode não existir ainda; não falha o fluxo principal.
                            if (
                                !str_contains($msg, 'usuarios_atividades_respostas')
                                && !str_contains($msg, 'doesn\'t exist')
                                && !str_contains($msg, 'does not exist')
                                && !str_contains($msg, 'base table')
                            ) {
                                throw $e;
                            }
                        }
                    }
                }

                if ($totalRespondidas > 0 && $atividadeId > 0) {
                    try {
                        NotificacaoHelper::removerAtividadeConcluidaPayloadNovasAtividadesAnoLetivo(
                            $this->db,
                            (int) $userId,
                            $atividadeId
                        );
                    } catch (\Throwable $e) {
                        // Não bloquear o envio das respostas por falha auxiliar nas notificações.
                    }
                }

                // Marca conclusão permanente do modo em `usuarios_atividades_progresso`.
                // Restrições:
                //  - só para utilizadores do tipo `aluno`: o professor que testa a sua própria
                //    atividade pode submeter respostas (para ver a nota) mas NUNCA deve ter
                //    progresso registado;
                //  - idempotente via COALESCE: preserva o timestamp da primeira conclusão (evento único).
                $tipoUsuarioProg = strtolower((string) (
                    $request->getAttribute('user_type')
                    ?? $request->getAttribute('tipo_usuario')
                    ?? ''
                ));
                if (
                    $modo !== null
                    && $atividadeId > 0
                    && $disciplinaId > 0
                    && $tipoUsuarioProg === 'aluno'
                ) {
                    $colunaModo = $modo === 'aprender' ? 'aprender_concluido_em' : 'praticar_concluido_em';
                    try {
                        $this->db->executeStatement(
                            "INSERT INTO usuarios_atividades_progresso
                                (usuario_id, atividade_id, disciplina_id, {$colunaModo})
                             VALUES (?, ?, ?, NOW())
                             ON DUPLICATE KEY UPDATE {$colunaModo} = COALESCE({$colunaModo}, NOW())",
                            [$userId, $atividadeId, $disciplinaId]
                        );
                    } catch (\Throwable $e) {
                        // Não bloquear a submissão por falha auxiliar no registo de progresso.
                        // Em ambientes em que a tabela ainda não foi migrada, simplesmente ignora.
                    }
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Respostas gravadas com sucesso',
                    'inseridos' => $inseridos,
                    'total_processados' => $totalRespondidas,
                ], 201);
            } catch (\Exception $e) {
                $this->db->rollBack();
                throw $e;
            }
        } catch (\Exception $e) {
            $msg = $e->getMessage();
            if ($e->getPrevious()) {
                $msg .= ' | ' . $e->getPrevious()->getMessage();
            }
            return $this->errorResponse($response, $msg, 500);
        }
    }

    /**
     * POST /atividades/aprender/concluir
     * Body: { disciplina_id, atividade_id }
     *
     * Marca o modo Aprender como concluído para a atividade, sem exigir submissão de respostas.
     * Usado pelo fluxo de "Aprender só com introdução/vídeo" (sem perguntas), onde a conclusão
     * acontece ao carregar a última página.
     *
     * Idempotente: COALESCE preserva o timestamp original (evento permanente, gravado uma vez).
     */
    public function marcarAprenderConcluido(Request $request, Response $response): Response
    {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            // Progresso é exclusivo de alunos. Professor a pré-visualizar uma atividade
            // própria nunca a "conclui" — devolvemos 200 com `persistido: false`.
            $tipoUsuarioMa = strtolower((string) (
                $request->getAttribute('user_type')
                ?? $request->getAttribute('tipo_usuario')
                ?? ''
            ));
            if ($tipoUsuarioMa !== 'aluno') {
                return $this->successResponse($response, [
                    'message' => 'Conclusão ignorada (apenas alunos)',
                    'persistido' => false,
                ]);
            }

            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?? [];
            }

            $disciplinaId = (int) ($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0);
            $atividadeId = (int) ($data['atividade_id'] ?? $data['atividadeId'] ?? 0);

            if ($disciplinaId <= 0 || $atividadeId <= 0) {
                return $this->errorResponse(
                    $response,
                    'disciplina_id e atividade_id são obrigatórios e devem ser > 0',
                    400
                );
            }

            try {
                $this->db->executeStatement(
                    'INSERT INTO usuarios_atividades_progresso
                        (usuario_id, atividade_id, disciplina_id, aprender_concluido_em)
                     VALUES (?, ?, ?, NOW())
                     ON DUPLICATE KEY UPDATE aprender_concluido_em = COALESCE(aprender_concluido_em, NOW())',
                    [$userId, $atividadeId, $disciplinaId]
                );
            } catch (\Throwable $e) {
                // Em ambientes em que a tabela ainda não foi migrada, registamos
                // mas devolvemos sucesso para não bloquear a UX. O cálculo de
                // conclusão noutros lugares também é tolerante a essa ausência.
                return $this->successResponse($response, [
                    'message' => 'Aprender concluído (sem persistência: tabela indisponível)',
                    'persistido' => false,
                ]);
            }

            return $this->successResponse($response, [
                'message' => 'Aprender concluído',
                'persistido' => true,
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Converte respostas_by_page (objeto página → valor) em array de itens para inserção.
     * Formato esperado: { "3": "B", "4": "true", "5": ["1","2","3","4"], "6": { "x": 117.5, "y": 67.6667 }, "7": [...], "8": ["transporte","poluição"], "9": ["correta","segurança"] }
     * A chave é o número da página (1-based); o valor depende do tipo do exercício nessa página.
     *
     * @param array<string, mixed> $respostasByPage
     * @return array<int, array<string, mixed>>
     */
    private function converterRespostasByPageParaArray(int $disciplinaId, int $atividadeId, array $respostasByPage): array
    {
        $ordemRow = $this->db->fetchAssociative(
            'SELECT ordem_json FROM ordem_exercicios WHERE disciplina_id = ? AND atividade_id = ?',
            [$disciplinaId, $atividadeId],
            [\Doctrine\DBAL\ParameterType::INTEGER, \Doctrine\DBAL\ParameterType::INTEGER]
        );
        if (!$ordemRow || empty($ordemRow['ordem_json'])) {
            return [];
        }
        $ordemIds = is_string($ordemRow['ordem_json']) ? json_decode($ordemRow['ordem_json'], true) : $ordemRow['ordem_json'];
        if (!is_array($ordemIds)) {
            return [];
        }
        $ordemIds = array_values(array_map('intval', $ordemIds));
        if (empty($ordemIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ordemIds), '?'));
        $rows = $this->db->fetchAllAssociative(
            'SELECT id, tipo AS tipo_exercicio FROM atividades_exercicios WHERE id IN (' . $placeholders . ')',
            $ordemIds
        );
        $idParaTipo = [];
        foreach ($rows as $r) {
            $idParaTipo[(int) $r['id']] = strtolower(trim((string) ($r['tipo_exercicio'] ?? '')));
        }

        $respostas = [];
        foreach ($respostasByPage as $pageStr => $valor) {
            $pageNum = (int) $pageStr;
            $index = $pageNum - 1;
            if ($index < 0 || $index >= count($ordemIds)) {
                continue;
            }
            $exercicioId = $ordemIds[$index];
            $tipo = $idParaTipo[$exercicioId] ?? 'introducao';
            if ($tipo === 'introducao' || $tipo === 'video') {
                continue;
            }

            $item = ['exercicio_id' => $exercicioId, 'tipo_exercicio' => $tipo];

            if ($tipo === 'multiple_choice' && (is_string($valor) || is_numeric($valor))) {
                $item['resposta_escolha'] = (string) $valor;
            } elseif ($tipo === 'true_false') {
                $item['resposta_booleana'] = $valor === true || $valor === 'true' || $valor === 1;
            } elseif ($tipo === 'drag_order' && is_array($valor)) {
                $item['resposta_ordem_json'] = $valor;
            } elseif ($tipo === 'map_drag' && is_array($valor) && isset($valor['x'], $valor['y'])) {
                $item['coordenada_x'] = (int) round((float) $valor['x']);
                $item['coordenada_y'] = (int) round((float) $valor['y']);
            } elseif ($tipo === 'image_multi_points' && is_array($valor)) {
                // Manter coordenadas em 0-1 (float) para comparação com tolerância no espaço normalizado
                $item['coordenadas_json'] = array_values(array_map(function ($pt) {
                    return [
                        'x' => isset($pt['x']) ? (float) $pt['x'] : 0.0,
                        'y' => isset($pt['y']) ? (float) $pt['y'] : 0.0,
                    ];
                }, $valor));
            } elseif ($tipo === 'column_matching' && is_array($valor)) {
                $item['relacionamentos_json'] = $valor;
            } elseif (($tipo === 'text_input' || $tipo === 'fill_blanks') && is_array($valor)) {
                $lacunas = [];
                foreach ($valor as $i => $v) {
                    if (is_array($v) && isset($v['posicao'], $v['palavra'])) {
                        $lacunas[] = $v;
                    } elseif (is_array($v) && isset($v['posicao'])) {
                        $lacunas[] = ['posicao' => (int) $v['posicao'], 'palavra' => (string) ($v['texto'] ?? $v['palavra'] ?? '')];
                    } else {
                        $lacunas[] = ['posicao' => $i, 'palavra' => (string) $v];
                    }
                }
                $item['lacunas_json'] = $lacunas;
            }

            $respostas[] = $item;
        }

        return $respostas;
    }

    /**
     * Busca uma linha de exercicios_geral pelo id.
     * @return array<string, mixed>|null
     */
    private function buscarExercicioGeral(int $exercicioId): ?array
    {
        // Fonte principal atual: atividades_exercicios (SELECT * para incluir colunas com nome alternativo do JSON de regiões)
        $row = $this->db->fetchAssociative(
            'SELECT * FROM atividades_exercicios WHERE id = ?',
            [$exercicioId]
        );
        if ($row !== false) {
            if (!array_key_exists('resposta_correta_json', $row) && array_key_exists('resposta_correta', $row)) {
                $row['resposta_correta_json'] = $row['resposta_correta'];
            }
            if (!array_key_exists('relacionamentos_json', $row) && array_key_exists('relacionamentos_corretos', $row)) {
                $row['relacionamentos_json'] = $row['relacionamentos_corretos'];
            }
            $row['tipo_exercicio'] = $row['tipo_exercicio'] ?? $row['tipo'] ?? null;
            $row = CoordenadaCorretaMerge::mergeIntoCoordenadaCorreta($row);
        }
        if ($row !== false && isset($row['coordenada_correta']) && is_string($row['coordenada_correta'])) {
            $dec = json_decode($row['coordenada_correta'], true);
            if (is_array($dec) && isset($dec[0]) && is_array($dec[0])) {
                $row['coordenada_correta_json'] = $dec;
            } elseif (is_array($dec) && isset($dec['x'], $dec['y'])) {
                $row['coordenada_x'] = $row['coordenada_x'] ?? (int) $dec['x'];
                $row['coordenada_y'] = $row['coordenada_y'] ?? (int) $dec['y'];
            }
        }
        if ($row !== false) {
            return $row;
        }

        // Fallback legado: exercicios_geral
        $legacy = $this->db->fetchAssociative('SELECT * FROM exercicios_geral WHERE id = ?', [$exercicioId]);
        return $legacy !== false ? $legacy : null;
    }

    /**
     * Compara a resposta do utilizador com a resposta correta e devolve 'acertou' ou 'errou'.
     * @param array<string, mixed>|null $exercicioRow linha de exercicios_geral
     * @param array<string, mixed> $item item do body (resposta do utilizador)
     * @param array<string, mixed> $row row já preenchida (valores normalizados)
     */
    private function computarStatusResposta(?array $exercicioRow, string $tipoExercicio, array $item, array $row): string
    {
        if ($exercicioRow === null) {
            return 'errou';
        }

        switch ($tipoExercicio) {
            case 'multiple_choice':
                $respostaUser = $row['resposta_escolha'] ?? $item['resposta_escolha'] ?? null;
                $corretaJson = $exercicioRow['resposta_correta_json'] ?? null;
                if ($respostaUser === null || $corretaJson === null) {
                    return 'errou';
                }
                $corretas = is_string($corretaJson) ? json_decode($corretaJson, true) : $corretaJson;
                if (!is_array($corretas)) {
                    $corretas = $corretas !== null ? [$corretas] : [];
                }
                $corretasStr = array_map('strval', $corretas);
                return in_array((string) $respostaUser, $corretasStr, true) ? 'acertou' : 'errou';

            case 'true_false':
                $respostaUser = $row['resposta_booleana'] ?? $item['resposta_booleana'] ?? null;
                $correta = null;
                if (isset($exercicioRow['resposta_booleana'])) {
                    $correta = (int) $exercicioRow['resposta_booleana'];
                } elseif (isset($exercicioRow['resposta_correta_json'])) {
                    $rawCorreta = $exercicioRow['resposta_correta_json'];
                    if (is_string($rawCorreta)) {
                        $decoded = json_decode($rawCorreta, true);
                        if (is_array($decoded) && isset($decoded[0])) {
                            $rawCorreta = $decoded[0];
                        } elseif ($decoded !== null) {
                            $rawCorreta = $decoded;
                        }
                    }
                    $correta = ($rawCorreta === true || $rawCorreta === 1 || $rawCorreta === '1' || $rawCorreta === 'true') ? 1 : 0;
                }
                if ($respostaUser === null && !isset($item['resposta_booleana'])) {
                    return 'errou';
                }
                $userVal = isset($item['resposta_booleana']) ? ($item['resposta_booleana'] ? 1 : 0) : (int) $respostaUser;
                return ($correta !== null && $userVal === $correta) ? 'acertou' : 'errou';

            case 'drag_order':
                $respostaUser = $row['resposta_ordem_json'] ?? $item['resposta_ordem_json'] ?? null;
                $corretaJson = $exercicioRow['resposta_correta_json'] ?? null;
                if ($respostaUser === null || $corretaJson === null) {
                    return 'errou';
                }
                $userArr = is_string($respostaUser) ? json_decode($respostaUser, true) : $respostaUser;
                $corretaArr = is_string($corretaJson) ? json_decode($corretaJson, true) : $corretaJson;
                if (!is_array($userArr) || !is_array($corretaArr) || count($userArr) !== count($corretaArr)) {
                    return 'errou';
                }
                // Alinhado ao frontend: comparação elemento a elemento como string (userAnswer[index] === correctId)
                foreach ($corretaArr as $i => $correctId) {
                    if ((string) ($userArr[$i] ?? '') !== (string) $correctId) {
                        return 'errou';
                    }
                }
                return 'acertou';

            case 'map_drag':
                // Alinhado ao frontend: distância euclidiana <= 40px (mesma lógica da página final)
                $ux = (float) ($row['coordenada_x'] ?? $item['coordenada_x'] ?? 0);
                $uy = (float) ($row['coordenada_y'] ?? $item['coordenada_y'] ?? 0);
                $cx = (float) ($exercicioRow['coordenada_x'] ?? 0);
                $cy = (float) ($exercicioRow['coordenada_y'] ?? 0);
                if ($cx == 0 && $cy == 0) {
                    return ($ux != 0 || $uy != 0) ? 'acertou' : 'errou';
                }
                $distance = sqrt(($ux - $cx) ** 2 + ($uy - $cy) ** 2);
                return $distance <= 40 ? 'acertou' : 'errou';

            case 'image_multi_points':
                $userPoints = $row['coordenadas_json'] ?? $item['coordenadas_json'] ?? null;
                if ($userPoints === null) {
                    return 'errou';
                }
                $userArr = is_string($userPoints) ? json_decode($userPoints, true) : $userPoints;
                if (!is_array($userArr)) {
                    return 'errou';
                }
                $correctRaw = $exercicioRow['coordenada_correta'] ?? null;
                $regions = ImageMultiRegions::regionsFromCoordenadaCorreta($correctRaw);
                if (count($regions) === 0) {
                    return count($userArr) > 0 ? 'acertou' : 'errou';
                }
                return ImageMultiRegions::matchUserPointsToRegions($userArr, $regions) ? 'acertou' : 'errou';

            case 'column_matching':
                $respostaUser = $row['relacionamentos_json'] ?? $item['relacionamentos_json'] ?? null;
                $corretaJson = $exercicioRow['relacionamentos_json'] ?? null;
                if ($respostaUser === null || $corretaJson === null) {
                    return 'errou';
                }
                $userArr = is_string($respostaUser) ? json_decode($respostaUser, true) : $respostaUser;
                $corretaArr = is_string($corretaJson) ? json_decode($corretaJson, true) : $corretaJson;
                if (!is_array($userArr) || !is_array($corretaArr) || count($userArr) !== count($corretaArr)) {
                    return 'errou';
                }
                // Alinhado ao frontend: todos os pares corretos presentes (esquerda/direita como string)
                foreach ($corretaArr as $correctRel) {
                    $ce = (string) ($correctRel['esquerda'] ?? $correctRel['left'] ?? '');
                    $cd = (string) ($correctRel['direita'] ?? $correctRel['right'] ?? '');
                    $found = false;
                    foreach ($userArr as $userRel) {
                        $ue = (string) ($userRel['esquerda'] ?? $userRel['left'] ?? '');
                        $ud = (string) ($userRel['direita'] ?? $userRel['right'] ?? '');
                        if ($ue === $ce && $ud === $cd) {
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        return 'errou';
                    }
                }
                return 'acertou';

            case 'text_input':
                // Alinhado ao frontend: lacunas com resposta_correta, comparação posição a posição case-insensitive
                $respostaUser = $row['lacunas_json'] ?? $item['lacunas_json'] ?? null;
                $lacunasExercicio = $exercicioRow['lacunas_json'] ?? null;
                if ($respostaUser === null) {
                    return 'errou';
                }
                $userLacunas = is_string($respostaUser) ? json_decode($respostaUser, true) : $respostaUser;
                if (!is_array($userLacunas)) {
                    return 'errou';
                }
                $corretasPorPosicao = [];
                if ($lacunasExercicio !== null) {
                    $lacunas = is_string($lacunasExercicio) ? json_decode($lacunasExercicio, true) : $lacunasExercicio;
                    if (is_array($lacunas)) {
                        foreach ($lacunas as $l) {
                            $pos = $l['posicao'] ?? null;
                            if ($pos === null) {
                                continue;
                            }
                            $aceites = [];
                            if (!empty($l['respostas_aceites']) && is_array($l['respostas_aceites'])) {
                                foreach ($l['respostas_aceites'] as $a) {
                                    $t = strtolower(trim((string) $a));
                                    if ($t !== '') {
                                        $aceites[] = $t;
                                    }
                                }
                            } else {
                                $palavra = $l['resposta_correta'] ?? $l['palavra'] ?? null;
                                if ($palavra !== null && trim((string) $palavra) !== '') {
                                    $aceites[] = strtolower(trim((string) $palavra));
                                }
                            }
                            if ($aceites !== []) {
                                $corretasPorPosicao[(int) $pos] = $aceites;
                            }
                        }
                    }
                }
                if (empty($corretasPorPosicao)) {
                    return (count($userLacunas) > 0) ? 'acertou' : 'errou';
                }
                $userPorPosicao = [];
                foreach ($userLacunas as $i => $v) {
                    if (is_array($v)) {
                        $pos = $v['posicao'] ?? $i;
                        $palavra = $v['palavra'] ?? $v['texto'] ?? '';
                    } else {
                        $pos = $i;
                        $palavra = (string) $v;
                    }
                    $userPorPosicao[(int) $pos] = strtolower(trim($palavra));
                }
                foreach ($corretasPorPosicao as $idx => $aceitesLista) {
                    $recebido = $userPorPosicao[$idx] ?? '';
                    if (!is_array($aceitesLista)) {
                        $aceitesLista = [(string) $aceitesLista];
                    }
                    $ok = false;
                    foreach ($aceitesLista as $esp) {
                        if ($recebido === strtolower(trim((string) $esp))) {
                            $ok = true;
                            break;
                        }
                    }
                    if (!$ok) {
                        return 'errou';
                    }
                }
                return 'acertou';

            case 'fill_blanks':
                $respostaUser = $row['lacunas_json'] ?? $item['lacunas_json'] ?? null;
                $lacunasCorretas = $exercicioRow['lacunas_json'] ?? null;
                if ($respostaUser === null || $lacunasCorretas === null) {
                    return 'errou';
                }
                $userLacunas = is_string($respostaUser) ? json_decode($respostaUser, true) : $respostaUser;
                $corretasLacunas = is_string($lacunasCorretas) ? json_decode($lacunasCorretas, true) : $lacunasCorretas;
                if (!is_array($userLacunas) || !is_array($corretasLacunas)) {
                    return 'errou';
                }
                // Alinhado ao frontend: correct = lacunas.map(l => l.palavra).sort(); same length && every correct in user
                $palavrasCorretas = [];
                foreach ($corretasLacunas as $l) {
                    $palavra = $l['palavra'] ?? $l['resposta_correta'] ?? null;
                    if ($palavra !== null) {
                        $palavrasCorretas[] = strtolower(trim((string) $palavra));
                    }
                }
                $palavrasUser = [];
                foreach ($userLacunas as $l) {
                    if (is_array($l)) {
                        $palavrasUser[] = strtolower(trim((string) ($l['palavra'] ?? $l['texto'] ?? '')));
                    } else {
                        $palavrasUser[] = strtolower(trim((string) $l));
                    }
                }
                sort($palavrasCorretas);
                sort($palavrasUser);
                if (count($palavrasCorretas) !== count($palavrasUser)) {
                    return 'errou';
                }
                foreach ($palavrasCorretas as $esperado) {
                    $idx = array_search($esperado, $palavrasUser, true);
                    if ($idx === false) {
                        return 'errou';
                    }
                    unset($palavrasUser[$idx]);
                    $palavrasUser = array_values($palavrasUser);
                }
                return 'acertou';

            default:
                return 'errou';
        }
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
