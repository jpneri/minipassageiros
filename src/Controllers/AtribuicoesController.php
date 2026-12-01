<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;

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

                    // Cria notificação para o aluno
                    $this->criarNotificacao(
                        (int) $data['aluno_id'],
                        'nova_atividade_individual',
                        "Nova atividade atribuída: {$atividade['titulo']}",
                        "/atribuicoes/{$atribuicaoId}",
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

            // No schema atual a tabela `respostas_atividades` foi substituída por
            // `usuarios_atividades_respostas` (resumo por (utilizador, atividade)).
            // O JOIN passa a ser por (atividade_id, usuario_id), porque já não há FK
            // direta para a atribuição. Aliases mantidos para compatibilidade da UI.
            $sql = "
                SELECT aa.*, a.titulo, a.descricao, a.tipo_template, a.nivel_complexidade,
                       u.nome_completo as professor_nome, g.nome as grupo_nome,
                       uar.id as resposta_id, uar.nota as pontuacao_obtida, uar.data_envio as data_conclusao
                FROM atividades_atribuidas aa
                INNER JOIN atividades a ON aa.atividade_id = a.id
                INNER JOIN usuarios u ON aa.professor_id = u.id
                LEFT JOIN grupos g ON aa.grupo_id = g.id
                LEFT JOIN usuarios_atividades_respostas uar
                    ON uar.atividade_id = aa.atividade_id AND uar.usuario_id = ?
                WHERE (aa.aluno_id = ? OR aa.grupo_id IN (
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

            // `usuarios_atividades_respostas` substitui `respostas_atividades`;
            // join por (atividade, aluno) em vez de atribuicao_id (já não existe).
            $sql = "
                SELECT aa.*, a.titulo, a.descricao, a.tipo_template, a.nivel_complexidade,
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

            // Contexto da atribuição → atividade (necessário para preencher
            // disciplina_id/ano_letivo_id em usuarios_atividades_respostas, que
            // são obrigatórios no schema atual).
            $ctx = $this->db->fetchAssociative(
                'SELECT a.id AS atividade_id, a.disciplina_id, a.ano_letivo_id
                 FROM atividades_atribuidas aa
                 INNER JOIN atividades a ON a.id = aa.atividade_id
                 WHERE aa.id = ?',
                [$atribuicaoId]
            );
            if (!$ctx) {
                return $this->errorResponse($response, 'Atividade da atribuição não encontrada', 404);
            }
            $atividadeId = (int) $ctx['atividade_id'];
            $disciplinaId = (int) $ctx['disciplina_id'];
            $anoLetivoId = isset($ctx['ano_letivo_id']) && $ctx['ano_letivo_id'] !== null
                ? (int) $ctx['ano_letivo_id']
                : null;

            // Verifica se já existe uma resposta para esta atividade por este aluno.
            // (No esquema atual a chave é (usuario_id, atividade_id), não atribuicao_id.)
            $respostaExistente = $this->db->fetchAssociative(
                'SELECT id FROM usuarios_atividades_respostas
                 WHERE usuario_id = ? AND atividade_id = ?
                 LIMIT 1',
                [$userId, $atividadeId]
            );

            if ($respostaExistente) {
                return $this->errorResponse($response, 'Já respondeu a esta atividade', 400);
            }

            $this->db->beginTransaction();

            try {
                // Insere a resposta resumo. O snapshot completo de respostas por
                // exercício é mantido em `usuarios_exercicios_respostas` por outra rota.
                $this->db->insert('usuarios_atividades_respostas', [
                    'usuario_id'    => $userId,
                    'atividade_id'  => $atividadeId,
                    'disciplina_id' => $disciplinaId,
                    'ano_letivo_id' => $anoLetivoId,
                    'nota'          => (float) ($data['pontuacao_obtida'] ?? 0),
                    'data_envio'    => (new \DateTimeImmutable('now'))->format('Y-m-d H:i:s'),
                ]);

                // Atualiza o status da atribuição se necessário
                $this->db->update('atividades_atribuidas', 
                    ['status_geral' => 'em_andamento'], 
                    ['id' => $atribuicaoId]
                );

                // Cria notificação para o professor
                $this->criarNotificacao(
                    $atribuicao['professor_id'],
                    'atividade_respondida',
                    "Atividade respondida por um aluno",
                    "/atribuicoes/{$atribuicaoId}/respostas"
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

            // `respostas_atividades` foi substituída — agora cruzamos
            // `atividades_atribuidas` → `usuarios_atividades_respostas`
            // pela atividade. Para uma atribuição a grupo, lista respostas
            // de todos os alunos do grupo; para individual, filtra pelo aluno.
            $sql = "
                SELECT uar.*, u.nome_completo as aluno_nome, u.codigo_unico,
                       uar.nota as pontuacao_obtida, uar.data_envio as data_conclusao
                FROM atividades_atribuidas aa
                INNER JOIN usuarios_atividades_respostas uar
                    ON uar.atividade_id = aa.atividade_id
                INNER JOIN usuarios u ON uar.usuario_id = u.id
                WHERE aa.id = ?
                  AND (
                        (aa.aluno_id IS NOT NULL AND uar.usuario_id = aa.aluno_id)
                        OR (aa.grupo_id IS NOT NULL AND uar.usuario_id IN (
                            SELECT aluno_id FROM grupo_alunos WHERE grupo_id = aa.grupo_id
                        ))
                      )
                ORDER BY uar.data_envio DESC
            ";

            $respostas = $this->db->fetchAllAssociative($sql, [$atribuicaoId]);

            // Decodifica as respostas JSON
            foreach ($respostas as &$resposta) {
                $resposta['resposta'] = json_decode($resposta['resposta'], true);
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
    private function criarNotificacao(int $destinatarioId, string $tipo, string $mensagem, string $link = null, ?string $dadosExtraJson = null): void
    {
        // Jun 2026: prefs de notificação são do tutor para alunos-criança.
        if (!PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($this->db, $destinatarioId, $tipo)) {
            return;
        }
        // Merge "de 3 em 3" (apenas para nova atividade) dentro da janela recente.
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

        $payload = [
            'destinatario_id' => $destinatarioId,
            'tipo_notificacao' => $tipo,
            'mensagem' => $mensagem,
            'link_relacionado' => $link,
            'lida' => false
        ];
        if ($dadosExtraJson !== null && $dadosExtraJson !== '') {
            $payload['dados_extra'] = $dadosExtraJson;
        }
        NotificacaoHelper::inserirNotificacaoValidada($this->db, $payload);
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
