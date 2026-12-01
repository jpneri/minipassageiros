<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\DisciplinasHelper;
use MiniPassageiros\Api\Service\ImageMultiRegions;
use MiniPassageiros\Api\Util\CoordenadaCorretaMerge;

class AtividadesDetalhesController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * POST /atividades/por-disciplina
     * Body: { "disciplina_id": int, "atividade_id": int }
     * Retorna a atividade da tabela atividades. Inclui disciplina_nome, professor_nome, ano_letivo_nome.
     * Prioridade: conteudo_html, miniatura_atividade e imagem_conteudo das colunas; anexos e perguntas de conteudo_json.
     * imagem_principal = miniatura_atividade; imagem_secundaria = imagem_conteudo (com fallback em conteudo_json).
     */
    public function obterPorDisciplinaEAtividadePost(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true);
            }
            $data = is_array($data) ? $data : [];

            $disciplinaId = (int) ($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0);
            $atividadeId = (int) ($data['atividade_id'] ?? $data['atividadeId'] ?? 0);

            if ($disciplinaId < 0 || $atividadeId < 0) {
                return $this->errorResponse($response, 'disciplina_id e atividade_id são obrigatórios no body e devem ser inteiros não negativos (>= 0)', 400);
            }

            $userIdAttr = $request->getAttribute('user_id');
            $userId = is_numeric($userIdAttr) ? (int) $userIdAttr : 0;
            $userType = (string) ($request->getAttribute('user_type') ?? '');
            $atividade = $this->fetchAtividadeData($disciplinaId, $atividadeId, $userId, $userType);
            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            return $this->successResponse($response, $atividade);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Busca e formata os dados da atividade por disciplina_id e atividade_id.
     *
     * @param int    $userId   Quando > 0, anexa ao payload `progresso` (aprender/praticar/visualizado/concluida)
     *                         calculado a partir de `usuarios_atividades_progresso` + `visualizacoes_atividades`.
     * @param string $userType Quando 'aluno', activa o filtro de Fase 2 (Jun 2026) — retorna null se a
     *                         atividade for rascunho e o aluno nao for dono. Para professor/admin/CRM, sem filtro.
     */
    private function fetchAtividadeData(int $disciplinaId, int $atividadeId, int $userId = 0, string $userType = ''): ?array
    {
        $atividade = null;
        $params = ['atividade_id' => $atividadeId, 'disciplina_id' => $disciplinaId];
        $types = ['atividade_id' => ParameterType::INTEGER, 'disciplina_id' => ParameterType::INTEGER];

        // Consulta principal com os novos campos de controle dos botões.
        $sqlComModos = "
                SELECT 
                    a.id,
                    a.disciplina_id,
                    a.titulo,
                    a.subtitulo,
                    a.descricao,
                    a.ano_letivo_id,
                    a.tema,
                    a.conteudo_json,
                    a.conteudo_html,
                    a.miniatura_atividade,
                    a.imagem_conteudo,
                    a.exibir_destaque_imagem_conteudo,
                    a.professor_id,
                    a.eh_rascunho,
                    a.modo_aprender,
                    a.modo_praticar,
                    a.usar_tempo_limite,
                    a.tempo_limite_minutos,
                    a.anexos AS anexos_ids_json,
                    a.created_at,
                    a.updated_at,
                    d.nome as disciplina_nome,
                    d.cor as disciplina_cor,
                    d.cor_background as disciplina_cor_background,
                    u.nome_completo as professor_nome
                FROM atividades a
                LEFT JOIN disciplinas d ON d.id = :disciplina_id
                LEFT JOIN usuarios u ON a.professor_id = u.id
                WHERE a.id = :atividade_id
                  AND (a.disciplina_id = :disciplina_id
                       OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = a.id AND ad.disciplina_id = :disciplina_id))
            ";

        try {
            $atividade = $this->db->fetchAssociative($sqlComModos, $params, $types);
        } catch (\Throwable $e) {
            // Compatibilidade: base sem exibir_destaque_imagem_conteudo e/ou sem colunas modo_*.
            $msg = strtolower($e->getMessage());
            $atividade = null;

            if (str_contains($msg, 'exibir_destaque_imagem_conteudo')) {
                $sqlComModosSemExibir = (string) preg_replace(
                    '/\s*a\.exibir_destaque_imagem_conteudo,\s*/',
                    ' ',
                    $sqlComModos
                );
                try {
                    $atividade = $this->db->fetchAssociative($sqlComModosSemExibir, $params, $types);
                } catch (\Throwable $e2) {
                    $e = $e2;
                    $msg = strtolower($e2->getMessage());
                }
            }

            if (
                $atividade === null
                && (
                    strpos($msg, 'modo_aprender') !== false
                    || strpos($msg, 'modo_praticar') !== false
                    || strpos($msg, 'usar_tempo_limite') !== false
                    || strpos($msg, 'tempo_limite_minutos') !== false
                )
            ) {
                $sqlSemModos = "
                SELECT 
                    a.id,
                    a.disciplina_id,
                    a.titulo,
                    a.subtitulo,
                    a.descricao,
                    a.ano_letivo_id,
                    a.tema,
                    a.conteudo_json,
                    a.conteudo_html,
                    a.miniatura_atividade,
                    a.imagem_conteudo,
                    a.professor_id,
                    a.eh_rascunho,
                    a.anexos AS anexos_ids_json,
                    a.created_at,
                    a.updated_at,
                    d.nome as disciplina_nome,
                    d.cor as disciplina_cor,
                    d.cor_background as disciplina_cor_background,
                    u.nome_completo as professor_nome
                FROM atividades a
                LEFT JOIN disciplinas d ON d.id = :disciplina_id
                LEFT JOIN usuarios u ON a.professor_id = u.id
                WHERE a.id = :atividade_id
                  AND (a.disciplina_id = :disciplina_id
                       OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = a.id AND ad.disciplina_id = :disciplina_id))
            ";
                $atividade = $this->db->fetchAssociative($sqlSemModos, $params, $types);
                if (is_array($atividade)) {
                    $atividade['modo_aprender'] = 1;
                    $atividade['modo_praticar'] = 1;
                    $atividade['usar_tempo_limite'] = 0;
                    $atividade['tempo_limite_minutos'] = null;
                }
            }

            if ($atividade === null) {
                throw $e;
            }
        }

            if (!$atividade) {
                return null;
            }

            // Fase 2.2 (Jun 2026): aluno nunca recebe payload de atividade em rascunho.
            // Excepcao: o proprio professor dono. Admin/CRM (user_type vazio ou diferente
            // de 'aluno') passa sem filtro. Retornar null faz o handler responder 404.
            $ehRascunhoAtividade = (int) ($atividade['eh_rascunho'] ?? 0) === 1;
            $professorIdAtividade = (int) ($atividade['professor_id'] ?? 0);
            if ($userType === 'aluno' && $ehRascunhoAtividade && $professorIdAtividade !== $userId) {
                return null;
            }

            // Normalização: garante 0/1 na resposta da API.
            $atividade['eh_rascunho'] = $ehRascunhoAtividade ? 1 : 0;
            $atividade['modo_aprender'] = (int) ($atividade['modo_aprender'] ?? 1) === 1 ? 1 : 0;
            $atividade['modo_praticar'] = (int) ($atividade['modo_praticar'] ?? 1) === 1 ? 1 : 0;
            $atividade['usar_tempo_limite'] = (int) ($atividade['usar_tempo_limite'] ?? 0) === 1 ? 1 : 0;
            $atividade['tempo_limite_minutos'] = isset($atividade['tempo_limite_minutos'])
                ? (int) $atividade['tempo_limite_minutos']
                : null;
            $atividade['exibir_destaque_imagem_conteudo'] = (int) ($atividade['exibir_destaque_imagem_conteudo'] ?? 1) === 1 ? 1 : 0;

            /* Item 6 Fase 1: lista completa de disciplinas (multi-disciplina, sem "principal").
               Lê da tabela N:N atividades_disciplinas com fallback para a coluna legacy
               atividades.disciplina_id. Ordenada alfabeticamente. O campo singular
               `disciplina_nome` e o legacy `disciplina_id` continuam preenchidos por
               compat com consumidores antigos. */
            $atividade['disciplinas'] = DisciplinasHelper::obterDisciplinasDaAtividade($this->db, $atividadeId);
            if (empty($atividade['disciplina_nome']) && !empty($atividade['disciplinas'])) {
                $atividade['disciplina_nome'] = (string) $atividade['disciplinas'][0]['nome'];
            }

            // Ano letivo (tabela anos_letivos pode não existir)
            $atividade['ano_letivo_nome'] = null;
            $atividade['ano_letivo_nomes'] = [];
            if (!empty($atividade['ano_letivo_id'])) {
                try {
                    $ano = $this->db->fetchAssociative('SELECT nome FROM anos_letivos WHERE id = ?', [$atividade['ano_letivo_id']]);
                    if ($ano) {
                        $atividade['ano_letivo_nome'] = $ano['nome'];
                    }
                } catch (\Throwable $e) {
                    // ignora se anos_letivos não existir
                }
            }

            // Fallback: se existir coluna "ano" (varchar) na tabela atividades
            if (empty($atividade['ano_letivo_nome'])) {
                try {
                    $row = $this->db->fetchAssociative('SELECT ano FROM atividades WHERE id = ? AND disciplina_id = ?', [$atividadeId, $disciplinaId]);
                    if (!empty($row['ano'])) {
                        $atividade['ano_letivo_nome'] = $row['ano'];
                    }
                } catch (\Throwable $e) {
                    // ignora
                }
            }

            // Atividade pode pertencer a múltiplos anos letivos (tabela de vínculo)
            try {
                $anosRows = $this->db->fetchAllAssociative(
                    'SELECT aa.ano_letivo_id, al.nome
                     FROM atividades_anos_letivos aa
                     LEFT JOIN anos_letivos al ON al.id = aa.ano_letivo_id
                     WHERE aa.atividade_id = ?
                     ORDER BY aa.ano_letivo_id ASC',
                    [$atividadeId]
                );
                foreach ($anosRows as $rowAno) {
                    $nomeAno = trim((string) ($rowAno['nome'] ?? ''));
                    if ($nomeAno !== '') {
                        $atividade['ano_letivo_nomes'][] = $nomeAno;
                    }
                }
                $atividade['ano_letivo_nomes'] = array_values(array_unique($atividade['ano_letivo_nomes']));
            } catch (\Throwable $e) {
                // ignora se tabela de vínculo não existir
            }

            if (empty($atividade['ano_letivo_nomes']) && !empty($atividade['ano_letivo_nome'])) {
                $atividade['ano_letivo_nomes'] = [$atividade['ano_letivo_nome']];
            }

            // Conteúdo: prioridade para as colunas da tabela (conteudo_html, miniatura_atividade, imagem_conteudo).
            // Anexos e perguntas vêm apenas de conteudo_json.
            $atividade['conteudo'] = null;
            $atividade['anexos'] = [];
            $atividade['links'] = [];
            $atividade['perguntas'] = [];
            $atividade['pdf_principal_url'] = null;
            $atividade['pdf_principal_nome'] = null;
            $atividade['pdf_principal_anexo_id'] = null;

            if (!empty($atividade['conteudo_json'])) {
                $conteudo = json_decode($atividade['conteudo_json'], true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($conteudo)) {
                    $atividade['conteudo'] = $conteudo;
                    $atividade['anexos'] = $conteudo['anexos'] ?? [];
                    $atividade['links'] = $conteudo['links'] ?? [];
                    $atividade['perguntas'] = $conteudo['perguntas'] ?? [];
                }
            }

            // Links relacionais: tabela atividades_links (se existir) tem prioridade
            try {
                $rowsLinks = $this->db->fetchAllAssociative(
                    'SELECT id, titulo, url, ordem FROM atividades_links WHERE atividade_id = ? ORDER BY ordem ASC, id ASC',
                    [$atividadeId]
                );
                $linksOut = [];
                foreach ($rowsLinks as $r) {
                    $url = trim((string) ($r['url'] ?? ''));
                    if ($url === '') continue;
                    $linksOut[] = [
                        'id' => isset($r['id']) ? (int) $r['id'] : null,
                        'titulo' => trim((string) ($r['titulo'] ?? '')) ?: null,
                        'url' => $url,
                        'ordem' => isset($r['ordem']) ? (int) $r['ordem'] : 0,
                    ];
                }
                if (!empty($linksOut)) {
                    $atividade['links'] = $linksOut;
                }
            } catch (\Throwable $e) {
                // ignora se tabela não existir
            }

            // Se existir tabela de anexos relacionais, usa-a como fonte principal dos anexos.
            $disciplinaPrincipalAtividade = isset($atividade['disciplina_id']) ? (int) $atividade['disciplina_id'] : $disciplinaId;
            try {
                $anexosRows = $this->db->fetchAllAssociative(
                    'SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, ordem, pdf_principal
                     FROM atividades_anexos
                     WHERE atividade_id = ?
                       AND (disciplina_id = ? OR disciplina_id = ?)
                     ORDER BY pdf_principal DESC, ordem ASC, id ASC',
                    [$atividadeId, $disciplinaId, $disciplinaPrincipalAtividade]
                );
            } catch (\Throwable $e) {
                try {
                    // Compatibilidade com ambientes sem a coluna pdf_principal.
                    $anexosRows = $this->db->fetchAllAssociative(
                        'SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, ordem
                         FROM atividades_anexos
                         WHERE atividade_id = ?
                           AND (disciplina_id = ? OR disciplina_id = ?)
                         ORDER BY ordem ASC, id ASC',
                        [$atividadeId, $disciplinaId, $disciplinaPrincipalAtividade]
                    );
                } catch (\Throwable $e2) {
                    $anexosRows = [];
                }
            }

            if (!empty($anexosRows)) {
                $anexosFormatados = [];
                foreach ($anexosRows as $rowAnexo) {
                    $urlAnexo = trim((string) ($rowAnexo['caminho_arquivo'] ?? ''));
                    if ($urlAnexo === '') {
                        continue;
                    }
                    $nomeAnexo = trim((string) ($rowAnexo['nome_arquivo'] ?? ''));
                    $tipoAnexo = strtolower(trim((string) ($rowAnexo['tipo_arquivo'] ?? '')));
                    $anexosFormatados[] = [
                        'id' => isset($rowAnexo['id']) ? (int) $rowAnexo['id'] : null,
                        'titulo' => $nomeAnexo !== '' ? $nomeAnexo : 'Anexo',
                        'nome_arquivo' => $nomeAnexo,
                        'url' => $urlAnexo,
                        'caminho_arquivo' => $urlAnexo,
                        'tipo' => $tipoAnexo !== '' ? $tipoAnexo : 'outro',
                        'tamanho' => isset($rowAnexo['tamanho']) && (int) $rowAnexo['tamanho'] > 0 ? (int) $rowAnexo['tamanho'] : null,
                        'pdf_principal' => isset($rowAnexo['pdf_principal']) ? (int) $rowAnexo['pdf_principal'] : 0,
                    ];
                }
                if (!empty($anexosFormatados)) {
                    $atividade['anexos'] = $anexosFormatados;
                }
            }

            // Fallback robusto: alguns ambientes guardam apenas IDs de anexos (ex.: [24])
            // na coluna atividades.anexos ou dentro do JSON. Nesses casos, hidrata os anexos.
            $anexosNormalizados = [];
            foreach (($atividade['anexos'] ?? []) as $anexoAtual) {
                if (!is_array($anexoAtual)) {
                    continue;
                }
                $urlAtual = trim((string) ($anexoAtual['url'] ?? $anexoAtual['caminho_arquivo'] ?? ''));
                if ($urlAtual === '') {
                    continue;
                }
                $anexosNormalizados[] = [
                    'id' => isset($anexoAtual['id']) ? (int) $anexoAtual['id'] : null,
                    'titulo' => (string) ($anexoAtual['titulo'] ?? $anexoAtual['nome_arquivo'] ?? 'Anexo'),
                    'nome_arquivo' => (string) ($anexoAtual['nome_arquivo'] ?? $anexoAtual['titulo'] ?? ''),
                    'url' => $urlAtual,
                    'caminho_arquivo' => $urlAtual,
                    'tipo' => (string) ($anexoAtual['tipo'] ?? $anexoAtual['tipo_arquivo'] ?? 'outro'),
                    'tamanho' => isset($anexoAtual['tamanho']) ? $anexoAtual['tamanho'] : null,
                    'pdf_principal' => isset($anexoAtual['pdf_principal']) ? (int) $anexoAtual['pdf_principal'] : 0,
                ];
            }

            $idsAnexos = [];
            $idsJsonRaw = $atividade['anexos_ids_json'] ?? null;
            if (is_string($idsJsonRaw) && trim($idsJsonRaw) !== '') {
                $idsDec = json_decode($idsJsonRaw, true);
                if (is_array($idsDec)) {
                    foreach ($idsDec as $idRaw) {
                        if (is_numeric($idRaw) && (int) $idRaw > 0) {
                            $idsAnexos[] = (int) $idRaw;
                        }
                    }
                }
            } elseif (is_array($idsJsonRaw)) {
                foreach ($idsJsonRaw as $idRaw) {
                    if (is_numeric($idRaw) && (int) $idRaw > 0) {
                        $idsAnexos[] = (int) $idRaw;
                    }
                }
            }
            foreach (($atividade['anexos'] ?? []) as $anexoRaw) {
                if (is_numeric($anexoRaw) && (int) $anexoRaw > 0) {
                    $idsAnexos[] = (int) $anexoRaw;
                } elseif (is_array($anexoRaw) && isset($anexoRaw['id']) && is_numeric($anexoRaw['id']) && (int) $anexoRaw['id'] > 0) {
                    $idsAnexos[] = (int) $anexoRaw['id'];
                }
            }
            $idsAnexos = array_values(array_unique($idsAnexos));

            if (!empty($idsAnexos)) {
                $ph = implode(',', array_fill(0, count($idsAnexos), '?'));
                $rowsByIds = [];
                try {
                    $rowsByIds = $this->db->fetchAllAssociative(
                        'SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, ordem, pdf_principal
                         FROM atividades_anexos
                         WHERE id IN (' . $ph . ')
                         ORDER BY id ASC',
                        $idsAnexos
                    );
                } catch (\Throwable $e) {
                    try {
                        $rowsByIds = $this->db->fetchAllAssociative(
                            'SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho, ordem
                             FROM atividades_anexos
                             WHERE id IN (' . $ph . ')
                             ORDER BY id ASC',
                            $idsAnexos
                        );
                    } catch (\Throwable $e2) {
                        $rowsByIds = [];
                    }
                }

                foreach ($rowsByIds as $rowAnexo) {
                    $urlAnexo = trim((string) ($rowAnexo['caminho_arquivo'] ?? ''));
                    if ($urlAnexo === '') continue;
                    $anexosNormalizados[] = [
                        'id' => isset($rowAnexo['id']) ? (int) $rowAnexo['id'] : null,
                        'titulo' => trim((string) ($rowAnexo['nome_arquivo'] ?? '')) ?: 'Anexo',
                        'nome_arquivo' => trim((string) ($rowAnexo['nome_arquivo'] ?? '')),
                        'url' => $urlAnexo,
                        'caminho_arquivo' => $urlAnexo,
                        'tipo' => strtolower(trim((string) ($rowAnexo['tipo_arquivo'] ?? ''))) ?: 'outro',
                        'tamanho' => isset($rowAnexo['tamanho']) && (int) $rowAnexo['tamanho'] > 0 ? (int) $rowAnexo['tamanho'] : null,
                        'pdf_principal' => isset($rowAnexo['pdf_principal']) ? (int) $rowAnexo['pdf_principal'] : 0,
                    ];
                }

                // Fallback extra: IDs podem ser do anexos_repositorio (ex.: [24]).
                $rowsRepo = [];
                try {
                    $rowsRepo = $this->db->fetchAllAssociative(
                        'SELECT id, nome_arquivo, caminho_arquivo, url_arquivo, tipo_arquivo, tamanho, status
                         FROM anexos_repositorio
                         WHERE id IN (' . $ph . ')
                           AND status = ?',
                        array_merge($idsAnexos, ['ativo'])
                    );
                } catch (\Throwable $e) {
                    try {
                        $rowsRepo = $this->db->fetchAllAssociative(
                            'SELECT id, nome_arquivo, caminho_arquivo, url_arquivo, tipo_arquivo, tamanho
                             FROM anexos_repositorio
                             WHERE id IN (' . $ph . ')',
                            $idsAnexos
                        );
                    } catch (\Throwable $e2) {
                        $rowsRepo = [];
                    }
                }

                foreach ($rowsRepo as $rowRepo) {
                    $idRepo = isset($rowRepo['id']) ? (int) $rowRepo['id'] : null;
                    if (!$idRepo) continue;
                    $urlRepo = trim((string) ($rowRepo['url_arquivo'] ?? ''));
                    $caminhoRepo = trim((string) ($rowRepo['caminho_arquivo'] ?? ''));
                    if ($urlRepo !== '') {
                        $pathUrl = (string) (parse_url($urlRepo, PHP_URL_PATH) ?? '');
                        if ($pathUrl !== '' && preg_match('#^/api/v1/crm/anexos/arquivo/\d+$#', $pathUrl)) {
                            // Evita host absoluto (rota relativa) e usa rota local da API.
                            $urlRepo = $pathUrl;
                        }
                    }
                    if ($urlRepo === '' && $caminhoRepo !== '') {
                        $urlRepo = $caminhoRepo;
                    }
                    if ($urlRepo === '') {
                        $urlRepo = '/api/v1/crm/anexos/arquivo/' . $idRepo;
                    }
                    $anexosNormalizados[] = [
                        'id' => $idRepo,
                        'titulo' => trim((string) ($rowRepo['nome_arquivo'] ?? '')) ?: 'Anexo',
                        'nome_arquivo' => trim((string) ($rowRepo['nome_arquivo'] ?? '')),
                        'url' => $urlRepo,
                        'caminho_arquivo' => $caminhoRepo !== '' ? $caminhoRepo : $urlRepo,
                        'tipo' => strtolower(trim((string) ($rowRepo['tipo_arquivo'] ?? ''))) ?: 'outro',
                        'tamanho' => isset($rowRepo['tamanho']) && (int) $rowRepo['tamanho'] > 0 ? (int) $rowRepo['tamanho'] : null,
                        'pdf_principal' => 0,
                    ];
                }
            }

            if (!empty($anexosNormalizados)) {
                $vistos = [];
                $final = [];
                foreach ($anexosNormalizados as $aNorm) {
                    $kId = isset($aNorm['id']) && $aNorm['id'] ? 'id:' . (int) $aNorm['id'] : null;
                    $kUrl = 'url:' . strtolower(trim((string) ($aNorm['url'] ?? '')));
                    $k = $kId ?: $kUrl;
                    if ($k === 'url:' || isset($vistos[$k])) continue;
                    $vistos[$k] = true;
                    $final[] = $aNorm;
                }
                $atividade['anexos'] = $final;
            } else {
                $atividade['anexos'] = [];
            }

            $isPdfAnexo = static function (array $anexo): bool {
                $tipo = strtolower(trim((string) ($anexo['tipo'] ?? $anexo['tipo_arquivo'] ?? '')));
                $url = strtolower(trim((string) ($anexo['url'] ?? $anexo['caminho_arquivo'] ?? '')));
                $nome = strtolower(trim((string) ($anexo['nome_arquivo'] ?? $anexo['titulo'] ?? '')));
                if ($tipo !== '' && str_contains($tipo, 'pdf')) {
                    return true;
                }
                return str_contains($url, '.pdf') || str_contains($nome, '.pdf');
            };

            $pdfPrincipal = null;
            foreach ($atividade['anexos'] as $anexo) {
                if (!is_array($anexo)) {
                    continue;
                }
                if ((int) ($anexo['pdf_principal'] ?? 0) === 1 && $isPdfAnexo($anexo)) {
                    $pdfPrincipal = $anexo;
                    break;
                }
            }
            if ($pdfPrincipal === null) {
                foreach ($atividade['anexos'] as $anexo) {
                    if (is_array($anexo) && $isPdfAnexo($anexo)) {
                        $pdfPrincipal = $anexo;
                        break;
                    }
                }
            }
            if (is_array($pdfPrincipal)) {
                $atividade['pdf_principal_url'] = $pdfPrincipal['url'] ?? $pdfPrincipal['caminho_arquivo'] ?? null;
                $atividade['pdf_principal_nome'] = $pdfPrincipal['nome_arquivo'] ?? $pdfPrincipal['titulo'] ?? 'PDF principal';
                $atividade['pdf_principal_anexo_id'] = isset($pdfPrincipal['id']) ? (int) $pdfPrincipal['id'] : null;
            }

            $c = $atividade['conteudo'] ?? [];

            // Imagem miniatura (header): coluna miniatura_atividade; fallback conteudo_json.imagem_principal
            $atividade['imagem_principal'] = !empty($atividade['miniatura_atividade'])
                ? $atividade['miniatura_atividade']
                : ($c['imagem_principal'] ?? null);

            // Imagem de conteúdo (aba Conteúdo): coluna imagem_conteudo; fallback conteudo_json.imagem_secundaria
            $atividade['imagem_secundaria'] = !empty($atividade['imagem_conteudo'])
                ? $atividade['imagem_conteudo']
                : ($c['imagem_secundaria'] ?? null);

            // HTML do conteúdo: coluna conteudo_html; fallback conteudo_json.conteudo_html ou .html
            if (empty($atividade['conteudo_html'])) {
                $atividade['conteudo_html'] = $c['conteudo_html'] ?? $c['html'] ?? null;
            }

            // Remover o JSON bruto da resposta; o objeto fica em "conteudo"
            unset($atividade['conteudo_json']);

            // Progresso do utilizador autenticado em relação a esta atividade.
            // Quando não há sessão (userId == 0), devolvemos um objeto neutro (tudo false).
            $progresso = [
                'aprender_concluido' => false,
                'praticar_concluido' => false,
                'visualizado' => false,
                'concluida' => false,
            ];
            if ($userId > 0) {
                try {
                    $row = $this->db->fetchAssociative(
                        'SELECT aprender_concluido_em, praticar_concluido_em
                         FROM usuarios_atividades_progresso
                         WHERE usuario_id = ? AND atividade_id = ? AND disciplina_id = ?
                         LIMIT 1',
                        [$userId, $atividadeId, $disciplinaId]
                    );
                    if (is_array($row)) {
                        $progresso['aprender_concluido'] = !empty($row['aprender_concluido_em']);
                        $progresso['praticar_concluido'] = !empty($row['praticar_concluido_em']);
                    }
                } catch (\Throwable $e) {
                    // Tabela ainda não migrada — assume sem progresso. Não fatal.
                }
                try {
                    $vis = $this->db->fetchOne(
                        'SELECT 1 FROM visualizacoes_atividades WHERE usuario_id = ? AND atividade_id = ? LIMIT 1',
                        [$userId, $atividadeId]
                    );
                    $progresso['visualizado'] = (bool) $vis;
                } catch (\Throwable $e) {
                    // ignora
                }

                $progresso['concluida'] = $this->calcularConcluida(
                    (int) ($atividade['modo_aprender'] ?? 0),
                    (int) ($atividade['modo_praticar'] ?? 0),
                    $progresso
                );
            }
            $atividade['progresso'] = $progresso;

            return $atividade;
    }

    /**
     * Aplica a matriz de "conclusão por atividade" combinando modos disponíveis e progresso do aluno:
     *  - Sem nenhum modo  → basta ter visualizado a página de detalhes.
     *  - Só Aprender      → basta ter concluído Aprender.
     *  - Só Praticar      → basta ter concluído Praticar.
     *  - Ambos os modos   → concluir Praticar (que só se desbloqueia depois de Aprender, via gating UI).
     */
    private function calcularConcluida(int $modoApr, int $modoPra, array $p): bool
    {
        if (!$modoApr && !$modoPra) {
            return !empty($p['visualizado']);
        }
        if ($modoApr && !$modoPra) {
            return !empty($p['aprender_concluido']);
        }
        if (!$modoApr && $modoPra) {
            return !empty($p['praticar_concluido']);
        }
        return !empty($p['praticar_concluido']);
    }

    /**
     * GET /atividades/:disciplina_id/:atividade_id/detalhes
     * Retorna estrutura similar ao json/atividades-detalhes.json
     * Requer autenticação (token JWT)
     */
    public function obterDetalhes(Request $request, Response $response, array $args): Response
    {
        try {
            $disciplinaId = (int) $args['disciplina_id'];
            $atividadeId = (int) $args['atividade_id'];

            // Buscar detalhes da atividade
            $detalhes = $this->db->fetchAssociative(
                'SELECT * FROM atividades_detalhes 
                 WHERE atividade_id = ? AND disciplina_id = ?',
                [$atividadeId, $disciplinaId]
            );

            if (!$detalhes) {
                return $this->errorResponse($response, 'Detalhes da atividade não encontrados', 404);
            }

            // Buscar anexos
            $anexos = $this->db->fetchAllAssociative(
                'SELECT nome_arquivo, caminho_arquivo, tipo_arquivo, tamanho 
                 FROM atividades_anexos 
                 WHERE atividade_id = ? AND disciplina_id = ? 
                 ORDER BY ordem ASC',
                [$atividadeId, $disciplinaId]
            );

            // Buscar perguntas
            $perguntas = $this->db->fetchAllAssociative(
                'SELECT pergunta, tipo, ordem 
                 FROM atividades_perguntas 
                 WHERE atividade_id = ? AND disciplina_id = ? 
                 ORDER BY ordem ASC',
                [$atividadeId, $disciplinaId]
            );

            // Estruturar resposta similar ao JSON
            $resultado = [
                'id' => (int) $detalhes['id'],
                'imagem_principal' => $detalhes['imagem_principal'],
                'conteudo_html' => $detalhes['conteudo_html'],
                'imagem_secundaria' => $detalhes['imagem_secundaria'],
                'anexos' => $anexos,
                'perguntas' => $perguntas
            ];

            return $this->successResponse($response, $resultado);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * GET /atividades/:disciplina_id/:atividade_id/exercicios
     * Retorna estrutura similar ao json/atividades-exercicios.json
     * Requer autenticação (token JWT)
     */
    public function obterExercicios(Request $request, Response $response, array $args): Response
    {
        try {
            $disciplinaId = (int) $args['disciplina_id'];
            $atividadeId = (int) $args['atividade_id'];
            $query = $request->getQueryParams();
            $modoExercicio = $this->normalizarModoExercicio($query['modo_exercicio'] ?? $query['modo'] ?? null);

            // Verificar se a atividade existe e está vinculada a esta disciplina (direto ou via atividades_disciplinas)
            $atividade = $this->db->fetchAssociative(
                'SELECT a.titulo, a.disciplina_id, a.professor_id, a.eh_rascunho FROM atividades a
                 WHERE a.id = ?
                   AND (a.disciplina_id = ? OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = a.id AND ad.disciplina_id = ?))',
                [$atividadeId, $disciplinaId, $disciplinaId]
            );

            if (!$atividade) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            // Fase 2.3 (Jun 2026): se a atividade esta em rascunho, alunos nao podem
            // carregar exercicios — somente o professor dono (e admin/CRM). Aplica
            // mesma regra do `fetchAtividadeData`.
            $userIdAttrEx = $request->getAttribute('user_id');
            $userIdEx = is_numeric($userIdAttrEx) ? (int) $userIdAttrEx : 0;
            $userTypeEx = (string) ($request->getAttribute('user_type') ?? '');
            $ehRascunhoAtv = (int) ($atividade['eh_rascunho'] ?? 0) === 1;
            $profIdAtv = (int) ($atividade['professor_id'] ?? 0);
            if ($userTypeEx === 'aluno' && $ehRascunhoAtv && $profIdAtv !== $userIdEx) {
                return $this->errorResponse($response, 'Atividade não encontrada', 404);
            }

            // Gating server-side de modo (Jun 2026): rejeita pedidos para um modo
            // que o professor não disponibilizou, ou Praticar sem Aprender
            // concluído. Defesa em profundidade contra bypass do frontend.
            $bloqueio = $this->validarGatingModoExercicio($request, $atividadeId, $disciplinaId, $modoExercicio);
            if ($bloqueio !== null) {
                return $this->errorResponse($response, $bloqueio['message'], $bloqueio['http'], $bloqueio['code']);
            }

            // Exercícios: uma única lista por atividade (disciplina_id na tabela é a "principal")
            $disciplinaIdParaExercicios = (int) ($atividade['disciplina_id'] ?? $disciplinaId);
            $exercicios = $this->db->fetchAllAssociative(
                'SELECT * FROM atividades_exercicios 
                 WHERE atividade_id = ? AND disciplina_id = ?
                 ORDER BY ordem ASC',
                [$atividadeId, $disciplinaIdParaExercicios]
            );
            if (empty($exercicios) && $disciplinaIdParaExercicios !== $disciplinaId) {
                $exercicios = $this->db->fetchAllAssociative(
                    'SELECT * FROM atividades_exercicios WHERE atividade_id = ? ORDER BY ordem ASC',
                    [$atividadeId]
                );
            }
            $exercicios = $this->filtrarExerciciosPorModo($exercicios, $modoExercicio);

            // Para cada exercício, buscar opções se necessário
            foreach ($exercicios as &$exercicio) {
                $exercicio = CoordenadaCorretaMerge::mergeIntoCoordenadaCorreta($exercicio);
                $tipoNorm = strtolower(trim((string) ($exercicio['tipo'] ?? '')));
                if ($tipoNorm === 'image_multi_points') {
                    $exercicio['coordenada_correta'] = ImageMultiRegions::coordenadaCorretaListForClient($exercicio['coordenada_correta'] ?? null);
                    unset($exercicio['resposta_correta']);
                }
                if (!isset($exercicio['modo_exercicio']) || !in_array((string) $exercicio['modo_exercicio'], ['aprender', 'praticar'], true)) {
                    $exercicio['modo_exercicio'] = in_array((string) ($exercicio['tipo'] ?? ''), ['introducao', 'video'], true) ? 'aprender' : 'praticar';
                }
                // Buscar opções para exercícios de múltipla escolha ou seleção múltipla
                if (in_array($exercicio['tipo'], ['multiple_choice', 'multiple_selection'])) {
                    $opcoes = $this->db->fetchAllAssociative(
                        'SELECT ' . \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::selectColumnsSql() . '
                         FROM exercicios_opcoes 
                         WHERE exercicio_id = ? 
                         ORDER BY ordem ASC',
                        [$exercicio['id']]
                    );

                    // Formatar opções conforme o tipo
                    $exercicio['opcoes'] = [];
                    foreach ($opcoes as $opcao) {
                        $letra = $opcao['letra'] ?? null;
                        $opcaoFormatada = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::decodeRow(
                            $opcao,
                            $letra !== null ? (string) $letra : null
                        );
                        if ($letra && empty($opcaoFormatada['letra'])) {
                            $opcaoFormatada['letra'] = $letra;
                        }
                        if ($opcao['id_opcao']) {
                            $opcaoFormatada['id'] = $opcao['id_opcao'];
                        }
                        $exercicio['opcoes'][] = $opcaoFormatada;
                    }
                }

                // Converter resposta_correta para formato apropriado
                if ($exercicio['tipo'] === 'true_false') {
                    $exercicio['resposta_correta'] = (bool) $exercicio['resposta_correta'];
                } elseif (in_array($exercicio['tipo'], ['multiple_choice', 'multiple_selection'], true) && !empty($exercicio['resposta_correta'])) {
                    $rawResposta = $exercicio['resposta_correta'];
                    if (is_string($rawResposta)) {
                        $decoded = json_decode($rawResposta, true);
                        if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                            $exercicio['resposta_correta'] = array_values(array_filter(array_map(static function ($v) {
                                return strtoupper(trim((string) $v));
                            }, $decoded)));
                        } else {
                            $respStr = strtoupper(trim($rawResposta));
                            $exercicio['resposta_correta'] = $respStr !== '' ? [$respStr] : [];
                        }
                    }
                    if ($exercicio['tipo'] === 'multiple_selection' && is_array($exercicio['resposta_correta'])) {
                        $exercicio['respostas_corretas'] = $exercicio['resposta_correta'];
                    }
                }

                // text_input: GET devolvia só colunas BD (frase, lacunas_json); alinhar a por-ordem / Twig
                $tipoRow = strtolower(trim((string) ($exercicio['tipo'] ?? '')));
                if ($tipoRow === 'text_input') {
                    if (!empty($exercicio['frase']) && empty($exercicio['frase_completa'])) {
                        $exercicio['frase_completa'] = (string) $exercicio['frase'];
                    }
                    $lacTi = null;
                    if (!empty($exercicio['lacunas_json'])) {
                        $rawLj = $exercicio['lacunas_json'];
                        if (is_string($rawLj)) {
                            $lacTi = json_decode($rawLj, true);
                        } elseif (is_array($rawLj)) {
                            $lacTi = $rawLj;
                        }
                    }
                    if (is_array($lacTi) && $lacTi !== []) {
                        $exercicio['lacunas'] = array_values($lacTi);
                    }
                    $lacunasAtual = $exercicio['lacunas'] ?? [];
                    $fraseParaLac = trim((string) ($exercicio['frase_completa'] ?? $exercicio['frase'] ?? ''));
                    if ($lacunasAtual === [] && $fraseParaLac !== '') {
                        $built = self::buildTextInputLacunasFromFrase($fraseParaLac);
                        if ($built !== []) {
                            $exercicio['lacunas'] = $built;
                        }
                    }
                }
            }
            unset($exercicio);

            // Estruturar resposta similar ao JSON
            $resultado = [
                'titulo' => $atividade['titulo'],
                'disciplinaId' => $disciplinaId,
                'atividadeId' => $atividadeId,
                'modo_exercicio' => $modoExercicio,
                'exercicios' => $exercicios
            ];

            return $this->successResponse($response, $resultado);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /exercicios/por-ordem
     * Body: { "disciplina_id": int, "atividade_id": int }
     * 1) Lê ordem_json da tabela ordem_exercicios (ex: [3, 1, 2, 4, 5, 6, 7, 8, 9]).
     * 2) Busca exercicios_geral pelos IDs (ordem do DB não importa).
     * 3) Monta a resposta na ordem EXATA de ordem_json: primeiro id 3, depois 1, depois 2, etc.
     */
    public function obterExerciciosPorOrdem(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            if (!is_array($data)) {
                $raw = (string) $request->getBody();
                $data = json_decode($raw, true);
            }
            $data = is_array($data) ? $data : [];

            $disciplinaId = (int) ($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0);
            $atividadeId = (int) ($data['atividade_id'] ?? $data['atividadeId'] ?? 0);
            $modoExercicio = $this->normalizarModoExercicio($data['modo_exercicio'] ?? $data['modo'] ?? null);

            if ($disciplinaId < 0 || $atividadeId < 0) {
                return $this->errorResponse($response, 'disciplina_id e atividade_id são obrigatórios no body e devem ser inteiros não negativos (>= 0)', 400);
            }

            // Fase 2.4 (Jun 2026): verifica rascunho antes de devolver a ordem dos
            // exercicios. Igual ao `obterExercicios` — aluno nao dono recebe 404.
            $atividadeCheck = $this->db->fetchAssociative(
                'SELECT a.professor_id, a.eh_rascunho FROM atividades a WHERE a.id = ? LIMIT 1',
                [$atividadeId]
            );
            if ($atividadeCheck) {
                $userIdAttrOrd = $request->getAttribute('user_id');
                $userIdOrd = is_numeric($userIdAttrOrd) ? (int) $userIdAttrOrd : 0;
                $userTypeOrd = (string) ($request->getAttribute('user_type') ?? '');
                $ehRascunhoOrd = (int) ($atividadeCheck['eh_rascunho'] ?? 0) === 1;
                $profIdOrd = (int) ($atividadeCheck['professor_id'] ?? 0);
                if ($userTypeOrd === 'aluno' && $ehRascunhoOrd && $profIdOrd !== $userIdOrd) {
                    return $this->errorResponse($response, 'Atividade não encontrada', 404);
                }
            }

            // Gating server-side de modo (Jun 2026): mesma regra do `obterExercicios`.
            // Garante que a API por-ordem não devolve perguntas do Praticar quando o
            // Aprender ainda não foi concluído.
            $bloqueioOrd = $this->validarGatingModoExercicio($request, $atividadeId, $disciplinaId, $modoExercicio);
            if ($bloqueioOrd !== null) {
                return $this->errorResponse($response, $bloqueioOrd['message'], $bloqueioOrd['http'], $bloqueioOrd['code']);
            }

            // ordem_exercicios tem uma linha por atividade; disciplina_id pode ser a principal
            $ordemExercicio = $this->db->fetchAssociative(
                'SELECT oe.id, oe.atividade_id, oe.disciplina_id, oe.ordem_json FROM ordem_exercicios oe
                 WHERE oe.atividade_id = ?
                   AND (oe.disciplina_id = ? OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = oe.atividade_id AND ad.disciplina_id = ?))',
                [$atividadeId, $disciplinaId, $disciplinaId]
            );
            if (!$ordemExercicio) {
                $ordemExercicio = $this->db->fetchAssociative(
                    'SELECT id, atividade_id, disciplina_id, ordem_json FROM ordem_exercicios WHERE atividade_id = ?',
                    [$atividadeId]
                );
                if ($ordemExercicio) {
                    $ok = $this->db->fetchOne(
                        'SELECT 1 FROM atividades a WHERE a.id = ? AND (a.disciplina_id = ? OR EXISTS (SELECT 1 FROM atividades_disciplinas ad WHERE ad.atividade_id = a.id AND ad.disciplina_id = ?))',
                        [$atividadeId, $disciplinaId, $disciplinaId]
                    );
                    if (!$ok) {
                        $ordemExercicio = false;
                    }
                }
            }

            if (!$ordemExercicio) {
                return $this->errorResponse($response, 'Registro não encontrado na tabela ordem_exercicios para os IDs fornecidos', 404);
            }

            $ordemJson = $ordemExercicio['ordem_json'];
            $ordemIds = is_string($ordemJson) ? json_decode($ordemJson, true) : $ordemJson;
            if (!is_array($ordemIds)) {
                return $this->errorResponse($response, 'Erro ao decodificar ordem_json', 500);
            }
            $ordemIds = array_values(array_map('intval', $ordemIds));

            if (empty($ordemIds)) {
                return $this->successResponse($response, [
                    'disciplina_id' => $disciplinaId,
                    'atividade_id' => $atividadeId,
                    'ordem_exercicio_id' => (int) $ordemExercicio['id'],
                    'ordem' => [],
                    'exercicios' => []
                ]);
            }

            $placeholders = implode(',', array_fill(0, count($ordemIds), '?'));
            $queryParams = array_merge($ordemIds, [$atividadeId]);
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM atividades_exercicios WHERE id IN (' . $placeholders . ') AND atividade_id = ?',
                $queryParams
            );

            // Fallback legado para ambientes que ainda dependem de exercicios_geral.
            $isLegacySource = false;
            if (empty($rows)) {
                $rows = $this->db->fetchAllAssociative('SELECT * FROM exercicios_geral WHERE id IN (' . $placeholders . ')', $ordemIds);
                $isLegacySource = true;
            }

            $decodeJsonOrArray = static function ($value) {
                if ($value === null || $value === '') return null;
                if (is_array($value)) return $value;
                $decoded = json_decode((string) $value, true);
                return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
            };

            $parseCsvList = static function (?string $value): array {
                if ($value === null || trim($value) === '') return [];
                return array_values(array_filter(array_map('trim', explode(',', $value)), static fn($v) => $v !== ''));
            };

            $porId = [];
            foreach ($rows as $row) {
                $row = CoordenadaCorretaMerge::mergeIntoCoordenadaCorreta($row);
                $id = (int) ($row['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }

                if ($isLegacySource) {
                    // Preserva comportamento legado sem alterar payload antigo.
                    $jsonFields = [
                        'opcoes_json' => 'opcoes',
                        'resposta_correta_json' => 'resposta_correta',
                        'lacunas_json' => 'lacunas',
                        'palavras_opcoes_json' => 'palavras_opcoes',
                        'coluna_esquerda_json' => 'coluna_esquerda',
                        'coluna_direita_json' => 'coluna_direita',
                        'relacionamentos_json' => 'relacionamentos'
                    ];
                    $removeKeys = ['created_at', 'updated_at', 'disciplina_id', 'atividade_id'];
                    $ex = $row;
                    foreach ($jsonFields as $jsonKey => $newKey) {
                        if (!empty($ex[$jsonKey])) {
                            $decoded = json_decode((string) $ex[$jsonKey], true);
                            if (json_last_error() === JSON_ERROR_NONE) {
                                $ex[$newKey] = $decoded;
                            }
                            unset($ex[$jsonKey]);
                        }
                    }
                    foreach ($removeKeys as $k) {
                        unset($ex[$k]);
                    }
                    $ex = array_filter($ex, static fn($v) => $v !== null);
                    $ex['id'] = $id;
                    $ex['tipo'] = $row['tipo'] ?? null;
                    $ex['tipo_exercicio'] = $row['tipo_exercicio'] ?? '';
                    $ex['modo_exercicio'] = in_array((string) ($row['modo_exercicio'] ?? ''), ['aprender', 'praticar'], true)
                        ? (string) $row['modo_exercicio']
                        : (in_array((string) ($row['tipo_exercicio'] ?? ''), ['introducao', 'video'], true) ? 'aprender' : 'praticar');
                    // image_multi_points: um único {"polygon":[…]} ou {"x","y"} tem de virar lista (igual ImageMultiRegions / aprender).
                    $tipoExLegacy = strtolower(trim((string) ($ex['tipo_exercicio'] ?? '')));
                    if ($tipoExLegacy === 'image_multi_points' && array_key_exists('coordenada_correta', $ex)) {
                        $ex['coordenada_correta'] = ImageMultiRegions::coordenadaCorretaListForClient($ex['coordenada_correta']);
                    }
                    if ($tipoExLegacy === 'image_multi_points') {
                        unset($ex['resposta_correta']);
                    }
                    $porId[$id] = $ex;
                    continue;
                }

                $tipo = strtolower(trim((string) ($row['tipo'] ?? '')));
                $ex = [
                    'id' => $id,
                    'tipo' => $tipo,
                    'tipo_exercicio' => $tipo,
                    'modo_exercicio' => in_array((string) ($row['modo_exercicio'] ?? ''), ['aprender', 'praticar'], true)
                        ? (string) $row['modo_exercicio']
                        : (in_array($tipo, ['introducao', 'video'], true) ? 'aprender' : 'praticar'),
                    'titulo_exercicio' => $row['titulo'] ?? null,
                    'descricao' => $row['descricao'] ?? null,
                ];
                if (array_key_exists('imagem_url', $row)) {
                    $img = trim((string) ($row['imagem_url'] ?? ''));
                    if ($img !== '') {
                        $ex['imagem_url'] = $img;
                    }
                }
                if (array_key_exists('imagem_fonte', $row)) {
                    $fonte = trim((string) ($row['imagem_fonte'] ?? ''));
                    if ($fonte !== '') {
                        $ex['imagem_fonte'] = $fonte;
                    }
                }
                if (array_key_exists('imagem_legenda', $row)) {
                    $leg = trim((string) ($row['imagem_legenda'] ?? ''));
                    if ($leg !== '') {
                        $ex['imagem_legenda'] = $leg;
                    }
                }

                if (!empty($row['texto'])) {
                    $ex['texto'] = $row['texto'];
                }
                if (!empty($row['video_url'])) {
                    $ex['video'] = $row['video_url'];
                }
                if (!empty($row['frase'])) {
                    $ex['frase_completa'] = $row['frase'];
                }

                if ($tipo === 'true_false') {
                    $ex['resposta_booleana'] = ((string) ($row['resposta_correta'] ?? '0')) === '1';
                } elseif ($tipo === 'multiple_choice' || $tipo === 'multiple_selection') {
                    if (!empty($row['resposta_correta'])) {
                        $rawResposta = $row['resposta_correta'];
                        $decodedResposta = $decodeJsonOrArray($rawResposta);
                        if (is_array($decodedResposta)) {
                            $ex['resposta_correta'] = array_values(array_filter(array_map(function ($v) {
                                return strtoupper(trim((string) $v));
                            }, $decodedResposta)));
                        } else {
                            $respStr = strtoupper(trim((string) $rawResposta));
                            if ($respStr !== '') {
                                $ex['resposta_correta'] = [$respStr];
                            }
                        }
                        if ($tipo === 'multiple_selection' && is_array($ex['resposta_correta'] ?? null)) {
                            $ex['respostas_corretas'] = $ex['resposta_correta'];
                        }
                    }
                } elseif ($tipo === 'drag_order') {
                    $ordemCorreta = $parseCsvList(isset($row['ordem_correta']) ? (string) $row['ordem_correta'] : null);
                    if (!empty($ordemCorreta)) {
                        $ex['resposta_correta'] = $ordemCorreta;
                    }
                } elseif ($tipo === 'map_drag') {
                    $coord = $decodeJsonOrArray($row['coordenada_correta'] ?? null);
                    if (is_array($coord) && isset($coord['x'], $coord['y'])) {
                        $ex['coordenada_x'] = (int) $coord['x'];
                        $ex['coordenada_y'] = (int) $coord['y'];
                    }
                } elseif ($tipo === 'image_multi_points') {
                    $ex['texto'] = isset($row['texto']) ? trim((string) $row['texto']) : null;
                    $ex['coordenada_correta'] = ImageMultiRegions::coordenadaCorretaListForClient($row['coordenada_correta'] ?? null);
                    // Gabarito são as regiões; coluna resposta_correta na BD pode ser "answered" (metadado), não o JSON de polígonos.
                    unset($ex['resposta_correta']);
                } elseif ($tipo === 'column_matching') {
                    $rels = $decodeJsonOrArray($row['relacionamentos_corretos'] ?? null);
                    if (is_array($rels)) {
                        $ex['relacionamentos'] = $rels;
                    }
                } elseif ($tipo === 'fill_blanks') {
                    $pares = $parseCsvList(isset($row['resposta_correta']) ? (string) $row['resposta_correta'] : null);
                    if (!empty($pares)) {
                        $lacunas = [];
                        foreach ($pares as $par) {
                            $parts = explode(':', $par, 2);
                            if (count($parts) === 2) {
                                $lacunas[] = ['posicao' => (int) trim($parts[0]), 'palavra' => trim($parts[1])];
                            }
                        }
                        if (!empty($lacunas)) {
                            $ex['lacunas'] = $lacunas;
                        }
                    }
                    $palavras = $parseCsvList(isset($row['palavras_opcoes']) ? (string) $row['palavras_opcoes'] : null);
                    if (!empty($palavras)) {
                        $ex['palavras_opcoes'] = $palavras;
                    }
                    $lacFb = $decodeJsonOrArray($row['lacunas_json'] ?? null);
                    if (is_array($lacFb) && $lacFb !== []) {
                        $ex['lacunas'] = array_values($lacFb);
                    }
                } elseif ($tipo === 'text_input') {
                    $lacTi = $decodeJsonOrArray($row['lacunas_json'] ?? null);
                    if (is_array($lacTi) && $lacTi !== []) {
                        $ex['lacunas'] = array_values($lacTi);
                    }
                    $lacunasAtual = $ex['lacunas'] ?? [];
                    $fraseTi = trim((string) ($ex['frase_completa'] ?? ''));
                    if ($lacunasAtual === [] && $fraseTi !== '') {
                        $built = self::buildTextInputLacunasFromFrase($fraseTi);
                        if ($built !== []) {
                            $ex['lacunas'] = $built;
                        }
                    }
                }

                // Opções normalizadas por tipo (fonte: exercicios_opcoes).
                if (in_array($tipo, ['multiple_choice', 'multiple_selection', 'drag_order', 'column_matching'], true)) {
                    $opcoesDb = $this->db->fetchAllAssociative(
                        'SELECT ' . \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::selectColumnsSql()
                            . ' FROM exercicios_opcoes WHERE exercicio_id = ? ORDER BY ordem ASC',
                        [$id]
                    );
                    if ($tipo === 'column_matching') {
                        $left = [];
                        $right = [];
                        foreach ($opcoesDb as $op) {
                            $item = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::decodeRow($op, null);
                            if (!empty($op['id_opcao'])) {
                                $item['id'] = (string) $op['id_opcao'];
                            }
                            $col = strtolower(trim((string) ($op['coluna'] ?? '')));
                            if ($col === 'direita' || $col === 'right') {
                                $right[] = $item;
                            } else {
                                $left[] = $item;
                            }
                        }
                        if (!empty($left)) {
                            $ex['coluna_esquerda'] = $left;
                        }
                        if (!empty($right)) {
                            $ex['coluna_direita'] = $right;
                        }
                    } else {
                        $opcoes = [];
                        foreach ($opcoesDb as $op) {
                            $letra = !empty($op['letra']) ? (string) $op['letra'] : null;
                            $item = \MiniPassageiros\Api\Service\MultipleChoiceOpcoes::decodeRow($op, $letra);
                            if ($letra && empty($item['letra'])) {
                                $item['letra'] = $letra;
                            }
                            if (!empty($op['id_opcao'])) $item['id'] = (string) $op['id_opcao'];
                            $opcoes[] = $item;
                        }
                        if (!empty($opcoes)) $ex['opcoes'] = $opcoes;
                    }
                }

                $porId[$id] = $ex;
            }

            // Ordem estrita: percorrer APENAS ordem_json; a ordem de $rows é ignorada.
            $exerciciosNaOrdem = [];
            foreach ($ordemIds as $id) {
                $id = (int) $id;
                if (isset($porId[$id])) {
                    $exerciciosNaOrdem[] = $porId[$id];
                }
            }
            $exerciciosNaOrdem = $this->filtrarExerciciosPorModo($exerciciosNaOrdem, $modoExercicio);

            $timerConfig = $this->buscarFlagTempoLimite($atividadeId, $disciplinaId);

            $tituloAtividadeResposta = '';
            try {
                $rowTitulo = $this->db->fetchAssociative(
                    'SELECT titulo FROM atividades WHERE id = ? LIMIT 1',
                    [$atividadeId],
                    [ParameterType::INTEGER]
                );
                if (is_array($rowTitulo) && !empty($rowTitulo['titulo'])) {
                    $tituloAtividadeResposta = trim((string) $rowTitulo['titulo']);
                }
            } catch (\Throwable $e) {
                $tituloAtividadeResposta = '';
            }

            return $this->successResponse($response, [
                'disciplina_id' => $disciplinaId,
                'atividade_id' => $atividadeId,
                'ordem_exercicio_id' => (int) $ordemExercicio['id'],
                'ordem' => array_values($ordemIds),
                'modo_exercicio' => $modoExercicio,
                'titulo' => $tituloAtividadeResposta,
                'usar_tempo_limite' => (int) ($timerConfig['usar_tempo_limite'] ?? 0) === 1 ? 1 : 0,
                'tempo_limite_minutos' => $timerConfig['tempo_limite_minutos'] ?? null,
                'exercicios' => array_values($exerciciosNaOrdem)
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Lacunas para text_input quando lacunas_json está vazio mas a frase tem marcadores (ex.: "______" como no CRM).
     *
     * @return list<array<string, mixed>>
     */
    private static function buildTextInputLacunasFromFrase(string $frase): array
    {
        $frase = trim($frase);
        if ($frase === '') {
            return [];
        }
        if (str_contains($frase, '______')) {
            $parts = explode('______', $frase);
        } else {
            $split = preg_split('/_{3,}/', $frase);
            $parts = is_array($split) ? $split : [];
        }
        if (count($parts) < 2) {
            return [];
        }
        $gapCount = count($parts) - 1;
        $lacunas = [];
        for ($i = 0; $i < $gapCount; $i++) {
            $lacunas[] = [
                'texto_antes' => $parts[$i] ?? '',
                'texto_depois' => ($i === $gapCount - 1) ? ($parts[$i + 1] ?? '') : null,
                'placeholder' => 'escreve aqui...',
            ];
        }

        return $lacunas;
    }

    private function normalizarModoExercicio(mixed $modo): ?string
    {
        if ($modo === null) {
            return null;
        }
        $m = strtolower(trim((string) $modo));
        return in_array($m, ['aprender', 'praticar'], true) ? $m : null;
    }

    /**
     * Defesa em profundidade: valida que o modo pedido está disponível na
     * atividade (flag `modo_aprender`/`modo_praticar`). Espelha a lógica do
     * `AprenderController::validarGatingModo()` (camada de proxy).
     *
     * Devolve `null` quando o pedido pode prosseguir, ou um array com
     * `['code', 'message', 'http']` para o caller responder com erro.
     *
     * Tolerante a BD legada: erro em qualquer SELECT silencia e deixa passar.
     */
    private function validarGatingModoExercicio(
        Request $request,
        int $atividadeId,
        int $disciplinaId,
        ?string $modoExercicio
    ): ?array {
        if (!in_array($modoExercicio, ['aprender', 'praticar'], true)) {
            return null;
        }
        if ($atividadeId <= 0) {
            return null;
        }

        try {
            $atividade = $this->db->fetchAssociative(
                'SELECT modo_aprender, modo_praticar FROM atividades WHERE id = ? LIMIT 1',
                [$atividadeId]
            );
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($atividade)) {
            return null;
        }

        $modoApr = (int) ($atividade['modo_aprender'] ?? 1) === 1;
        $modoPra = (int) ($atividade['modo_praticar'] ?? 1) === 1;

        if ($modoExercicio === 'aprender' && !$modoApr) {
            return [
                'code' => 'modo_indisponivel',
                'message' => 'O modo Aprender não está disponível nesta atividade.',
                'http' => 403,
            ];
        }
        if ($modoExercicio === 'praticar' && !$modoPra) {
            return [
                'code' => 'modo_indisponivel',
                'message' => 'O modo Praticar não está disponível nesta atividade.',
                'http' => 403,
            ];
        }

        return null;
    }

    /**
     * Espelha `AprenderController::aprenderTemExercicios` — verifica se a
     * atividade tem pelo menos um exercício elegível para o modo Aprender,
     * seguindo o mesmo critério do `filtrarExerciciosPorModo`.
     *
     * Tolerante a falhas: em caso de erro de BD devolve `true` (assume que
     * tem) para não bloquear sem certeza.
     */
    private function aprenderTemExercicios(int $atividadeId): bool
    {
        if ($atividadeId <= 0) {
            return true;
        }
        try {
            $existe = $this->db->fetchOne(
                "SELECT 1 FROM atividades_exercicios
                  WHERE atividade_id = ?
                    AND (
                          LOWER(COALESCE(modo_exercicio, '')) = 'aprender'
                       OR (
                            LOWER(COALESCE(modo_exercicio, '')) NOT IN ('aprender', 'praticar')
                            AND LOWER(COALESCE(tipo, '')) IN ('introducao', 'video')
                          )
                    )
                  LIMIT 1",
                [$atividadeId]
            );
            return !empty($existe);
        } catch (\Throwable $e) {
            return true;
        }
    }

    /**
     * @param array<int, array<string, mixed>> $exercicios
     * @return array<int, array<string, mixed>>
     */
    private function filtrarExerciciosPorModo(array $exercicios, ?string $modo): array
    {
        if ($modo === null) {
            return $exercicios;
        }
        return array_values(array_filter($exercicios, function ($ex) use ($modo) {
            if (!is_array($ex)) {
                return false;
            }
            $modoEx = strtolower(trim((string) ($ex['modo_exercicio'] ?? '')));
            if (!in_array($modoEx, ['aprender', 'praticar'], true)) {
                $tipoEx = strtolower(trim((string) ($ex['tipo_exercicio'] ?? $ex['tipo'] ?? '')));
                $modoEx = in_array($tipoEx, ['introducao', 'video'], true) ? 'aprender' : 'praticar';
            }
            return $modoEx === $modo;
        }));
    }

    private function buscarFlagTempoLimite(int $atividadeId, int $disciplinaId): array
    {
        try {
            $row = $this->db->fetchAssociative(
                'SELECT usar_tempo_limite, tempo_limite_minutos FROM atividades WHERE id = ? AND disciplina_id = ? LIMIT 1',
                [$atividadeId, $disciplinaId],
                [ParameterType::INTEGER, ParameterType::INTEGER]
            );
            if (!is_array($row)) {
                return ['usar_tempo_limite' => 0, 'tempo_limite_minutos' => null];
            }
            return [
                'usar_tempo_limite' => isset($row['usar_tempo_limite']) ? (int) $row['usar_tempo_limite'] : 0,
                'tempo_limite_minutos' => isset($row['tempo_limite_minutos']) ? (int) $row['tempo_limite_minutos'] : null,
            ];
        } catch (\Throwable $e) {
            // fallback para ambientes sem migration aplicada
            return ['usar_tempo_limite' => 0, 'tempo_limite_minutos' => null];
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
    private function errorResponse(Response $response, string $message, int $statusCode = 500, ?string $errorCode = null): Response
    {
        $errorPayload = [
            'message' => $message,
            'code' => $statusCode,
        ];
        if ($errorCode !== null && $errorCode !== '') {
            $errorPayload['code_text'] = $errorCode;
        }
        $response->getBody()->write(json_encode([
            'success' => false,
            'error' => $errorPayload,
        ]));

        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }
}
