<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;

class DestaquesController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /destaques - Lista os itens mais favoritados (cursos e atividades)
     * Retorna os 5 itens mais salvos como favoritos pelos alunos
     * Requer autenticação (token JWT)
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            // Executar query SQL fornecida para buscar destaques
            $destaques = $this->db->fetchAllAssociative(
                'SELECT 
                    item_id,
                    nome_item, 
                    tipo,
                    disciplina_id,
                    total_favoritos
                FROM (
                    -- Busca e contagem para CURSOS
                    SELECT 
                        c.id AS item_id,
                        c.nome AS nome_item, 
                        \'Curso\' AS tipo,
                        NULL AS disciplina_id,
                        COUNT(ucf.id) AS total_favoritos
                    FROM cursos c
                    INNER JOIN usuarios_cursos_favoritos ucf ON c.id = ucf.curso_id
                    WHERE COALESCE(c.eh_rascunho, 0) = 0
                    GROUP BY c.id, c.nome

                    UNION ALL

                    -- Busca e contagem para ATIVIDADES
                    SELECT 
                        a.id AS item_id,
                        a.titulo AS nome_item,
                        \'Atividade\' AS tipo,
                        a.disciplina_id,
                        COUNT(uaf.id) AS total_favoritos
                    FROM atividades a
                    INNER JOIN usuarios_atividades_favoritas uaf ON a.id = uaf.atividade_id 
                        AND a.disciplina_id = uaf.disciplina_id
                    GROUP BY a.id, a.titulo, a.disciplina_id
                ) AS ranking_geral
                ORDER BY total_favoritos DESC
                LIMIT 5'
            );

            return $this->successResponse($response, [
                'destaques' => $destaques
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /destaques/recomendacoes - Lista as recomendações dos professores para o utilizador autenticado.
     * Usa a tabela recomendacoes_professores (id_atividade). Retorna apenas atividades recomendadas.
     * Requer autenticação (token JWT)
     */
    public function listarRecomendacoes(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            if (!$userId) {
                return $this->errorResponse($response, 'Não autenticado', 401);
            }

            // Tabela: recomendacoes_professores (professor_id, aluno_id, id_atividade, data_recomendacao)
            // professor_nome = professor que CRIOU a atividade (atividades.professor_id), tema e cores como em /dash/atividades/detalhes
            $sql = "SELECT 
                    r.id,
                    r.id_atividade,
                    MIN(a.titulo) AS nome_do_conteudo,
                    MIN(a.disciplina_id) AS disciplina_id,
                    MAX(a.modo_aprender) AS modo_aprender,
                    MAX(a.modo_praticar) AS modo_praticar,
                    r.data_recomendacao,
                    MAX(a.descricao) AS descricao_atividade,
                    MIN(d.nome) AS disciplina_nome,
                    MIN(al.nome) AS ano,
                    MIN(u_criador.nome_completo) AS professor_criador_nome,
                    MAX(a.tema) AS tema,
                    MIN(d.cor) AS disciplina_cor,
                    MIN(d.cor_background) AS disciplina_cor_background,
                    MIN(a.miniatura_atividade) AS miniatura_atividade,
                    MAX(
                        CASE WHEN EXISTS (
                            SELECT 1
                            FROM atividades_anexos ax
                            WHERE ax.atividade_id = a.id
                              AND ax.disciplina_id = a.disciplina_id
                              AND (
                                  LOWER(COALESCE(ax.tipo_arquivo, '')) LIKE '%pdf%'
                                  OR LOWER(COALESCE(ax.nome_arquivo, '')) LIKE '%.pdf'
                                  OR LOWER(COALESCE(ax.caminho_arquivo, '')) LIKE '%.pdf'
                              )
                        ) THEN 1 ELSE 0 END
                    ) AS possui_pdf,
                    MIN((
                        SELECT ax2.id
                        FROM atividades_anexos ax2
                        WHERE ax2.atividade_id = a.id
                          AND ax2.disciplina_id = a.disciplina_id
                          AND (
                              LOWER(COALESCE(ax2.tipo_arquivo, '')) LIKE '%pdf%'
                              OR LOWER(COALESCE(ax2.nome_arquivo, '')) LIKE '%.pdf'
                              OR LOWER(COALESCE(ax2.caminho_arquivo, '')) LIKE '%.pdf'
                          )
                        ORDER BY ax2.pdf_principal DESC, ax2.ordem ASC, ax2.id ASC
                        LIMIT 1
                    )) AS pdf_anexo_id
                FROM recomendacoes_professores r
                JOIN usuarios u ON r.professor_id = u.id
                JOIN atividades a ON a.id = r.id_atividade
                LEFT JOIN usuarios u_criador ON a.professor_id = u_criador.id
                LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id
                WHERE r.aluno_id = :aluno_id
                GROUP BY r.id, r.id_atividade, u.nome_completo, r.data_recomendacao
                ORDER BY r.data_recomendacao DESC";
            try {
                $recomendacoes = $this->db->fetchAllAssociative($sql, ['aluno_id' => $userId]);
            } catch (\Throwable $e) {
                // Fallback se anos_letivos ou disciplinas não existirem
                $recomendacoes = $this->db->fetchAllAssociative(
                    "SELECT 
                        r.id,
                        r.id_atividade,
                        MIN(a.titulo) AS nome_do_conteudo,
                        MIN(a.disciplina_id) AS disciplina_id,
                        1 AS modo_aprender,
                        1 AS modo_praticar,
                        r.data_recomendacao,
                        MAX(a.descricao) AS descricao_atividade,
                        NULL AS disciplina_nome,
                        NULL AS ano,
                        MIN(u_criador.nome_completo) AS professor_criador_nome,
                        MAX(a.tema) AS tema,
                        NULL AS disciplina_cor,
                        NULL AS disciplina_cor_background,
                        MIN(a.miniatura_atividade) AS miniatura_atividade,
                        0 AS possui_pdf,
                        NULL AS pdf_anexo_id
                    FROM recomendacoes_professores r
                    JOIN usuarios u ON r.professor_id = u.id
                    JOIN atividades a ON a.id = r.id_atividade
                    LEFT JOIN usuarios u_criador ON a.professor_id = u_criador.id
                    WHERE r.aluno_id = :aluno_id
                    GROUP BY r.id, r.id_atividade, u.nome_completo, r.data_recomendacao
                    ORDER BY r.data_recomendacao DESC",
                    ['aluno_id' => $userId]
                );
            }

            // Formatar recomendações para o template (sempre tipo Atividade)
            $recomendacoesFormatadas = [];
            foreach ($recomendacoes as $rec) {
                $id_atividade = (int) ($rec['id_atividade'] ?? 0);
                $disciplinaId = isset($rec['disciplina_id']) && $rec['disciplina_id'] !== null ? (int) $rec['disciplina_id'] : null;

                $link = $disciplinaId !== null
                    ? '/dash/atividades/detalhes/' . $disciplinaId . '/' . $id_atividade
                    : '/dash/atividades';

                $anoRaw = $rec['ano'] ?? null;
                $imgRaw = $rec['miniatura_atividade'] ?? null;
                $imagemUrl = null;
                if (!empty($imgRaw) && trim((string) $imgRaw) !== '') {
                    $imagemUrl = (str_starts_with(trim($imgRaw), '/') ? '' : '/') . trim($imgRaw);
                }
                $recomendacoesFormatadas[] = [
                    'titulo' => $rec['nome_do_conteudo'] ?? '',
                    'descricao' => $rec['descricao_atividade'] ?? '',
                    'id_atividade' => $id_atividade,
                    'disciplina_id' => $disciplinaId,
                    'modo_aprender' => (int) ($rec['modo_aprender'] ?? 1) === 1 ? 1 : 0,
                    'modo_praticar' => (int) ($rec['modo_praticar'] ?? 1) === 1 ? 1 : 0,
                    'possui_pdf' => (int) ($rec['possui_pdf'] ?? 0) === 1 ? 1 : 0,
                    'pdf_anexo_id' => isset($rec['pdf_anexo_id']) ? (int) $rec['pdf_anexo_id'] : null,
                    'link' => $link,
                    'professor_nome' => $rec['professor_criador_nome'] ?? null,
                    'data_recomendacao' => $rec['data_recomendacao'] ?? null,
                    'disciplina_nome' => $rec['disciplina_nome'] ?? null,
                    'ano' => $anoRaw,
                    'ano_display' => $this->formatarAnoDisplay($anoRaw),
                    'tema' => $rec['tema'] ?? null,
                    'disciplina_cor' => $rec['disciplina_cor'] ?? null,
                    'disciplina_cor_background' => $rec['disciplina_cor_background'] ?? null,
                    'imagem_url' => $imagemUrl
                ];
            }

            return $this->successResponse($response, [
                'recomendacoes' => $recomendacoesFormatadas
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /destaques/recomendacoes - (Professor) Cria/atualiza recomendação para um aluno vinculado.
     *
     * Body JSON:
     * - aluno_id (int, obrigatório)
     * - atividade_id (int, obrigatório)
     * - mensagem (string, opcional): mensagem personalizada no detalhe da notificação
     */
    public function criarRecomendacao(Request $request, Response $response): Response
    {
        try {
            $userId = (int) ($request->getAttribute('user_id') ?? 0);
            $tipoUsuario = (string) ($request->getAttribute('tipo_usuario') ?? $request->getAttribute('user_type') ?? '');
            if ($userId <= 0) {
                return $this->errorResponse($response, 'Não autenticado', 401);
            }
            if ($tipoUsuario !== 'professor') {
                return $this->errorResponse($response, 'Apenas professores podem recomendar atividades', 403);
            }

            $data = $request->getParsedBody();
            if (empty($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true) ?: [];
            }
            $alunoId = (int) ($data['aluno_id'] ?? 0);
            $atividadeId = (int) ($data['atividade_id'] ?? 0);
            $mensagemPersonalizada = isset($data['mensagem']) ? trim((string) $data['mensagem']) : '';
            if ($alunoId <= 0 || $atividadeId <= 0) {
                return $this->errorResponse($response, 'Campos obrigatórios: aluno_id, atividade_id', 400);
            }

            // Validar aluno
            $aluno = $this->db->fetchAssociative(
                'SELECT id, tipo_usuario, ativo FROM usuarios WHERE id = ? LIMIT 1',
                [$alunoId]
            );
            if (!$aluno || (string) ($aluno['tipo_usuario'] ?? '') !== 'aluno' || (int) ($aluno['ativo'] ?? 0) !== 1) {
                return $this->errorResponse($response, 'Aluno inválido ou inativo', 400);
            }

            // Validar vínculo ativo professor ↔ aluno (tabela nova)
            $vinculo = $this->db->fetchOne(
                'SELECT id FROM vinculos_tutor_aprendiz WHERE professor_id = ? AND aluno_id = ? AND status = ? LIMIT 1',
                [$userId, $alunoId, 'ativo']
            );
            if ($vinculo === false || $vinculo === null) {
                return $this->errorResponse($response, 'Só podes recomendar para alunos com vínculo ativo', 403);
            }

            // Validar atividade e preparar link
            $atividade = $this->db->fetchAssociative(
                'SELECT id, titulo, disciplina_id FROM atividades WHERE id = ? LIMIT 1',
                [$atividadeId]
            );
            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }
            $tituloAtv = trim((string) ($atividade['titulo'] ?? ''));
            $discId = isset($atividade['disciplina_id']) && $atividade['disciplina_id'] !== null ? (int) $atividade['disciplina_id'] : 0;
            $link = $discId > 0
                ? '/dash/atividades/detalhes/' . $discId . '/' . $atividadeId
                : '/dash/atividades';

            // Upsert recomendação (há unique key professor_id+aluno_id+id_atividade)
            $this->db->executeStatement(
                'INSERT INTO recomendacoes_professores (professor_id, aluno_id, id_atividade, data_recomendacao)
                 VALUES (?, ?, ?, CURRENT_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE data_recomendacao = CURRENT_TIMESTAMP()',
                [$userId, $alunoId, $atividadeId]
            );
            $recId = (int) ($this->db->fetchOne(
                'SELECT id FROM recomendacoes_professores WHERE professor_id = ? AND aluno_id = ? AND id_atividade = ? LIMIT 1',
                [$userId, $alunoId, $atividadeId]
            ) ?: 0);

            $mensagem = $mensagemPersonalizada !== ''
                ? $mensagemPersonalizada
                : ($tituloAtv !== '' ? ('Recebeste uma recomendação para a atividade «' . $tituloAtv . '».') : 'Recebeste uma recomendação de atividade.');

            $dadosExtra = [
                'atividade_titulo' => $tituloAtv,
                'atividade_id' => $atividadeId,
                'disciplina_id' => $discId > 0 ? $discId : null,
            ];

            $this->criarNotificacao(
                $alunoId,
                'recomendacao_atividade',
                $mensagem,
                $link,
                $userId,
                'atividade',
                $atividadeId,
                json_encode($dadosExtra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );

            return $this->successResponse($response, [
                'message' => 'Recomendação criada com sucesso',
                'data' => [
                    'recomendacao_id' => $recId > 0 ? $recId : null,
                    'aluno_id' => $alunoId,
                    'atividade_id' => $atividadeId,
                ],
            ], 201);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    private function criarNotificacao(
        int $destinatarioId,
        string $tipo,
        string $mensagem,
        ?string $link = null,
        ?int $remetenteId = null,
        ?string $entidadeTipo = null,
        ?int $entidadeId = null,
        ?string $dadosExtraJson = null
    ): void {
        $data = [
            'destinatario_id' => $destinatarioId,
            'tipo_notificacao' => $tipo,
            'mensagem' => $mensagem,
            'link_relacionado' => $link,
            'lida' => false,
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
        if ($dadosExtraJson !== null && trim($dadosExtraJson) !== '') {
            $data['dados_extra'] = $dadosExtraJson;
        }

        // Jun 2026: prefs de notificação são do tutor para alunos-criança.
        if ($tipo !== '' && !PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($this->db, $destinatarioId, $tipo)) {
            return;
        }
        NotificacaoHelper::inserirNotificacaoValidada($this->db, $data);
    }

    /**
     * Formata ano letivo para exibição (5a, 5 -> 5º ano), alinhado a /dash/atividades/detalhes e filtro Twig formatar_ano.
     */
    private function formatarAnoDisplay(mixed $ano): ?string
    {
        if ($ano === null || $ano === '') {
            return $ano === null ? null : (string) $ano;
        }
        $s = trim((string) $ano);
        if ($s === '') {
            return $ano;
        }
        if (preg_match('/^(\d{1,2})/', $s, $m)) {
            $n = (int) $m[1];
            if ($n >= 1 && $n <= 12) {
                return $n . 'º ano';
            }
        }
        return $s;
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
