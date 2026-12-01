<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Service\ImageMultiRegions;
use MiniPassageiros\Api\Service\MultipleChoiceOpcoes;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class CrmController
{
    private Environment $twig;
    private Connection $db;

    public function __construct(Environment $twig, Connection $db)
    {
        $this->twig = $twig;
        $this->db = $db;
    }

    /**
     * Página principal do CRM (menu geral e formulário de nova atividade).
     */
    public function index(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $apiBaseUrl = rtrim((string) (getenv('API_BASE_URL') ?: $_ENV['API_BASE_URL'] ?? ''), '/');
        $token = $_SESSION['token'] ?? '';
        $anosLetivos = [];
        try {
            $anosLetivos = $this->db->fetchAllAssociative(
                'SELECT id, nome FROM anos_letivos ORDER BY id ASC'
            );
        } catch (\Throwable $e) {
            $anosLetivos = [];
        }
        $html = $this->twig->render('crm/index.html.twig', [
            'activeMenu' => 'crm',
            'apiBaseUrl' => $apiBaseUrl,
            'token' => $token,
            'anosLetivos' => $anosLetivos,
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Proxy para criação de atividade completa no CRM.
     * Usa o token da sessão do backend para evitar problemas de token expirado no navegador.
     */
    public function criarAtividadeCompleta(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        try {
            $token = $_SESSION['token'] ?? '';

            $payload = $request->getParsedBody();
            if (empty($payload)) {
                $raw = (string) $request->getBody();
                $payload = json_decode($raw, true) ?: [];
            }
            if (!is_array($payload)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Payload inválido. Envie JSON no formato esperado.'
                ], 400);
            }

            [$payloadNormalizado, $errosPayload] = $this->normalizarPayloadAtividadeCompleta($payload);
            if (!empty($errosPayload)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Payload inválido para criação de atividade completa.',
                    'errors' => $errosPayload
                ], 400);
            }

            $apiBaseUrl = $this->resolverApiBaseUrl($request);
            if ($apiBaseUrl === null) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Não foi possível resolver a URL base da API.'
                ], 500);
            }

            $atividadeIdExistente = isset($payload['atividade_id']) ? (int) $payload['atividade_id'] : 0;
            if ($atividadeIdExistente > 0) {
                return $this->atualizarAtividadeCompletaViaApi(
                    $response,
                    $payloadNormalizado,
                    $atividadeIdExistente,
                    $token,
                    $apiBaseUrl
                );
            }

            $activityPayload = $payloadNormalizado;
            unset($activityPayload['exercicios']);
            $links = [];
            if (isset($activityPayload['links']) && is_array($activityPayload['links'])) {
                $links = $activityPayload['links'];
            }
            // Fallback de persistência (compat): grava também em conteudo_json.links,
            // pois alguns ambientes podem não ter a tabela atividades_links criada.
            if (!empty($links) && array_key_exists('conteudo_json', $activityPayload)) {
                $cjRaw = $activityPayload['conteudo_json'] ?? null;
                $cjArr = null;
                if (is_string($cjRaw) && trim($cjRaw) !== '') {
                    $dec = json_decode($cjRaw, true);
                    if (is_array($dec)) {
                        $cjArr = $dec;
                    }
                } elseif (is_array($cjRaw)) {
                    $cjArr = $cjRaw;
                }
                if (!is_array($cjArr)) {
                    $cjArr = [];
                }
                $cjArr['links'] = $links;
                $activityPayload['conteudo_json'] = json_encode($cjArr, JSON_UNESCAPED_UNICODE);
            }
            $steps = [];

            // 1) Criar atividade
            $rAtividade = $this->postJsonApi($apiBaseUrl, '/crm/atividades', $activityPayload, $token);
            $steps[] = ['etapa' => 'criar_atividade', 'status_http' => $rAtividade['status'], 'response' => $rAtividade['data']];
            if (!$rAtividade['ok']) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Falha ao criar atividade (etapa 1).',
                    'etapa' => 'criar_atividade',
                    'steps' => $steps,
                    'debug_payload_enviado' => $activityPayload
                ], 400);
            }

            $atividadeId = (int) (($rAtividade['data']['data']['id'] ?? 0));
            if ($atividadeId <= 0) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'API não retornou id válido da atividade criada.',
                    'etapa' => 'criar_atividade',
                    'steps' => $steps
                ], 502);
            }

            // Links agora são persistidos pela própria API (/crm/atividades) quando enviados no payload.

            // 2) Criar exercícios unitariamente
            $listaEx = $payloadNormalizado['exercicios'] ?? [];
            if (!is_array($listaEx)) {
                $listaEx = [];
            }
            $exerciciosIds = [];
            foreach ($listaEx as $idx => $ex) {
                $exPayload = $ex;
                $exPayload['disciplina_id'] = $payloadNormalizado['disciplina_id'];
                $exPayload['atividade_id'] = $atividadeId;
                $exPayload['titulo_atividade'] = $payloadNormalizado['titulo'];
                $exPayload['ordem'] = $idx;
                $exPayload['page'] = $idx + 1;
                $rEx = $this->postJsonApi($apiBaseUrl, '/crm/exercicios', $exPayload, $token);
                $steps[] = ['etapa' => 'criar_exercicio_' . ($idx + 1), 'status_http' => $rEx['status'], 'response' => $rEx['data']];
                if (!$rEx['ok']) {
                    return $this->jsonResponse($response, [
                        'success' => false,
                        'message' => 'Falha ao criar exercício #' . ($idx + 1) . ' (etapa 2).',
                        'etapa' => 'criar_exercicios',
                        'steps' => $steps,
                        'atividade_id_criada' => $atividadeId,
                        'debug_payload_enviado' => $exPayload
                    ], 400);
                }

                $exId = (int) (($rEx['data']['data']['id'] ?? 0));
                if ($exId <= 0) {
                    return $this->jsonResponse($response, [
                        'success' => false,
                        'message' => 'API não retornou id válido para exercício #' . ($idx + 1) . '.',
                        'etapa' => 'criar_exercicios',
                        'steps' => $steps,
                        'atividade_id_criada' => $atividadeId
                    ], 502);
                }
                $exerciciosIds[] = $exId;
            }

            // 3) Gravar ordem dos exercícios
            if (empty($exerciciosIds)) {
                return $this->jsonResponse($response, [
                    'success' => true,
                    'message' => 'Atividade criada com sucesso.',
                    'data' => [
                        'atividade_id' => $atividadeId,
                        'exercicios_ids' => [],
                        'ordem' => []
                    ],
                    'steps' => $steps,
                    'proxy_meta' => [
                        'api_base_url' => $apiBaseUrl,
                        'strategy' => 'unitario_sequencial',
                        'skip_ordem' => true
                    ]
                ], 200);
            }
            $ordemPayload = [
                'atividade_id' => $atividadeId,
                'disciplina_id' => $payloadNormalizado['disciplina_id'],
                'ordem_exercicios' => $exerciciosIds,
            ];
            $rOrdem = $this->postJsonApi($apiBaseUrl, '/crm/ordem-exercicios', $ordemPayload, $token);
            $steps[] = ['etapa' => 'gravar_ordem', 'status_http' => $rOrdem['status'], 'response' => $rOrdem['data']];
            if (!$rOrdem['ok']) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Falha ao gravar ordem dos exercícios (etapa 3).',
                    'etapa' => 'gravar_ordem',
                    'steps' => $steps,
                    'atividade_id_criada' => $atividadeId,
                    'exercicios_ids_criados' => $exerciciosIds
                ], 400);
            }

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Atividade e exercícios criados com sucesso (fluxo unitário).',
                'data' => [
                    'atividade_id' => $atividadeId,
                    'exercicios_ids' => $exerciciosIds,
                    'ordem' => $exerciciosIds
                ],
                'steps' => $steps,
                'proxy_meta' => [
                    'api_base_url' => $apiBaseUrl,
                    'strategy' => 'unitario_sequencial'
                ]
            ], 200);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Erro ao criar atividade: ' . $e->getMessage()
            ], 500);
        }
    }

    private function resolverApiBaseUrl(Request $request): ?string
    {
        $apiBaseUrl = rtrim((string) (getenv('API_BASE_URL') ?: $_ENV['API_BASE_URL'] ?? ''), '/');
        if ($apiBaseUrl !== '') {
            return $apiBaseUrl;
        }

        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: 'http';
        $host = $uri->getHost();
        $port = $uri->getPort();
        if ($host === '') {
            return null;
        }
        $isDefaultPort = ($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443) || $port === null;
        $portPart = $isDefaultPort ? '' : (':' . $port);
        return $scheme . '://' . $host . $portPart . '/api/v1';
    }

    /**
     * @return array{ok: bool, status: int, data: mixed}
     */
    private function postJsonApi(string $apiBaseUrl, string $path, array $payload, string $token): array
    {
        $base = preg_match('#/api/v1$#i', $apiBaseUrl) ? $apiBaseUrl : ($apiBaseUrl . '/api/v1');
        $url = $base . (str_starts_with($path, '/') ? $path : ('/' . $path));

        $headers = ['Content-Type: application/json'];
        if (trim($token) !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return [
                'ok' => false,
                'status' => 0,
                'data' => ['success' => false, 'message' => 'Falha cURL: ' . $curlErr]
            ];
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            $decoded = ['success' => false, 'message' => 'Resposta não-JSON da API', 'raw' => $raw];
        }

        $ok = ($status >= 200 && $status < 300) && (($decoded['success'] ?? false) === true);
        return ['ok' => $ok, 'status' => $status, 'data' => $decoded];
    }

    /**
     * @return array{ok: bool, status: int, data: mixed}
     */
    private function requestJsonApi(string $method, string $apiBaseUrl, string $path, array $payload, string $token): array
    {
        $base = preg_match('#/api/v1$#i', $apiBaseUrl) ? $apiBaseUrl : ($apiBaseUrl . '/api/v1');
        $url = $base . (str_starts_with($path, '/') ? $path : ('/' . $path));

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (trim($token) !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        $raw = curl_exec($ch);
        $curlErr = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false) {
            return [
                'ok' => false,
                'status' => 0,
                'data' => ['success' => false, 'message' => 'Falha cURL: ' . $curlErr],
            ];
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            $decoded = ['success' => false, 'message' => 'Resposta não-JSON da API', 'raw' => $raw];
        }

        $ok = ($status >= 200 && $status < 300) && (($decoded['success'] ?? false) === true);
        return ['ok' => $ok, 'status' => $status, 'data' => $decoded];
    }

    /**
     * Atualiza atividade existente (rascunho ou republicação): PUT metadados + replace exercícios.
     */
    private function atualizarAtividadeCompletaViaApi(
        Response $response,
        array $p,
        int $atividadeId,
        string $token,
        string $apiBaseUrl
    ): Response {
        $uid = (int) ($_SESSION['user']['id'] ?? 0);
        if ($uid <= 0) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Inicie sessão para guardar o rascunho na sua conta.',
            ], 401);
        }
        $owner = $this->db->fetchAssociative('SELECT id, professor_id FROM atividades WHERE id = ?', [$atividadeId]);
        if (!$owner) {
            return $this->jsonResponse($response, ['success' => false, 'message' => 'Atividade não encontrada.'], 404);
        }
        if ((int) ($owner['professor_id'] ?? 0) !== $uid) {
            return $this->jsonResponse($response, ['success' => false, 'message' => 'Sem permissão para alterar esta atividade.'], 403);
        }

        $senha = (string) (getenv('CRM_ATIVIDADES_SENHA') ?: '');
        $ehRascunho = !empty($p['eh_rascunho']);

        $activityPayload = $p;
        unset($activityPayload['exercicios'], $activityPayload['eh_rascunho']);
        $links = [];
        if (isset($activityPayload['links']) && is_array($activityPayload['links'])) {
            $links = $activityPayload['links'];
        }
        if (!empty($links) && array_key_exists('conteudo_json', $activityPayload)) {
            $cjRaw = $activityPayload['conteudo_json'] ?? null;
            $cjArr = null;
            if (is_string($cjRaw) && trim($cjRaw) !== '') {
                $dec = json_decode($cjRaw, true);
                if (is_array($dec)) {
                    $cjArr = $dec;
                }
            } elseif (is_array($cjRaw)) {
                $cjArr = $cjRaw;
            }
            if (!is_array($cjArr)) {
                $cjArr = [];
            }
            $cjArr['links'] = $links;
            $activityPayload['conteudo_json'] = json_encode($cjArr, JSON_UNESCAPED_UNICODE);
        }

        $putBody = [
            'titulo' => $activityPayload['titulo'],
            'subtitulo' => $activityPayload['subtitulo'] ?? null,
            'descricao' => $activityPayload['descricao'] ?? null,
            'ano_letivo_id' => $activityPayload['ano_letivo_id'] ?? null,
            'tema' => $activityPayload['tema'] ?? null,
            'miniatura_atividade' => $activityPayload['miniatura_atividade'] ?? null,
            'imagem_conteudo' => $activityPayload['imagem_conteudo'] ?? null,
            'exibir_destaque_imagem_conteudo' => $activityPayload['exibir_destaque_imagem_conteudo'] ?? 1,
            'professor_id' => $activityPayload['professor_id'] ?? null,
            'modo_aprender' => $activityPayload['modo_aprender'] ?? 1,
            'modo_praticar' => $activityPayload['modo_praticar'] ?? 1,
            'usar_tempo_limite' => $activityPayload['usar_tempo_limite'] ?? 0,
            'tempo_limite_minutos' => $activityPayload['tempo_limite_minutos'] ?? null,
            'eh_rascunho' => $ehRascunho ? 1 : 0,
            'senha' => $senha,
        ];
        if (array_key_exists('conteudo_json', $activityPayload)) {
            $putBody['conteudo_json'] = $activityPayload['conteudo_json'];
        }
        if (array_key_exists('conteudo_html', $activityPayload)) {
            $putBody['conteudo_html'] = $activityPayload['conteudo_html'];
        }

        // Guião / anexos do repositório: só envia no PUT quando há dados (evita apagar anexos em atualizações parciais).
        $idsAn = isset($activityPayload['anexos_ids']) && is_array($activityPayload['anexos_ids'])
            ? array_values(array_filter(array_map('intval', $activityPayload['anexos_ids']), static fn (int $v): bool => $v > 0))
            : [];
        $urlsAn = isset($activityPayload['anexos_urls']) && is_array($activityPayload['anexos_urls'])
            ? array_values(array_filter(array_map(static fn ($v): string => trim((string) $v), $activityPayload['anexos_urls']), static fn (string $v): bool => $v !== ''))
            : [];
        $principalAn = isset($activityPayload['anexo_principal_repo_id']) && is_numeric($activityPayload['anexo_principal_repo_id'])
            ? (int) $activityPayload['anexo_principal_repo_id']
            : 0;
        if ($principalAn > 0 && $idsAn === [] && $urlsAn === []) {
            $idsAn = [$principalAn];
        }
        if ($idsAn !== []) {
            $putBody['anexos_ids'] = $idsAn;
        }
        if ($urlsAn !== []) {
            $putBody['anexos_urls'] = $urlsAn;
        }
        if ($principalAn > 0) {
            $putBody['anexo_principal_repo_id'] = $principalAn;
        }

        $pathPut = '/crm/atividades/' . $atividadeId . '?senha=' . rawurlencode($senha);
        $rPut = $this->requestJsonApi('PUT', $apiBaseUrl, $pathPut, $putBody, $token);
        if (!$rPut['ok']) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Falha ao atualizar metadados da atividade.',
                'etapa' => 'atualizar_atividade',
                'response' => $rPut['data'],
            ], 400);
        }

        $listaEx = $p['exercicios'] ?? [];
        if (!is_array($listaEx)) {
            $listaEx = [];
        }
        $listaEx = array_values($listaEx);

        $ordemOut = [];
        $replaceSkipped = false;
        if ($listaEx === []) {
            // Não apagar exercícios na BD quando o payload veio vazio (ex.: DOM ainda não hidratado).
            $replaceSkipped = true;
        } else {
            $replaceBody = [
                'senha' => $senha,
                'exercicios' => $listaEx,
            ];
            $pathRep = '/crm/atividades/' . $atividadeId . '/exercicios-replace?senha=' . rawurlencode($senha);
            $rRep = $this->postJsonApi($apiBaseUrl, $pathRep, $replaceBody, $token);
            if (!$rRep['ok']) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Falha ao atualizar exercícios da atividade.',
                    'etapa' => 'exercicios_replace',
                    'response' => $rRep['data'],
                ], 400);
            }
            if (isset($rRep['data']['data']['ordem_exercicios']) && is_array($rRep['data']['data']['ordem_exercicios'])) {
                $ordemOut = $rRep['data']['data']['ordem_exercicios'];
            }
        }

        return $this->jsonResponse($response, [
            'success' => true,
            'message' => $ehRascunho ? 'Rascunho guardado na sua conta.' : 'Atividade atualizada com sucesso.',
            'data' => [
                'atividade_id' => $atividadeId,
                'exercicios_ids' => $ordemOut,
                'ordem' => $ordemOut,
                'exercicios_replace_skipped' => $replaceSkipped,
            ],
            'proxy_meta' => [
                'api_base_url' => $apiBaseUrl,
                'strategy' => $replaceSkipped ? 'upsert_metadata_only' : 'upsert_replace',
            ],
        ], 200);
    }

    /**
     * Ajusta o payload para o formato exato esperado por /api/v1/crm/atividades-completas.
     *
     * @return array{0: array, 1: array}
     */
    private function normalizarPayloadAtividadeCompleta(array $payload): array
    {
        $erros = [];

        $ehRascunho = !empty($payload['eh_rascunho']);
        $titulo = trim((string) ($payload['titulo'] ?? ''));
        // Múltiplas disciplinas: disciplina_ids[] ou disciplina_id (único); aceita ambos para 1 disciplina
        $rawDiscIds = $payload['disciplina_ids'] ?? null;
        $rawDiscId = $payload['disciplina_id'] ?? null;
        if (is_array($rawDiscIds)) {
            $disciplinaIds = array_values(array_map('intval', array_filter($rawDiscIds)));
        } else {
            $disciplinaIds = [];
        }
        if (empty($disciplinaIds) && $rawDiscId !== '' && $rawDiscId !== null && is_numeric($rawDiscId) && (int) $rawDiscId > 0) {
            $disciplinaIds = [(int) $rawDiscId];
        }
        $disciplinaId = !empty($disciplinaIds) ? $disciplinaIds[0] : -1;
        // Múltiplos anos: ano_letivo_ids[] ou ano_letivo_id (único, opcional)
        $rawAnoIds = $payload['ano_letivo_ids'] ?? null;
        $rawAnoId = $payload['ano_letivo_id'] ?? null;
        if (is_array($rawAnoIds)) {
            $anoLetivoIds = array_values(array_map('intval', array_filter($rawAnoIds)));
        } else {
            $anoLetivoIds = [];
        }
        if (empty($anoLetivoIds) && $rawAnoId !== '' && $rawAnoId !== null && is_numeric($rawAnoId) && (int) $rawAnoId > 0) {
            $anoLetivoIds = [(int) $rawAnoId];
        }
        $anoLetivoRaw = !empty($anoLetivoIds) ? $anoLetivoIds[0] : $rawAnoId;
        $professorRaw = $payload['professor_id'] ?? null;
        $modoAprenderRaw = $payload['modo_aprender'] ?? 1;
        $modoPraticarRaw = $payload['modo_praticar'] ?? 1;
        $usarTempoLimiteRaw = $payload['usar_tempo_limite'] ?? 0;
        $tempoLimiteMinutosRaw = $payload['tempo_limite_minutos'] ?? null;

        // Links complementares (nome/título + URL)
        $linksIn = $payload['links'] ?? [];
        $links = [];
        if (is_array($linksIn)) {
            foreach ($linksIn as $i => $l) {
                if (!is_array($l)) {
                    continue;
                }
                $url = trim((string) ($l['url'] ?? $l['href'] ?? ''));
                $linkTitulo = trim((string) ($l['titulo'] ?? $l['nome'] ?? $l['label'] ?? ''));
                if ($url === '') {
                    continue;
                }
                // aceita sem schema (adiciona https:// depois no frontend), mas aqui só filtra espaços
                $links[] = [
                    'titulo' => $linkTitulo !== '' ? $linkTitulo : null,
                    'url' => $url,
                    'ordem' => isset($l['ordem']) && is_numeric($l['ordem']) ? (int) $l['ordem'] : (int) $i,
                ];
            }
        }

        if ($titulo === '' && $ehRascunho) {
            $titulo = 'Rascunho sem título';
        }
        if ($titulo === '') {
            $erros[] = 'titulo é obrigatório.';
        }
        if ($disciplinaId <= 0 || empty($disciplinaIds)) {
            $erros[] = 'Informe ao menos uma disciplina (disciplina_id ou disciplina_ids).';
        }

        $exercicios = $payload['exercicios'] ?? [];
        if (!is_array($exercicios)) {
            $erros[] = 'exercicios deve ser um array.';
            $exercicios = [];
        }

        $exerciciosNormalizados = [];
        foreach ($exercicios as $idx => $ex) {
            if (!is_array($ex)) {
                $erros[] = 'exercicios[' . $idx . '] deve ser objeto.';
                continue;
            }
            [$exNorm, $exErros] = $this->normalizarExercicio($ex, $idx);
            if (!empty($exErros)) {
                $erros = array_merge($erros, $exErros);
                continue;
            }
            $exerciciosNormalizados[] = $exNorm;
        }

        $saida = [
            'titulo' => $titulo,
            'disciplina_id' => $disciplinaId,
            'disciplina_ids' => $disciplinaIds,
            'ano_letivo_id' => ($anoLetivoRaw !== '' && $anoLetivoRaw !== null && is_numeric($anoLetivoRaw)) ? (int) $anoLetivoRaw : null,
            'ano_letivo_ids' => $anoLetivoIds,
            'subtitulo' => isset($payload['subtitulo']) ? trim((string) $payload['subtitulo']) : null,
            'descricao' => isset($payload['descricao']) ? trim((string) $payload['descricao']) : null,
            'tema' => isset($payload['tema']) ? trim((string) $payload['tema']) : null,
            'conteudo_html' => isset($payload['conteudo_html']) ? trim((string) $payload['conteudo_html']) : null,
            'miniatura_atividade' => isset($payload['miniatura_atividade']) ? trim((string) $payload['miniatura_atividade']) : null,
            'imagem_conteudo' => isset($payload['imagem_conteudo']) ? trim((string) $payload['imagem_conteudo']) : null,
            'exibir_destaque_imagem_conteudo' => isset($payload['exibir_destaque_imagem_conteudo']) ? (((int) $payload['exibir_destaque_imagem_conteudo']) === 1 ? 1 : 0) : 1,
            'professor_id' => ($professorRaw !== '' && $professorRaw !== null && is_numeric($professorRaw)) ? (int) $professorRaw : null,
            'modo_aprender' => ((is_numeric($modoAprenderRaw) ? (int) $modoAprenderRaw : 1) === 0) ? 0 : 1,
            'modo_praticar' => ((is_numeric($modoPraticarRaw) ? (int) $modoPraticarRaw : 1) === 0) ? 0 : 1,
            'usar_tempo_limite' => ((is_numeric($usarTempoLimiteRaw) ? (int) $usarTempoLimiteRaw : 0) === 1) ? 1 : 0,
            'tempo_limite_minutos' => ($tempoLimiteMinutosRaw !== '' && $tempoLimiteMinutosRaw !== null && is_numeric($tempoLimiteMinutosRaw) && (int) $tempoLimiteMinutosRaw > 0)
                ? (int) $tempoLimiteMinutosRaw
                : null,
            'exercicios' => $exerciciosNormalizados,
            'links' => $links,
            'eh_rascunho' => $ehRascunho,
        ];

        // Anexos (semântica do CRM): permite anexos via repositório e seleção de PDF principal
        $anexosIds = $payload['anexos_ids'] ?? [];
        if (is_string($anexosIds)) {
            $dec = json_decode((string) $anexosIds, true);
            if (is_array($dec)) {
                $anexosIds = $dec;
            }
        }
        if (!is_array($anexosIds)) {
            $anexosIds = [];
        }
        $anexosIds = array_values(array_unique(array_filter(array_map('intval', $anexosIds), function ($v) {
            return $v > 0;
        })));

        $anexosUrls = $payload['anexos_urls'] ?? [];
        if (is_string($anexosUrls)) {
            $dec = json_decode((string) $anexosUrls, true);
            if (is_array($dec)) {
                $anexosUrls = $dec;
            }
        }
        if (!is_array($anexosUrls)) {
            $anexosUrls = [];
        }
        $anexosUrls = array_values(array_unique(array_filter(array_map(function ($v) {
            return trim((string) $v);
        }, $anexosUrls), function ($v) {
            return $v !== '';
        })));

        $anexoPrincipalRepoId = $payload['anexo_principal_repo_id'] ?? null;
        $anexoPrincipalRepoId = is_numeric($anexoPrincipalRepoId) ? (int) $anexoPrincipalRepoId : null;
        if ($anexoPrincipalRepoId !== null && $anexoPrincipalRepoId <= 0) {
            $anexoPrincipalRepoId = null;
        }

        if (!empty($anexosIds)) {
            $saida['anexos_ids'] = $anexosIds;
        }
        if (!empty($anexosUrls)) {
            $saida['anexos_urls'] = $anexosUrls;
        }
        if ($anexoPrincipalRepoId !== null) {
            $saida['anexo_principal_repo_id'] = $anexoPrincipalRepoId;
        }
        if ($saida['modo_praticar'] !== 1) {
            $saida['usar_tempo_limite'] = 0;
            $saida['tempo_limite_minutos'] = null;
        }

        if (array_key_exists('conteudo_json', $payload)) {
            $conteudo = $payload['conteudo_json'];
            $saida['conteudo_json'] = is_string($conteudo) ? $conteudo : json_encode($conteudo, JSON_UNESCAPED_UNICODE);
        }

        return [$saida, $erros];
    }

    /**
     * @return array{0: array, 1: array}
     */
    private function normalizarExercicio(array $ex, int $idx): array
    {
        $erros = [];
        $tipoExercicio = strtolower(trim((string) ($ex['tipo_exercicio'] ?? '')));
        $tipoRegistro = strtolower(trim((string) ($ex['tipo'] ?? 'exercicio')));
        $modoExercicio = strtolower(trim((string) ($ex['modo_exercicio'] ?? '')));
        $tiposValidos = [
            'introducao', 'video', 'multiple_choice', 'multiple_selection', 'true_false',
            'drag_order', 'map_drag', 'image_multi_points', 'column_matching', 'text_input', 'fill_blanks',
        ];
        if (!in_array($tipoExercicio, $tiposValidos, true)) {
            $erros[] = 'exercicios[' . $idx . '].tipo_exercicio inválido: ' . $tipoExercicio;
            return [[], $erros];
        }
        if (!in_array($tipoRegistro, ['exercicio', 'complementar'], true)) {
            $tipoRegistro = 'exercicio';
        }
        if (!in_array($modoExercicio, ['aprender', 'praticar'], true)) {
            $modoExercicio = in_array($tipoExercicio, ['introducao', 'video'], true) ? 'aprender' : 'praticar';
        }
        if ($modoExercicio === 'praticar') {
            $tipoRegistro = 'exercicio';
        }
        if ($modoExercicio === 'praticar' && in_array($tipoExercicio, ['introducao', 'video'], true)) {
            $erros[] = 'exercicios[' . $idx . ']: tipos introducao e video só são permitidos no modo aprender.';
            return [[], $erros];
        }

        $out = [
            'tipo' => $tipoRegistro,
            'tipo_exercicio' => $tipoExercicio,
            'modo_exercicio' => $modoExercicio,
            'titulo_exercicio' => isset($ex['titulo_exercicio']) ? trim((string) $ex['titulo_exercicio']) : null,
            'descricao' => $this->resolveExercicioDescricao($ex),
        ];
        $imgUrl = isset($ex['imagem_url']) ? trim((string) $ex['imagem_url']) : null;
        if ($imgUrl !== null && $imgUrl !== '') {
            $out['imagem_url'] = $imgUrl;
        } else {
            $out['imagem_url'] = null;
        }

        if ($tipoExercicio === 'introducao') {
            $out['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : '';
        } elseif ($tipoExercicio === 'video') {
            $video = isset($ex['video']) ? trim((string) $ex['video']) : '';
            $out['video'] = $video !== '' ? $video : null;
        } elseif ($tipoExercicio === 'multiple_choice' || $tipoExercicio === 'multiple_selection') {
            $opcoesIn = is_array($ex['opcoes'] ?? null) ? $ex['opcoes'] : [];
            $out['opcoes'] = $this->normalizarOpcoesMultipleChoice($opcoesIn);
            $resp = $ex['resposta_correta'] ?? ($ex['respostas_corretas'] ?? null);
            $respArray = is_array($resp) ? array_values($resp) : [$resp];
            $respArray = array_values(array_filter(array_map(function ($v) {
                return strtoupper(trim((string) $v));
            }, $respArray)));
            $out['resposta_correta'] = $respArray;
            if ($tipoExercicio === 'multiple_selection' && count($respArray) > 0) {
                $out['respostas_corretas'] = $respArray;
            }
        } elseif ($tipoExercicio === 'true_false') {
            $out['resposta_booleana'] = !empty($ex['resposta_booleana']);
        } elseif ($tipoExercicio === 'drag_order') {
            $out['opcoes'] = is_array($ex['opcoes'] ?? null) ? array_values($ex['opcoes']) : [];
            $resp = $ex['resposta_correta'] ?? [];
            $out['resposta_correta'] = is_array($resp) ? array_values($resp) : [];
        } elseif ($tipoExercicio === 'map_drag') {
            $out['coordenada_x'] = isset($ex['coordenada_x']) && is_numeric($ex['coordenada_x']) ? (int) $ex['coordenada_x'] : null;
            $out['coordenada_y'] = isset($ex['coordenada_y']) && is_numeric($ex['coordenada_y']) ? (int) $ex['coordenada_y'] : null;
        } elseif ($tipoExercicio === 'image_multi_points') {
            $out['texto'] = isset($ex['texto']) ? trim((string) $ex['texto']) : null;
            $coords = $ex['coordenada_correta'] ?? null;
            if (is_array($coords)) {
                $out['coordenada_correta'] = ImageMultiRegions::sanitizeForStorage(array_values($coords));
            } else {
                $out['coordenada_correta'] = [];
            }
        } elseif ($tipoExercicio === 'column_matching') {
            $out['coluna_esquerda'] = is_array($ex['coluna_esquerda'] ?? null) ? array_values($ex['coluna_esquerda']) : [];
            $out['coluna_direita'] = is_array($ex['coluna_direita'] ?? null) ? array_values($ex['coluna_direita']) : [];
            $out['relacionamentos'] = is_array($ex['relacionamentos'] ?? null) ? array_values($ex['relacionamentos']) : [];
        } elseif ($tipoExercicio === 'text_input') {
            $out['frase_completa'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
            $out['lacunas'] = is_array($ex['lacunas'] ?? null) ? array_values($ex['lacunas']) : [];
        } elseif ($tipoExercicio === 'fill_blanks') {
            $out['frase_completa'] = isset($ex['frase_completa']) ? trim((string) $ex['frase_completa']) : null;
            $out['lacunas'] = is_array($ex['lacunas'] ?? null) ? array_values($ex['lacunas']) : [];
            $out['palavras_opcoes'] = is_array($ex['palavras_opcoes'] ?? null) ? array_values($ex['palavras_opcoes']) : [];
        }

        return [$out, $erros];
    }

    /**
     * Instruções ao aluno: o wizard envia instrucoes_aluno; a BD/API usam descricao.
     */
    private function resolveExercicioDescricao(array $ex): ?string
    {
        foreach (['descricao', 'instrucoes_aluno', 'descricao_exercicio'] as $key) {
            if (!isset($ex[$key])) {
                continue;
            }
            $texto = trim((string) $ex[$key]);
            if ($texto !== '') {
                return $texto;
            }
        }

        return null;
    }

    /**
     * Preserva opções texto e imagem (tipo_opcao + imagem_url) para a API gravar em exercicios_opcoes.
     *
     * @param array<int, mixed> $opcoesIn
     *
     * @return list<array{letra: string, tipo_opcao: string, texto: string, imagem_url?: string}>
     */
    private function normalizarOpcoesMultipleChoice(array $opcoesIn): array
    {
        $opcoes = [];
        foreach ($opcoesIn as $i => $op) {
            if (!is_array($op)) {
                if (is_string($op) && trim($op) !== '') {
                    $opcoes[] = [
                        'letra' => chr(65 + $i),
                        'tipo_opcao' => 'texto',
                        'texto' => trim($op),
                    ];
                }
                continue;
            }
            $letra = strtoupper(trim((string) ($op['letra'] ?? '')));
            if ($letra === '') {
                $letra = chr(65 + $i);
            }
            $op = $this->coerceOpcaoImagemFields($op);
            $cols = MultipleChoiceOpcoes::columnsForInsert($op);
            if ($cols === null) {
                continue;
            }
            $opcoes[] = array_merge(['letra' => $letra], $cols);
        }

        return $opcoes;
    }

    /**
     * Garante imagem_url/tipo_opcao coerentes (aliases do upload CRM).
     *
     * @param array<string, mixed> $op
     *
     * @return array<string, mixed>
     */
    private function coerceOpcaoImagemFields(array $op): array
    {
        $img = trim((string) ($op['imagem_url'] ?? ''));
        if ($img === '') {
            foreach (['url', 'url_arquivo', 'caminho_arquivo'] as $k) {
                $v = trim((string) ($op[$k] ?? ''));
                if ($v !== '') {
                    $img = $v;
                    $op['imagem_url'] = $v;
                    break;
                }
            }
        }
        if ($img !== '') {
            $op['tipo_opcao'] = 'imagem';
        }

        return $op;
    }

    /**
     * POST /dash/criacao-atividade/api/exercicios-replace/{id}
     * Substitui só os exercícios (sem refazer metadados / passos do assistente).
     * Body: { "exercicios": [ ...payload CRM... ] }
     */
    public function substituirExerciciosAtividade(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        try {
            $uid = (int) ($_SESSION['user']['id'] ?? 0);
            $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '')));
            if ($uid <= 0 || $tipoUsuario !== 'professor') {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Acesso negado.'], 403);
            }

            $atividadeId = isset($args['id']) ? (int) $args['id'] : 0;
            if ($atividadeId <= 0) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'ID inválido.'], 400);
            }

            $owner = $this->db->fetchAssociative(
                'SELECT id, professor_id FROM atividades WHERE id = ?',
                [$atividadeId]
            );
            if (!$owner) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Atividade não encontrada.'], 404);
            }
            if ((int) ($owner['professor_id'] ?? 0) !== $uid) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Sem permissão para alterar esta atividade.'], 403);
            }

            $payload = $request->getParsedBody();
            if (empty($payload)) {
                $raw = (string) $request->getBody();
                $payload = json_decode($raw, true) ?: [];
            }
            if (!is_array($payload)) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Payload inválido.'], 400);
            }

            $exercicios = $payload['exercicios'] ?? null;
            if (!is_array($exercicios)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'exercicios deve ser um array.',
                ], 400);
            }

            $exerciciosNormalizados = [];
            $erros = [];
            foreach (array_values($exercicios) as $idx => $ex) {
                if (!is_array($ex)) {
                    $erros[] = 'exercicios[' . $idx . '] deve ser objeto.';
                    continue;
                }
                [$exNorm, $exErros] = $this->normalizarExercicio($ex, $idx);
                if (!empty($exErros)) {
                    $erros = array_merge($erros, $exErros);
                    continue;
                }
                if (!empty($exNorm)) {
                    $exerciciosNormalizados[] = $exNorm;
                }
            }

            if (!empty($erros)) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Payload de exercícios inválido.',
                    'errors' => $erros,
                ], 400);
            }

            if ($exerciciosNormalizados === []) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'A atividade precisa de pelo menos 1 exercício.',
                ], 400);
            }

            $token = (string) ($_SESSION['token'] ?? '');
            $apiBaseUrl = $this->resolverApiBaseUrl($request);
            if ($apiBaseUrl === null) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Não foi possível resolver a URL base da API.',
                ], 500);
            }

            $senha = (string) (getenv('CRM_ATIVIDADES_SENHA') ?: ($_ENV['CRM_ATIVIDADES_SENHA'] ?? ''));
            $replaceBody = [
                'senha' => $senha,
                'exercicios' => $exerciciosNormalizados,
            ];
            $pathRep = '/crm/atividades/' . $atividadeId . '/exercicios-replace?senha=' . rawurlencode($senha);
            $rRep = $this->postJsonApi($apiBaseUrl, $pathRep, $replaceBody, $token);
            if (!$rRep['ok']) {
                return $this->jsonResponse($response, [
                    'success' => false,
                    'message' => 'Falha ao substituir exercícios da atividade.',
                    'response' => $rRep['data'],
                ], 400);
            }

            $ordemOut = [];
            if (isset($rRep['data']['data']['ordem_exercicios']) && is_array($rRep['data']['data']['ordem_exercicios'])) {
                $ordemOut = $rRep['data']['data']['ordem_exercicios'];
            }

            return $this->jsonResponse($response, [
                'success' => true,
                'message' => 'Exercícios atualizados com sucesso.',
                'data' => [
                    'atividade_id' => $atividadeId,
                    'exercicios_ids' => $ordemOut,
                    'ordem' => $ordemOut,
                    'total' => count($exerciciosNormalizados),
                ],
            ]);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, [
                'success' => false,
                'message' => 'Erro ao substituir exercícios: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($statusCode);
    }
}
