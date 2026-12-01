<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;

class AtribuicoesController
{
    private Connection $db;
    private const LIMITE_ATIVIDADES_POR_NOTIFICACAO = 3;
    private const JANELA_RECENTE_HORAS = 48;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * POST /atribuicoes - (Professor) Atribui uma atividade a um aluno ou grupo
     */
    public function criar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem atribuir atividades.', 403);
            }

            $data = $request->getParsedBody();

            if (empty($data['atividade_id']) || (empty($data['aluno_id']) && empty($data['grupo_id']))) {
                return $this->errorResponse($response, 'ID da atividade e ID do aluno ou grupo são obrigatórios', 400);
            }

            // Verifica se a atividade existe e pertence ao professor
            $atividade = $this->db->fetchAssociative(
                'SELECT * FROM atividades WHERE id = ? AND (professor_id = ? OR eh_oficial = 1)',
                [$data['atividade_id'], $userId]
            );

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada ou sem permissão para a atribuir', 404);
            }

            // Fase D.2 do plano "Rascunho real end-to-end" (Jun 2026) — defesa em
            // profundidade: o frontend ja filtra rascunhos do modal de atribuir, mas
            // este endpoint nao confia no cliente. Se chegar ca uma tentativa de
            // atribuir uma rascunho (cliente fora-de-data, request manual, bot),
            // devolvemos 422 com `code` machine-readable para o frontend conseguir
            // mapear a mensagem se for preciso. 422 (e nao 409/400) porque a entidade
            // existe e o request e bem formado — so a regra de negocio falha.
            if ((int) ($atividade['eh_rascunho'] ?? 0) === 1) {
                $payload = [
                    'success' => false,
                    'error' => true,
                    'code' => 'atividade_em_rascunho',
                    'message' => 'Esta atividade está em rascunho e não pode ser atribuída. Publique-a primeiro.',
                ];
                $response->getBody()->write(json_encode($payload));
                return $response->withStatus(422)->withHeader('Content-Type', 'application/json');
            }

            $this->db->beginTransaction();

            try {
                $disciplinaNome = '';
                try {
                    $disciplinaNome = (string) ($this->db->fetchOne(
                        'SELECT d.nome FROM disciplinas d INNER JOIN atividades a ON a.disciplina_id = d.id WHERE a.id = ? LIMIT 1',
                        [(int) $data['atividade_id']]
                    ) ?? '');
                    $disciplinaNome = trim($disciplinaNome);
                } catch (\Throwable $e) {
                    $disciplinaNome = '';
                }
                $atividadePayload = [
                    'id' => (int) ($atividade['id'] ?? 0),
                    'titulo' => (string) ($atividade['titulo'] ?? 'Atividade'),
                    'disciplina' => $disciplinaNome,
                    'descricao' => (string) ($atividade['descricao'] ?? ''),
                ];

                if (!empty($data['aluno_id'])) {
                    // Atribuição individual
                    $this->db->insert('atividades_atribuidas', [
                        'atividade_id' => $data['atividade_id'],
                        'professor_id' => $userId,
                        'aluno_id' => $data['aluno_id'],
                        'grupo_id' => null,
                        'status_geral' => 'pendente'
                    ]);

                    $atribuicaoId = $this->db->lastInsertId();

                    $payloadExtra = [
                        'atividade_id' => (int) ($atividadePayload['id'] ?? 0),
                        'atividade_titulo' => (string) ($atividadePayload['titulo'] ?? 'Atividade'),
                        'disciplina' => (string) ($atividadePayload['disciplina'] ?? ''),
                        'descricao' => (string) ($atividadePayload['descricao'] ?? ''),
                        'atividades' => [$atividadePayload],
                    ];

                    // Cria notificação para o aluno (remetente = professor; entidade = atribuição)
                    $this->criarNotificacao(
                        (int) $data['aluno_id'],
                        'nova_atividade_individual',
                        "Nova atividade atribuída: {$atividade['titulo']}",
                        "/atribuicoes/{$atribuicaoId}",
                        (int) $userId,
                        'atribuicao',
                        (int) $atribuicaoId,
                        json_encode($payloadExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    );

                } else {
                    // Validar disciplina: não permitir atribuir atividade de uma disciplina em grupo de outra disciplina.
                    $ginfo = $this->db->fetchAssociative(
                        'SELECT g.disciplina_id, d.nome AS grupo_disciplina_nome
                         FROM grupos g
                         LEFT JOIN disciplinas d ON d.id = g.disciplina_id
                         WHERE g.id = ? LIMIT 1',
                        [(int) $data['grupo_id']]
                    );
                    if (!$ginfo) {
                        return $this->errorResponse($response, 'Grupo não encontrado.', 404);
                    }
                    $grupoDiscId = $ginfo['disciplina_id'];
                    $grupoDiscIdInt = ($grupoDiscId === null) ? null : (int) $grupoDiscId;
                    $atividadeDiscIdInt = isset($atividade['disciplina_id']) && $atividade['disciplina_id'] !== null ? (int) $atividade['disciplina_id'] : null;
                    if ($grupoDiscIdInt !== null && $grupoDiscIdInt >= 0) {
                        if ($atividadeDiscIdInt === null || $atividadeDiscIdInt !== $grupoDiscIdInt) {
                            $nomeGrupoDisc = trim((string) ($ginfo['grupo_disciplina_nome'] ?? ''));
                            $nomeAtvDisc = $disciplinaNome !== '' ? $disciplinaNome : '—';
                            $labelGrupo = $nomeGrupoDisc !== '' ? $nomeGrupoDisc : ('ID ' . $grupoDiscIdInt);
                            return $this->errorResponse(
                                $response,
                                'Não é permitido atribuir uma atividade de "' . $nomeAtvDisc . '" a um grupo de "' . $labelGrupo . '".',
                                400
                            );
                        }
                    }

                    // Atribuição para grupo
                    $this->db->insert('atividades_atribuidas', [
                        'atividade_id' => $data['atividade_id'],
                        'professor_id' => $userId,
                        'aluno_id' => null,
                        'grupo_id' => $data['grupo_id'],
                        'status_geral' => 'pendente'
                    ]);

                    $atribuicaoId = $this->db->lastInsertId();

                    $grupoNome = '';
                    try {
                        $grupoNome = (string) ($this->db->fetchOne('SELECT nome FROM grupos WHERE id = ? LIMIT 1', [(int) $data['grupo_id']]) ?? '');
                        $grupoNome = trim($grupoNome);
                    } catch (\Throwable $e) {
                        $grupoNome = '';
                    }
                    $payloadExtraGrupoBase = [
                        'grupo_id' => (int) $data['grupo_id'],
                        'grupo_nome' => $grupoNome,
                        'atividades' => [$atividadePayload],
                    ];

                    // Busca todos os alunos do grupo para criar notificações
                    $alunosGrupo = $this->db->fetchAllAssociative(
                        'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                        [$data['grupo_id']]
                    );

                    foreach ($alunosGrupo as $aluno) {
                        $this->criarNotificacao(
                            (int) $aluno['aluno_id'],
                            'nova_atividade_grupo',
                            "Nova atividade atribuída ao grupo: {$atividade['titulo']}",
                            "/atribuicoes/{$atribuicaoId}",
                            (int) $userId,
                            'atribuicao',
                            (int) $atribuicaoId,
                            json_encode($payloadExtraGrupoBase, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        );
                    }
                }

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Atividade atribuída com sucesso',
                    'atribuicao_id' => $atribuicaoId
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
     * GET /atribuicoes/recebidas - (Aluno) Lista todas as atividades atribuídas a ele
     */
    public function listarRecebidas(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'aluno') {
                return $this->errorResponse($response, 'Acesso negado. Apenas alunos podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            // Jun 2026: filtro de Fase A.1 do plano "Rascunho real end-to-end" —
            // alunos nunca devem ver atribuicoes de atividades em rascunho. A atribuicao
            // continua na BD (nada e apagado), apenas fica oculta no payload. Quando o
            // professor publicar, reaparece automaticamente.
            $sql = "
                SELECT aa.*, a.titulo, a.descricao, a.tipo_template, a.nivel_complexidade, a.disciplina_id AS disciplina_atividade_id,
                       u.nome_completo as professor_nome, g.nome as grupo_nome,
                       uar.id as resposta_id, uar.nota as pontuacao_obtida, uar.data_envio as data_conclusao
                FROM atividades_atribuidas aa
                INNER JOIN atividades a ON aa.atividade_id = a.id
                INNER JOIN usuarios u ON aa.professor_id = u.id
                LEFT JOIN grupos g ON aa.grupo_id = g.id
                LEFT JOIN usuarios_atividades_respostas uar
                  ON uar.atividade_id = aa.atividade_id AND uar.usuario_id = ?
                WHERE COALESCE(a.eh_rascunho, 0) = 0
                  AND (aa.aluno_id = ? OR aa.grupo_id IN (
                    SELECT grupo_id FROM grupo_alunos WHERE aluno_id = ?
                ))
            ";

            $params = [$userId, $userId, $userId];

            // Filtros opcionais
            if (!empty($queryParams['status'])) {
                $sql .= " AND aa.status_geral = ?";
                $params[] = $queryParams['status'];
            }

            if (!empty($queryParams['tipo_template'])) {
                $sql .= " AND a.tipo_template = ?";
                $params[] = $queryParams['tipo_template'];
            }

            $sql .= " ORDER BY aa.data_atribuicao DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $atribuicoes = $this->db->fetchAllAssociative($sql, $params);

            return $this->successResponse($response, [
                'atribuicoes' => $atribuicoes,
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
     * GET /atribuicoes/enviadas - (Professor) Lista as atividades que ele atribuiu
     */
    public function listarEnviadas(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem acessar esta rota.', 403);
            }

            $queryParams = $request->getQueryParams();

            // Fase B.1 do plano "Rascunho real end-to-end": expomos `eh_rascunho` ao
            // professor para que o frontend possa desenhar o chip "Rascunho" no card
            // da atividade atribuida — comunica que esta atribuicao existe na BD mas
            // esta oculta para os alunos enquanto a atividade nao for publicada.
            $sql = "
                SELECT aa.*, a.titulo, a.descricao, a.tipo_template, a.nivel_complexidade,
                       COALESCE(a.eh_rascunho, 0) AS atividade_eh_rascunho,
                       u.nome_completo as aluno_nome, g.nome as grupo_nome,
                       COUNT(uar.id) as total_respostas,
                       COUNT(CASE WHEN uar.id IS NOT NULL THEN 1 END) as respostas_recebidas
                FROM atividades_atribuidas aa
                INNER JOIN atividades a ON aa.atividade_id = a.id
                LEFT JOIN usuarios u ON aa.aluno_id = u.id
                LEFT JOIN grupos g ON aa.grupo_id = g.id
                LEFT JOIN usuarios_atividades_respostas uar
                  ON uar.atividade_id = aa.atividade_id AND uar.usuario_id = aa.aluno_id
                WHERE aa.professor_id = ?
                GROUP BY aa.id
            ";

            $params = [$userId];

            // Filtros opcionais
            if (!empty($queryParams['status'])) {
                $sql .= " AND aa.status_geral = ?";
                $params[] = $queryParams['status'];
            }

            $sql .= " ORDER BY aa.data_atribuicao DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $atribuicoes = $this->db->fetchAllAssociative($sql, $params);

            return $this->successResponse($response, [
                'atribuicoes' => $atribuicoes,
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
     * DELETE /atribuicoes/:id - (Professor) Remove uma atribuição (desatribuir).
     */
    public function excluir(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            $tipoUsuario = (string) ($request->getAttribute('tipo_usuario') ?? '');
            $atribuicaoId = (int) ($args['id'] ?? 0);

            if ($tipoUsuario !== 'professor' || $userId <= 0) {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem remover atribuições.', 403);
            }
            if ($atribuicaoId <= 0) {
                return $this->errorResponse($response, 'Identificador de atribuição inválido.', 400);
            }

            $row = $this->db->fetchAssociative(
                'SELECT id, professor_id, aluno_id, grupo_id, atividade_id, status_geral
                 FROM atividades_atribuidas
                 WHERE id = ? AND professor_id = ?
                 LIMIT 1',
                [$atribuicaoId, $userId]
            );
            if (!$row) {
                return $this->errorResponse($response, 'Atribuição não encontrada.', 404);
            }

            $status = strtolower(trim((string) ($row['status_geral'] ?? '')));
            if ($status !== '' && $status !== 'pendente') {
                return $this->errorResponse($response, 'Só é possível desatribuir atividades pendentes.', 400);
            }

            $atividadeId = (int) ($row['atividade_id'] ?? 0);
            $alunoId = (int) ($row['aluno_id'] ?? 0);
            $grupoId = (int) ($row['grupo_id'] ?? 0);

            // Não permitir desatribuir se já houver resposta.
            if ($atividadeId > 0) {
                if ($alunoId > 0) {
                    $jaRespondeu = (int) ($this->db->fetchOne(
                        'SELECT COUNT(*) FROM usuarios_atividades_respostas WHERE usuario_id = ? AND atividade_id = ?',
                        [$alunoId, $atividadeId]
                    ) ?? 0);
                    if ($jaRespondeu > 0) {
                        return $this->errorResponse($response, 'Não é possível desatribuir: já existem respostas para esta atividade.', 400);
                    }
                } elseif ($grupoId > 0) {
                    $jaRespondeuGrupo = (int) ($this->db->fetchOne(
                        'SELECT COUNT(*)
                         FROM grupo_alunos ga
                         INNER JOIN usuarios_atividades_respostas uar
                           ON uar.usuario_id = ga.aluno_id AND uar.atividade_id = ?
                         WHERE ga.grupo_id = ?',
                        [$atividadeId, $grupoId]
                    ) ?? 0);
                    if ($jaRespondeuGrupo > 0) {
                        return $this->errorResponse($response, 'Não é possível desatribuir: já existem respostas de alunos do grupo.', 400);
                    }
                }
            }

            $this->db->delete('atividades_atribuidas', ['id' => $atribuicaoId]);

            // Atualiza ou arquiva notificações «nova atividade» do aluno (agrupamento até 3).
            if ($alunoId > 0 && $atividadeId > 0) {
                NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alunoId, $atividadeId, null);
            } elseif ($grupoId > 0 && $atividadeId > 0) {
                $alunosGrupo = $this->db->fetchFirstColumn(
                    'SELECT aluno_id FROM grupo_alunos WHERE grupo_id = ?',
                    [$grupoId]
                );
                foreach ($alunosGrupo as $alId) {
                    $alId = (int) $alId;
                    if ($alId <= 0) {
                        continue;
                    }
                    NotificacaoHelper::removerAtividadePayloadNovaAtividade($this->db, $alId, $atividadeId, $grupoId);
                }
            }

            return $this->successResponse($response, [
                'message' => 'Atribuição removida com sucesso',
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /atribuicoes/:id/responder - (Aluno) Envia a resposta para uma atividade atribuída
     */
    public function responder(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $atribuicaoId = (int) $args['id'];

            if ($tipoUsuario !== 'aluno') {
                return $this->errorResponse($response, 'Acesso negado. Apenas alunos podem responder atividades.', 403);
            }

            $data = $request->getParsedBody();

            if (empty($data['resposta'])) {
                return $this->errorResponse($response, 'Resposta é obrigatória', 400);
            }

            // Verifica se a atribuição existe e o aluno pode respondê-la
            $atribuicao = $this->db->fetchAssociative(
                'SELECT * FROM atividades_atribuidas WHERE id = ?',
                [$atribuicaoId]
            );

            if (!$atribuicao) {
                return $this->errorResponse($response, 'Atribuição não encontrada', 404);
            }

            // Verifica se o aluno pode responder esta atribuição
            $podeResponder = false;
            if ($atribuicao['aluno_id'] == $userId) {
                $podeResponder = true;
            } else {
                // Verifica se o aluno pertence ao grupo
                $pertenceGrupo = $this->db->fetchOne(
                    'SELECT COUNT(*) FROM grupo_alunos WHERE grupo_id = ? AND aluno_id = ?',
                    [$atribuicao['grupo_id'], $userId]
                );
                $podeResponder = $pertenceGrupo > 0;
            }

            if (!$podeResponder) {
                return $this->errorResponse($response, 'Não tem permissão para responder a esta atividade', 403);
            }

            // Verifica se já existe uma resposta (por aluno+atividade)
            $respostaExistente = $this->db->fetchAssociative(
                'SELECT * FROM usuarios_atividades_respostas WHERE usuario_id = ? AND atividade_id = ? LIMIT 1',
                [$userId, (int) ($atribuicao['atividade_id'] ?? 0)]
            );

            if ($respostaExistente) {
                return $this->errorResponse($response, 'Já respondeu a esta atividade', 400);
            }

            $this->db->beginTransaction();

            try {
                // Persiste resposta/resumo no schema real (usuarios_atividades_respostas)
                $atividadeRow = $this->db->fetchAssociative(
                    'SELECT id, disciplina_id, ano_letivo_id FROM atividades WHERE id = ?',
                    [(int) ($atribuicao['atividade_id'] ?? 0)]
                );
                if (!$atividadeRow) {
                    return $this->errorResponse($response, 'Atividade não encontrada para esta atribuição', 404);
                }

                $nota = isset($data['pontuacao_obtida']) && is_numeric($data['pontuacao_obtida'])
                    ? (float) $data['pontuacao_obtida']
                    : 0.0;

                $this->db->insert('usuarios_atividades_respostas', [
                    'usuario_id' => (int) $userId,
                    'atividade_id' => (int) $atividadeRow['id'],
                    'disciplina_id' => (int) $atividadeRow['disciplina_id'],
                    'ano_letivo_id' => $atividadeRow['ano_letivo_id'] !== null ? (int) $atividadeRow['ano_letivo_id'] : null,
                    'data_envio' => (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
                    'nota' => $nota,
                    'total_questoes' => 0,
                    'corretas' => 0,
                ]);

                // Atualiza o status da atribuição se necessário
                $this->db->update('atividades_atribuidas', 
                    ['status_geral' => 'em_andamento'], 
                    ['id' => $atribuicaoId]
                );

                // Cria notificação para o professor (remetente = aluno que respondeu; entidade = atribuição)
                $this->criarNotificacao(
                    (int) $atribuicao['professor_id'],
                    'atividade_respondida',
                    "Atividade respondida por um aluno",
                    "/atribuicoes/{$atribuicaoId}/respostas",
                    (int) $userId,
                    'atribuicao',
                    (int) $atribuicaoId
                );

                // Se for atribuição de grupo e todos já responderam, notificar o professor uma vez
                $grupoId = isset($atribuicao['grupo_id']) ? (int) $atribuicao['grupo_id'] : 0;
                if ($grupoId > 0) {
                    $totalGrupo = (int) ($this->db->fetchOne(
                        'SELECT COUNT(*) FROM grupo_alunos WHERE grupo_id = ?',
                        [$grupoId]
                    ) ?? 0);
                    if ($totalGrupo > 0) {
                        $atividadeId = isset($atribuicao['atividade_id']) ? (int) $atribuicao['atividade_id'] : 0;
                        if ($atividadeId > 0) {
                            $respondidos = (int) ($this->db->fetchOne(
                                'SELECT COUNT(DISTINCT ga.aluno_id)
                                 FROM grupo_alunos ga
                                 INNER JOIN usuarios_atividades_respostas uar
                                   ON uar.usuario_id = ga.aluno_id AND uar.atividade_id = ?
                                 WHERE ga.grupo_id = ?',
                                [$atividadeId, $grupoId]
                            ) ?? 0);
                            if ($respondidos >= $totalGrupo) {
                                $profId = (int) ($atribuicao['professor_id'] ?? 0);
                                if ($profId > 0) {
                                    $jaExiste = $this->db->fetchOne(
                                        'SELECT 1 FROM notificacoes
                                         WHERE destinatario_id = ? AND tipo_notificacao = ?
                                           AND entidade_tipo = ? AND entidade_id = ?
                                         LIMIT 1',
                                        [$profId, 'grupo_atividade_concluida', 'atribuicao', (int) $atribuicaoId]
                                    );
                                    if (!$jaExiste) {
                                        $grupoNome = (string) ($this->db->fetchOne('SELECT nome FROM grupos WHERE id = ? LIMIT 1', [$grupoId]) ?? '');
                                        $atividadeTitulo = (string) ($this->db->fetchOne('SELECT titulo FROM atividades WHERE id = ? LIMIT 1', [$atividadeId]) ?? '');
                                        $dadosExtraGrupo = json_encode([
                                            'grupo_id' => $grupoId,
                                            'grupo_nome' => $grupoNome,
                                            'atividade_id' => $atividadeId,
                                            'atividade_titulo' => $atividadeTitulo,
                                            'total_alunos' => $totalGrupo,
                                        ], JSON_UNESCAPED_UNICODE);
                                        $this->criarNotificacao(
                                            $profId,
                                            'grupo_atividade_concluida',
                                            'Todos os alunos concluíram a atividade do grupo.',
                                            "/atribuicoes/{$atribuicaoId}/respostas",
                                            null,
                                            'atribuicao',
                                            (int) $atribuicaoId,
                                            $dadosExtraGrupo
                                        );
                                    }
                                }
                            }
                        }
                    }
                }

                $pontuacao = (int) ($data['pontuacao_obtida'] ?? 0);
                $tituloAtividade = 'Atividade';
                if (!empty($atribuicao['atividade_id'])) {
                    $atividadeRow = $this->db->fetchAssociative('SELECT titulo FROM atividades WHERE id = ?', [$atribuicao['atividade_id']]);
                    if ($atividadeRow && !empty($atividadeRow['titulo'])) {
                        $tituloAtividade = trim((string) $atividadeRow['titulo']);
                    }
                }
                $mensagemResultado = sprintf('Resultado da atividade «%s»: %d pontos', $tituloAtividade, $pontuacao);
                $pctResumo = min(100, max(0, $pontuacao));
                $dadosExtraResultado = json_encode([
                    'atividade_titulo' => $tituloAtividade,
                    'resultado' => [
                        'pontuacao' => $pontuacao,
                        'total' => 100,
                        'percentagem' => $pctResumo,
                        'questoesCorretas' => $pontuacao,
                        'questoesTotal' => 100,
                        'tempoGasto' => '—',
                    ],
                ], JSON_UNESCAPED_UNICODE);
                $linkResultadoAluno = NotificacaoHelper::linkDashDetalhesAtividadeResultado($this->db, 'atribuicao', (int) $atribuicaoId);
                if ($linkResultadoAluno === null) {
                    $linkResultadoAluno = '/dash/atividades';
                }
                $this->criarNotificacao(
                    (int) $userId,
                    'resultado_atividade',
                    $mensagemResultado,
                    $linkResultadoAluno,
                    null,
                    'atribuicao',
                    (int) $atribuicaoId,
                    $dadosExtraResultado
                );

                $this->db->commit();

                return $this->successResponse($response, [
                    'message' => 'Resposta enviada com sucesso'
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
     * GET /atribuicoes/:id/respostas - (Professor) Visualiza as respostas de uma atribuição
     */
    public function listarRespostas(Request $request, Response $response, array $args): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $tipoUsuario = $request->getAttribute('tipo_usuario');
            $atribuicaoId = (int) $args['id'];

            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Acesso negado. Apenas professores podem visualizar respostas.', 403);
            }

            // Verifica se a atribuição existe e pertence ao professor
            $atribuicao = $this->db->fetchAssociative(
                'SELECT * FROM atividades_atribuidas WHERE id = ? AND professor_id = ?',
                [$atribuicaoId, $userId]
            );

            if (!$atribuicao) {
                return $this->errorResponse($response, 'Atribuição não encontrada', 404);
            }

            // No schema atual não existe respostas_atividades; usa resumo por atividade/aluno.
            // Se for individual, devolve o resumo do aluno.
            // Se for grupo, devolve lista de alunos do grupo + eventual resumo.
            if (!empty($atribuicao['aluno_id'])) {
                $sql = "
                    SELECT uar.*, u.nome_completo as aluno_nome, u.codigo_unico
                    FROM usuarios_atividades_respostas uar
                    INNER JOIN usuarios u ON uar.usuario_id = u.id
                    WHERE uar.usuario_id = ? AND uar.atividade_id = ?
                    ORDER BY uar.data_envio DESC
                ";
                $respostas = $this->db->fetchAllAssociative($sql, [(int) $atribuicao['aluno_id'], (int) $atribuicao['atividade_id']]);
            } else {
                $sql = "
                    SELECT u.id as aluno_id, u.nome_completo as aluno_nome, u.codigo_unico,
                           uar.id as resposta_id, uar.nota as pontuacao_obtida, uar.data_envio as data_conclusao
                    FROM grupo_alunos ga
                    INNER JOIN usuarios u ON ga.aluno_id = u.id
                    LEFT JOIN usuarios_atividades_respostas uar
                      ON uar.usuario_id = u.id AND uar.atividade_id = ?
                    WHERE ga.grupo_id = ?
                    ORDER BY uar.data_envio DESC
                ";
                $respostas = $this->db->fetchAllAssociative($sql, [(int) $atribuicao['atividade_id'], (int) $atribuicao['grupo_id']]);
            }

            return $this->successResponse($response, [
                'atribuicao' => $atribuicao,
                'respostas' => $respostas
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Cria uma notificação
     */
    private function criarNotificacao(
        int $destinatarioId,
        string $tipo,
        string $mensagem,
        string $link = null,
        ?int $remetenteId = null,
        ?string $entidadeTipo = null,
        ?int $entidadeId = null,
        ?string $dadosExtraJson = null
    ): void {
        // Merge "de 3 em 3" para nova atividade (individual/grupo) dentro da janela recente.
        if (in_array($tipo, ['nova_atividade_individual', 'nova_atividade_grupo'], true) && $dadosExtraJson) {
            $extra = json_decode($dadosExtraJson, true);
            if (is_array($extra) && isset($extra['atividades']) && is_array($extra['atividades']) && $extra['atividades'] !== []) {
                $janelaHoras = max(1, min(8760, (int) self::JANELA_RECENTE_HORAS));
                $recente = $this->db->fetchAssociative(
                    'SELECT id, dados_extra FROM notificacoes
                     WHERE tipo_notificacao = ? AND destinatario_id = ?
                     AND criado_em >= DATE_SUB(NOW(), INTERVAL ' . $janelaHoras . ' HOUR)
                     AND dados_extra IS NOT NULL AND dados_extra != \'\'
                     ORDER BY criado_em DESC LIMIT 1',
                    [$tipo, $destinatarioId]
                );
                if ($recente && !empty($recente['dados_extra'])) {
                    $extraOld = json_decode((string) $recente['dados_extra'], true);
                    if (is_array($extraOld) && isset($extraOld['atividades']) && is_array($extraOld['atividades'])) {
                        $okMesmoGrupo = true;
                        if ($tipo === 'nova_atividade_grupo') {
                            $okMesmoGrupo = (int) ($extraOld['grupo_id'] ?? 0) === (int) ($extra['grupo_id'] ?? 0);
                        }
                        if ($okMesmoGrupo && count($extraOld['atividades']) < (int) self::LIMITE_ATIVIDADES_POR_NOTIFICACAO) {
                            // Evitar duplicar a mesma atividade no payload.
                            $ids = [];
                            foreach ($extraOld['atividades'] as $a) {
                                $ids[] = (int) ($a['id'] ?? 0);
                            }
                            foreach ($extra['atividades'] as $a) {
                                $aid = (int) ($a['id'] ?? 0);
                                if ($aid > 0 && !in_array($aid, $ids, true)) {
                                    $extraOld['atividades'][] = $a;
                                }
                            }
                            if (count($extraOld['atividades']) > (int) self::LIMITE_ATIVIDADES_POR_NOTIFICACAO) {
                                $extraOld['atividades'] = array_slice($extraOld['atividades'], 0, (int) self::LIMITE_ATIVIDADES_POR_NOTIFICACAO);
                            }
                            // Atualizar mensagem e "refrescar" timestamp para aparecer no topo.
                            $qtd = count($extraOld['atividades']);
                            $msg = $tipo === 'nova_atividade_grupo'
                                ? ($qtd === 1 ? 'Nova atividade atribuída ao grupo.' : 'Novas atividades atribuídas ao grupo.')
                                : ($qtd === 1 ? 'Nova atividade atribuída.' : 'Novas atividades atribuídas.');
                            $this->db->executeStatement(
                                'UPDATE notificacoes
                                 SET dados_extra = ?, mensagem = ?, criado_em = NOW(), lida = 0
                                 WHERE id = ?',
                                [
                                    json_encode($extraOld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                                    $msg,
                                    (int) $recente['id'],
                                ]
                            );
                            return;
                        }
                    }
                }
            }
        }

        $data = [
            'destinatario_id' => $destinatarioId,
            'tipo_notificacao' => $tipo,
            'mensagem' => $mensagem,
            'link_relacionado' => $link,
            'lida' => false
        ];
        if ($remetenteId !== null) {
            $data['remetente_id'] = $remetenteId;
        }
        if ($entidadeTipo !== null) {
            $data['entidade_tipo'] = $entidadeTipo;
        }
        if ($entidadeId !== null) {
            $data['entidade_id'] = $entidadeId;
        }
        if ($dadosExtraJson !== null && $dadosExtraJson !== '') {
            $data['dados_extra'] = $dadosExtraJson;
        }
        // Jun 2026: preferências de notificação (plataforma + email) seguem o tutor
        // do destinatário quando é aluno-criança. `podeNotificarPlataformaParaDestino`
        // trata da indirecção; para utilizadores sem `tutor_id` lê as próprias.
        if (!PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($this->db, $destinatarioId, $tipo)) {
            return;
        }
        NotificacaoHelper::inserirNotificacaoValidada($this->db, $data);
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
