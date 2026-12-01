<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class AprenderController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    private function resolverApiBaseUrl(Request $request): string
    {
        $apiBase = getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '');
        $apiBase = trim((string) $apiBase);
        if ($apiBase !== '') {
            return rtrim($apiBase, '/');
        }
        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
        $authority = $uri->getAuthority();
        if ($authority === '') {
            $authority = $_SERVER['HTTP_HOST'] ?? '';
        }
        return rtrim($scheme . '://' . $authority, '/');
    }

    public function index(Request $request, Response $response): Response
    {
        $html = $this->twig->render('aprender/index.html.twig', [
            'activeMenu' => 'home'
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function atividade(Request $request, Response $response, array $args): Response
    {
        $disciplinaId = isset($args['disciplinaId']) ? (int)$args['disciplinaId'] : null;
        $atividadeId = isset($args['atividadeId']) ? (int)$args['atividadeId'] : null;
        $queryParams = $request->getQueryParams();
        $path = $request->getUri()->getPath();
        $dSeg = $disciplinaId !== null ? preg_quote((string) $disciplinaId, '#') : '';
        $aSeg = $atividadeId !== null ? preg_quote((string) $atividadeId, '#') : '';
        $isPraticarPath = $dSeg !== '' && $aSeg !== ''
            && (bool) preg_match('#/praticar/' . $dSeg . '/' . $aSeg . '(?:/|\?|$)#', $path);
        $isAprenderAtividadePath = $dSeg !== '' && $aSeg !== ''
            && (bool) preg_match('#/aprender/' . $dSeg . '/' . $aSeg . '(?:/|\?|$)#', $path);

        $modoSolicitado = strtolower(trim((string) ($queryParams['modo'] ?? $queryParams['modo_exercicio'] ?? '')));

        /* URL canónica: /dash/praticar/d/a — redireciona ?modo=praticar na rota aprender */
        if ($isAprenderAtividadePath && $modoSolicitado === 'praticar') {
            $redirectParams = $queryParams;
            unset($redirectParams['modo'], $redirectParams['modo_exercicio']);
            $qs = http_build_query($redirectParams);
            $target = '/dash/praticar/' . $disciplinaId . '/' . $atividadeId . ($qs !== '' ? '?' . $qs : '');
            return $response->withHeader('Location', $target)->withStatus(302);
        }

        if ($isPraticarPath) {
            $modoExercicio = 'praticar';
        } else {
            $modoExercicio = in_array($modoSolicitado, ['aprender', 'praticar'], true) ? $modoSolicitado : 'aprender';
        }

        // Gating server-side (Jun 2026): rejeita o pedido se o modo não está
        // disponível na atividade ou se o aluno tenta o Praticar sem ter
        // concluído o Aprender. Garante que o cadeado/visual do frontend não
        // pode ser contornado por URL directo, Ctrl+Click ou DevTools.
        // Quando bloqueia, redireciona para a página de detalhes com
        // `?bloqueado=1&motivo=...` para a UI mostrar um toast amigável.
        if ($disciplinaId !== null && $atividadeId !== null && $disciplinaId > 0 && $atividadeId > 0) {
            $bloqueioRedirect = $this->validarGatingModo($disciplinaId, $atividadeId, $modoExercicio);
            if ($bloqueioRedirect !== null) {
                return $response->withHeader('Location', $bloqueioRedirect)->withStatus(302);
            }
        }

        $exerciciosData = null;
        
        // Buscar dados da API
        if ($disciplinaId !== null && $atividadeId !== null) {
            $exerciciosData = $this->buscarExerciciosDaAPI($request, $disciplinaId, $atividadeId, $modoExercicio);
            $exerciciosData = $this->enriquecerCoordenadaCorretaImageMultiPoints($request, $exerciciosData);
        }
        
        // Se não encontrou exercícios específicos, usar dados padrão
        if (!$exerciciosData) {
            $exerciciosData = [
                'titulo' => $modoExercicio === 'praticar' ? 'Exercícios de Prática' : 'Exercícios de Aprendizagem',
                'disciplinaId' => $disciplinaId,
                'atividadeId' => $atividadeId,
                'exercicios' => []
            ];
        }
        
        $html = $this->twig->render('aprender/index.html.twig', [
            'activeMenu' => 'home',
            'exercicios' => $exerciciosData,
            'disciplinaId' => $disciplinaId,
            'atividadeId' => $atividadeId,
            'modoExercicio' => $modoExercicio
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Aplica o gating server-side de Aprender/Praticar. Devolve a URL de redirect
     * (string) quando o pedido deve ser bloqueado, ou `null` quando o utilizador
     * pode prosseguir. Tolerante a ambientes legados / falhas de BD: em caso de
     * erro deixa passar (a defesa em profundidade na API trata o resto).
     *
     * Regras (mesma regra para todos os perfis, incluindo professores):
     *  - Modo `aprender` mas `atividade.modo_aprender != 1`  → `motivo=modo_indisponivel`.
     *  - Modo `praticar` mas `atividade.modo_praticar != 1`  → `motivo=modo_indisponivel`.
     */
    private function validarGatingModo(int $disciplinaId, int $atividadeId, string $modoExercicio): ?string
    {
        if (!in_array($modoExercicio, ['aprender', 'praticar'], true)) {
            return null;
        }

        try {
            $conn = \MiniPassageiros\Api\Config\Database::getConnection();
        } catch (\Throwable $e) {
            return null;
        }

        try {
            $atividade = $conn->fetchAssociative(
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

        $redirectBase = '/dash/atividades/detalhes/' . $disciplinaId . '/' . $atividadeId;
        $build = static function (string $motivo) use ($redirectBase, $modoExercicio): string {
            $qs = http_build_query([
                'bloqueado' => 1,
                'motivo' => $motivo,
                'modo' => $modoExercicio,
            ]);
            return $redirectBase . '?' . $qs;
        };

        if ($modoExercicio === 'aprender' && !$modoApr) {
            return $build('modo_indisponivel');
        }
        if ($modoExercicio === 'praticar' && !$modoPra) {
            return $build('modo_indisponivel');
        }

        return null;
    }

    /**
     * Verifica se a atividade tem pelo menos um exercício no modo `aprender`.
     * Espelha a regra do `AtividadesDetalhesController::filtrarExerciciosPorModo`:
     *  - exercício com `modo_exercicio = 'aprender'`, OU
     *  - exercício sem modo definido cujo `tipo` é `introducao` ou `video`
     *    (default histórico: estes tipos pertencem ao Aprender).
     *
     * Tolerante a falhas de BD: em caso de erro devolve `true` (assume que tem)
     * para não fechar a porta sem certeza.
     */
    private function aprenderTemExercicios(\Doctrine\DBAL\Connection $conn, int $atividadeId): bool
    {
        if ($atividadeId <= 0) {
            return true;
        }
        try {
            $existe = $conn->fetchOne(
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
     * POST: recebe respostas do frontend e reencaminha para a API (grava em exercicios_respostas).
     */
    public function salvarRespostasExercicios(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autenticado']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        $data = $request->getParsedBody();
        if (!is_array($data)) {
            $raw = (string) $request->getBody();
            $data = json_decode($raw, true) ?? [];
        }
        if (empty($data) || !isset($data['respostas'])) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Body deve conter disciplina_id, atividade_id e respostas']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $payload = [
            'disciplina_id' => (int)($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0),
            'atividade_id' => (int)($data['atividade_id'] ?? $data['atividadeId'] ?? 0),
            'respostas' => $data['respostas'],
        ];

        // Propaga o modo (`aprender` | `praticar`) quando o frontend o envia,
        // para a API gravar progresso permanente em `usuarios_atividades_progresso`.
        $modoBruto = strtolower(trim((string)($data['modo'] ?? $data['modo_exercicio'] ?? '')));
        if (in_array($modoBruto, ['aprender', 'praticar'], true)) {
            $payload['modo'] = $modoBruto;
        }

        $apiBase = $this->resolverApiBaseUrl($request);
        $apiUrl = $apiBase . '/api/v1/exercicios/respostas';

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $_SESSION['token'],
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($curl);
        curl_close($curl);

        if ($curlErr) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao ligar à API: ' . $curlErr,
                'api_url' => $apiUrl,
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(502);
        }

        $response->getBody()->write($apiResponse ?: json_encode(['success' => false, 'message' => 'Resposta vazia da API']));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($httpCode >= 400 ? $httpCode : 200);
    }

    /**
     * POST: marca o modo Aprender como concluído sem submissão de respostas.
     * Usado pelas atividades de "Aprender" só com conteúdo (introdução/vídeo),
     * disparado automaticamente pelo frontend ao carregar a última página.
     *
     * Body esperado: { disciplina_id, atividade_id }
     */
    public function marcarAprenderConcluido(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            $response->getBody()->write(json_encode(['success' => false, 'message' => 'Não autenticado']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(401);
        }

        // Defesa em profundidade: bloqueamos imediatamente no proxy quando o utilizador
        // não é aluno (a API faz o mesmo check, mas isto evita curl desnecessário).
        $tipoUsuarioSes = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: ''));
        if ($tipoUsuarioSes !== 'aluno') {
            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Conclusão ignorada (apenas alunos)',
                'persistido' => false,
            ]));
            return $response->withHeader('Content-Type', 'application/json');
        }

        $data = $request->getParsedBody();
        if (!is_array($data)) {
            $raw = (string) $request->getBody();
            $data = json_decode($raw, true) ?? [];
        }

        $disciplinaId = (int) ($data['disciplina_id'] ?? $data['disciplinaId'] ?? 0);
        $atividadeId = (int) ($data['atividade_id'] ?? $data['atividadeId'] ?? 0);

        if ($disciplinaId <= 0 || $atividadeId <= 0) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'disciplina_id e atividade_id são obrigatórios',
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        $payload = [
            'disciplina_id' => $disciplinaId,
            'atividade_id' => $atividadeId,
        ];

        $apiBase = $this->resolverApiBaseUrl($request);
        $apiUrl = $apiBase . '/api/v1/atividades/aprender/concluir';

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $_SESSION['token'],
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($curl);
        curl_close($curl);

        if ($curlErr) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao ligar à API: ' . $curlErr,
                'api_url' => $apiUrl,
            ]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(502);
        }

        $response->getBody()->write($apiResponse ?: json_encode(['success' => false, 'message' => 'Resposta vazia da API']));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($httpCode >= 400 ? $httpCode : 200);
    }

    /**
     * Busca exercícios da API e transforma no formato esperado pelo template.
     * 1) Tenta POST /exercicios/por-ordem (ordem_exercicios).
     * 2) Se 404 ou lista vazia, usa GET /atividades/:disciplina_id/:atividade_id/exercicios (atividades_exercicios).
     */
    private function buscarExerciciosDaAPI(Request $request, int $disciplinaId, int $atividadeId, ?string $modoExercicio = null): ?array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão para buscar exercícios');
            return null;
        }

        $token = $_SESSION['token'];
        $apiBase = $this->resolverApiBaseUrl($request);

        // 1) Tentar POST /exercicios/por-ordem (depende de ordem_exercicios)
        $porOrdem = $this->chamarAPIExerciciosPorOrdem($apiBase, $token, $disciplinaId, $atividadeId, $modoExercicio);
        if ($porOrdem !== null) {
            $data = $porOrdem['data'] ?? [];
            $exercicios = $data['exercicios'] ?? [];
            if (!empty($exercicios)) {
                return $this->transformarDadosAPI($data);
            }
        }

        // 2) Fallback: GET /atividades/:disciplina_id/:atividade_id/exercicios (usa atividades_exercicios por ordem ASC)
        $porAtividade = $this->chamarAPIGetExerciciosAtividade($apiBase, $token, $disciplinaId, $atividadeId, $modoExercicio);
        if ($porAtividade !== null) {
            $data = $porAtividade['data'] ?? [];
            $exercicios = $data['exercicios'] ?? [];
            if (!empty($exercicios)) {
                $dataNormalizada = [
                    'exercicios' => $exercicios,
                    'ordem' => null,
                    'disciplina_id' => $data['disciplinaId'] ?? $disciplinaId,
                    'atividade_id' => $data['atividadeId'] ?? $atividadeId,
                ];
                if (!empty($data['titulo'])) {
                    $dataNormalizada['titulo_atividade'] = $data['titulo'];
                }
                return $this->transformarDadosAPI($dataNormalizada);
            }
        }

        return null;
    }

    /**
     * POST /api/v1/exercicios/por-ordem — retorna null em erro ou 404.
     */
    private function chamarAPIExerciciosPorOrdem(string $apiBase, string $token, int $disciplinaId, int $atividadeId, ?string $modoExercicio = null): ?array
    {
        $apiUrl = $apiBase . '/api/v1/exercicios/por-ordem';
        $payload = [
            'disciplina_id' => $disciplinaId,
            'atividade_id' => $atividadeId,
        ];
        if (in_array($modoExercicio, ['aprender', 'praticar'], true)) {
            $payload['modo_exercicio'] = $modoExercicio;
        }
        $postData = json_encode($payload);

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_POSTFIELDS => $postData,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ],
        ]);

        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError) {
            error_log('Erro ao conectar com a API de exercícios (por-ordem): ' . $curlError);
            return null;
        }

        $apiData = json_decode($apiResponse, true);
        if ($httpCode !== 200 || !isset($apiData['success']) || !$apiData['success']) {
            return null;
        }

        return $apiData;
    }

    /**
     * GET /api/v1/atividades/:disciplina_id/:atividade_id/exercicios — retorna null em erro.
     */
    private function chamarAPIGetExerciciosAtividade(string $apiBase, string $token, int $disciplinaId, int $atividadeId, ?string $modoExercicio = null): ?array
    {
        $apiUrl = $apiBase . '/api/v1/atividades/' . $disciplinaId . '/' . $atividadeId . '/exercicios';
        if (in_array($modoExercicio, ['aprender', 'praticar'], true)) {
            $apiUrl .= '?modo_exercicio=' . rawurlencode($modoExercicio);
        }

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
            ],
        ]);

        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError) {
            error_log('Erro ao conectar com a API de exercícios (atividades): ' . $curlError);
            return null;
        }

        $apiData = json_decode($apiResponse, true);
        if ($httpCode !== 200 || !isset($apiData['success']) || !$apiData['success']) {
            return null;
        }

        return $apiData;
    }

    /**
     * Transforma os dados da API para o formato esperado pelo template.
     * A ordem de exibição é SEMPRE a do array 'ordem' (IDs), nunca a ordem de 'exercicios'.
     */
    private function transformarDadosAPI(array $apiData): array
    {
        $exerciciosDaApi = $apiData['exercicios'] ?? [];
        $ordemIds = $apiData['ordem'] ?? null;

        // Normalizar 'ordem': pode vir como array ou como string JSON
        if (is_string($ordemIds)) {
            $decoded = json_decode($ordemIds, true);
            $ordemIds = is_array($decoded) ? array_values(array_map('intval', $decoded)) : null;
        } elseif (is_array($ordemIds)) {
            $ordemIds = array_values(array_map('intval', $ordemIds));
        }

        // Mapa id -> exercício (a ordem de $exerciciosDaApi é ignorada)
        $porId = [];
        foreach ($exerciciosDaApi as $ex) {
            $id = isset($ex['id']) ? (int) $ex['id'] : null;
            if ($id !== null) {
                $porId[$id] = $ex;
            }
        }

        // Sequência final: SEMPRE por ordem[] quando existir; senão usa a ordem que veio da API
        $exerciciosRaw = [];
        if (!empty($ordemIds)) {
            foreach ($ordemIds as $id) {
                $id = (int) $id;
                if (isset($porId[$id])) {
                    $exerciciosRaw[] = $porId[$id];
                }
            }
        } else {
            $exerciciosRaw = array_values($exerciciosDaApi);
        }

        $exercicios = [];
        $page = 1;

        foreach ($exerciciosRaw as $exercicio) {
            $exercicio = self::mergeCoordenadaCorretaAliasesIntoExercicio($exercicio);
            // Normalizar tipo_exercicio para minúsculas (introducao, video, multiple_choice, etc.)
            $tipoExercicio = isset($exercicio['tipo_exercicio']) ? strtolower(trim((string) $exercicio['tipo_exercicio'])) : '';
            if ($tipoExercicio === '' && isset($exercicio['tipo'])) {
                $tipoExercicio = strtolower(trim((string) $exercicio['tipo']));
            }
            if ($tipoExercicio === '') {
                $tipoExercicio = 'exercicio';
            }
            // conta_para_nota: exercicios_geral usa tipo='exercicio'|'complementar'; atividades_exercicios usa tipo=tipo do exercício
            $tipoRegistro = isset($exercicio['tipo']) ? strtolower(trim((string) $exercicio['tipo'])) : '';
            if ($tipoRegistro === 'exercicio' || $tipoRegistro === 'complementar') {
                $contaParaNota = ($tipoRegistro === 'exercicio');
            } else {
                // Fonte atividades_exercicios: conta para nota tudo exceto introdução e vídeo
                $contaParaNota = !in_array($tipoRegistro, ['introducao', 'video'], true);
            }

            $exercicioTransformado = [
                'id' => isset($exercicio['id']) ? (int) $exercicio['id'] : null,
                'page' => $page,
                'tipo' => $tipoExercicio,
                'conta_para_nota' => $contaParaNota,
            ];
            
            $page++; // Incrementa sequencialmente baseado na ordem da API

            // Copia campos comuns (compatível com payload legado e novo)
            $tituloExercicio = isset($exercicio['titulo_exercicio']) ? trim((string) $exercicio['titulo_exercicio']) : '';
            if ($tituloExercicio === '' && isset($exercicio['titulo'])) {
                $tituloExercicio = trim((string) $exercicio['titulo']);
            }
            if ($tituloExercicio !== '') {
                $exercicioTransformado['titulo'] = $tituloExercicio;
            }

            $descricaoExercicio = isset($exercicio['descricao']) ? trim((string) $exercicio['descricao']) : '';
            if ($descricaoExercicio === '' && isset($exercicio['descricao_exercicio'])) {
                $descricaoExercicio = trim((string) $exercicio['descricao_exercicio']);
            }
            if ($descricaoExercicio !== '') {
                $exercicioTransformado['descricao'] = $descricaoExercicio;
            }

            if (isset($exercicio['texto'])) {
                $exercicioTransformado['texto'] = $exercicio['texto'];
            }

            // Imagem opcional por exercício (atividades_exercicios.imagem_url)
            $imgUrl = isset($exercicio['imagem_url']) ? trim((string) $exercicio['imagem_url']) : '';
            if ($imgUrl !== '') {
                $exercicioTransformado['imagem_url'] = $imgUrl;
            }
            $imgFonte = isset($exercicio['imagem_fonte']) ? trim((string) $exercicio['imagem_fonte']) : '';
            if ($imgFonte !== '') {
                $exercicioTransformado['imagem_fonte'] = $imgFonte;
            }
            $imgLegenda = isset($exercicio['imagem_legenda']) ? trim((string) $exercicio['imagem_legenda']) : '';
            if ($imgLegenda !== '') {
                $exercicioTransformado['imagem_legenda'] = $imgLegenda;
            }

            $video = isset($exercicio['video']) ? trim((string) $exercicio['video']) : '';
            if ($video === '' && isset($exercicio['video_url'])) {
                $video = trim((string) $exercicio['video_url']);
            }
            if ($video !== '') {
                $exercicioTransformado['video'] = $video;
            }

            // Transforma campos específicos por tipo de exercício (usa tipo já normalizado em minúsculas)
            switch ($tipoExercicio) {
                case 'introducao':
                    // Apenas texto, já copiado acima
                    break;

                case 'video':
                    // Apenas título e descrição, já copiados acima
                    break;

                case 'multiple_selection':
                case 'multiple_choice':
                    if (!isset($exercicio['resposta_correta']) && isset($exercicio['respostas_corretas'])) {
                        $exercicio['resposta_correta'] = $exercicio['respostas_corretas'];
                    }
                    if (isset($exercicio['opcoes'])) {
                        $exercicioTransformado['opcoes'] = $exercicio['opcoes'];
                    }
                    // Mantém suporte a uma ou múltiplas alternativas corretas (ex.: ["A","C"]).
                    if (isset($exercicio['resposta_correta']) && is_array($exercicio['resposta_correta'])) {
                        $exercicioTransformado['resposta_correta'] = array_values(array_filter(array_map(
                            static fn($v) => strtoupper(trim((string) $v)),
                            $exercicio['resposta_correta']
                        ), static fn($v) => $v !== ''));
                    } elseif (isset($exercicio['resposta_correta'])) {
                        $raw = $exercicio['resposta_correta'];
                        if (is_string($raw)) {
                            $decoded = json_decode($raw, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                                $exercicioTransformado['resposta_correta'] = array_values(array_filter(array_map(
                                    static fn($v) => strtoupper(trim((string) $v)),
                                    $decoded
                                ), static fn($v) => $v !== ''));
                            } else {
                                $parts = array_values(array_filter(array_map(
                                    static fn($v) => strtoupper(trim((string) $v)),
                                    explode(',', $raw)
                                ), static fn($v) => $v !== ''));
                                $exercicioTransformado['resposta_correta'] = count($parts) > 1 ? $parts : ($parts[0] ?? null);
                            }
                        } else {
                            $exercicioTransformado['resposta_correta'] = $raw;
                        }
                    }
                    if ($tipoExercicio === 'multiple_selection' && is_array($exercicioTransformado['resposta_correta'])) {
                        $exercicioTransformado['respostas_corretas'] = $exercicioTransformado['resposta_correta'];
                    }
                    break;

                case 'true_false':
                    // Transforma resposta_booleana para resposta_correta
                    if (isset($exercicio['resposta_booleana'])) {
                        $exercicioTransformado['resposta_correta'] = (bool)$exercicio['resposta_booleana'];
                    }
                    break;

                case 'drag_order':
                    if (isset($exercicio['opcoes'])) {
                        $exercicioTransformado['opcoes'] = $exercicio['opcoes'];
                    }
                    // Transforma resposta_correta para ordem_correta
                    if (isset($exercicio['resposta_correta']) && is_array($exercicio['resposta_correta'])) {
                        $exercicioTransformado['ordem_correta'] = $exercicio['resposta_correta'];
                        $exercicioTransformado['resposta_correta'] = 'ordered';
                    }
                    break;

                case 'map_drag':
                    // Transforma coordenada_x e coordenada_y para coordenada_correta
                    if (isset($exercicio['coordenada_x']) && isset($exercicio['coordenada_y'])) {
                        $exercicioTransformado['coordenada_correta'] = [
                            'x' => (int)$exercicio['coordenada_x'],
                            'y' => (int)$exercicio['coordenada_y']
                        ];
                        $exercicioTransformado['resposta_correta'] = 'answered';
                    }
                    break;

                case 'image_multi_points':
                    if (isset($exercicio['texto'])) {
                        $exercicioTransformado['texto'] = (string) $exercicio['texto'];
                    }
                    self::loadCoordenadaCorretaHelpersFromApiTree();
                    $listaImg = \MiniPassageiros\Api\Service\ImageMultiRegions::coordenadaCorretaListForClient(
                        $exercicio['coordenada_correta'] ?? null
                    );
                    if ($listaImg !== []) {
                        $exercicioTransformado['coordenada_correta'] = $listaImg;
                    } elseif (self::coordenadaCorretaRawHasValue($exercicio['coordenada_correta'] ?? null)) {
                        $rawC = $exercicio['coordenada_correta'];
                        if (is_string($rawC)) {
                            $dec = json_decode($rawC, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($dec)) {
                                $exercicioTransformado['coordenada_correta'] = $dec;
                            }
                        } elseif (is_array($rawC)) {
                            $exercicioTransformado['coordenada_correta'] = $rawC;
                        }
                    }
                    break;

                case 'column_matching':
                    $colEsq = isset($exercicio['coluna_esquerda']) && is_array($exercicio['coluna_esquerda'])
                        ? $exercicio['coluna_esquerda']
                        : [];
                    $colDir = isset($exercicio['coluna_direita']) && is_array($exercicio['coluna_direita'])
                        ? $exercicio['coluna_direita']
                        : [];
                    if ($colEsq !== [] || $colDir !== []) {
                        [$colEsqEmb, $colDirEmb] = self::embaralharColunasCorrelacionar($colEsq, $colDir);
                        if ($colEsqEmb !== []) {
                            $exercicioTransformado['coluna_esquerda'] = $colEsqEmb;
                        }
                        if ($colDirEmb !== []) {
                            $exercicioTransformado['coluna_direita'] = $colDirEmb;
                        }
                    }
                    // Transforma relacionamentos para relacionamentos_corretos
                    if (isset($exercicio['relacionamentos'])) {
                        $exercicioTransformado['relacionamentos_corretos'] = $exercicio['relacionamentos'];
                    }
                    break;

                case 'text_input':
                    $fraseTi = '';
                    if (isset($exercicio['frase_completa'])) {
                        $fraseTi = trim((string) $exercicio['frase_completa']);
                    }
                    if ($fraseTi === '' && isset($exercicio['frase'])) {
                        $fraseTi = trim((string) $exercicio['frase']);
                    }
                    if ($fraseTi !== '') {
                        $exercicioTransformado['frase'] = $fraseTi;
                    }

                    $lacunasTi = null;
                    if (isset($exercicio['lacunas']) && is_array($exercicio['lacunas']) && $exercicio['lacunas'] !== []) {
                        $lacunasTi = array_values($exercicio['lacunas']);
                    } elseif (!empty($exercicio['lacunas_json'])) {
                        $lj = $exercicio['lacunas_json'];
                        if (is_string($lj)) {
                            $dec = json_decode($lj, true);
                            if (json_last_error() === JSON_ERROR_NONE && is_array($dec) && $dec !== []) {
                                $lacunasTi = array_values($dec);
                            }
                        } elseif (is_array($lj) && $lj !== []) {
                            $lacunasTi = array_values($lj);
                        }
                    }
                    if ($lacunasTi === null && $fraseTi !== '') {
                        $built = self::buildTextInputLacunasFromFrase($fraseTi);
                        if ($built !== []) {
                            $lacunasTi = $built;
                        }
                    }
                    if ($lacunasTi !== null && $lacunasTi !== []) {
                        $exercicioTransformado['lacunas'] = $lacunasTi;
                    }
                    break;

                case 'fill_blanks':
                    if (isset($exercicio['frase_completa'])) {
                        $exercicioTransformado['frase'] = $exercicio['frase_completa'];
                    }
                    if (isset($exercicio['palavras_opcoes'])) {
                        $exercicioTransformado['palavras_opcoes'] = $exercicio['palavras_opcoes'];
                    }
                    if (isset($exercicio['lacunas'])) {
                        $exercicioTransformado['lacunas'] = $exercicio['lacunas'];
                    }
                    break;
            }

            $exercicios[] = $exercicioTransformado;
        }

        // Título da atividade: vindo da API (por-ordem inclui titulo; GET pode enviar titulo_atividade no payload).
        $titulo = 'Exercícios de Aprendizagem';
        foreach ([
            $apiData['titulo_atividade'] ?? null,
            $apiData['titulo'] ?? null,
        ] as $candidato) {
            if (!is_string($candidato)) {
                continue;
            }
            $c = trim($candidato);
            if ($c !== '') {
                $titulo = $c;
                break;
            }
        }
        if (($titulo === 'Exercícios de Aprendizagem' || $titulo === '') && !empty($exerciciosRaw[0]['titulo_atividade'])) {
            $t = trim((string) $exerciciosRaw[0]['titulo_atividade']);
            if ($t !== '') {
                $titulo = $t;
            }
        }

        // Retorna no formato esperado pelo template (array_values garante índices 0,1,2... para o Twig)
        return [
            'titulo' => $titulo,
            'disciplinaId' => $apiData['disciplina_id'] ?? 0,
            'atividadeId' => $apiData['atividade_id'] ?? 0,
            'usar_tempo_limite' => isset($apiData['usar_tempo_limite']) && (int) $apiData['usar_tempo_limite'] === 1 ? 1 : 0,
            'tempo_limite_minutos' => (isset($apiData['tempo_limite_minutos']) && is_numeric($apiData['tempo_limite_minutos']) && (int) $apiData['tempo_limite_minutos'] > 0)
                ? (int) $apiData['tempo_limite_minutos']
                : null,
            'exercicios' => array_values($exercicios)
        ];
    }

    public function revisao(Request $request, Response $response, array $args): Response
    {
        $disciplinaId = isset($args['disciplinaId']) ? (int)$args['disciplinaId'] : null;
        $atividadeId = isset($args['atividadeId']) ? (int)$args['atividadeId'] : null;
        
        $exerciciosData = null;
        
        // Buscar dados da API — respeita o modo do fluxo (Aprender vs Praticar) via ?ret_modo=
        $queryParams = $request->getQueryParams();
        $modoRevisao = strtolower(trim((string) ($queryParams['ret_modo'] ?? $queryParams['modo'] ?? '')));
        if (!in_array($modoRevisao, ['aprender', 'praticar'], true)) {
            $modoRevisao = 'aprender';
        }
        if ($disciplinaId !== null && $atividadeId !== null) {
            $exerciciosData = $this->buscarExerciciosDaAPI($request, $disciplinaId, $atividadeId, $modoRevisao);
            if ($exerciciosData === null || empty($exerciciosData['exercicios'])) {
                $modoFallback = $modoRevisao === 'aprender' ? 'praticar' : 'aprender';
                $exerciciosData = $this->buscarExerciciosDaAPI($request, $disciplinaId, $atividadeId, $modoFallback);
            }
        }
        
        // Se não encontrou exercícios específicos, usar dados padrão
        if (!$exerciciosData) {
            $exerciciosData = [
                'titulo' => 'Exercícios de Aprendizagem',
                'disciplinaId' => $disciplinaId,
                'atividadeId' => $atividadeId,
                'exercicios' => []
            ];
        }

        // Normaliza tipo (API/BD podem enviar casing diferente; o Twig compara com snake_case minúsculo)
        if (!empty($exerciciosData['exercicios']) && is_array($exerciciosData['exercicios'])) {
            $exerciciosData['exercicios'] = array_values(array_map(static function (array $e): array {
                if (isset($e['tipo'])) {
                    $e['tipo'] = strtolower(trim((string) $e['tipo']));
                }
                if (isset($e['tipo_exercicio'])) {
                    $e['tipo_exercicio'] = strtolower(trim((string) $e['tipo_exercicio']));
                }
                return $e;
            }, $exerciciosData['exercicios']));
        }

        $exerciciosData = $this->enriquecerCoordenadaCorretaImageMultiPoints($request, $exerciciosData);

        // Exercícios para revisão: mesma ordem que index, excluindo introdução e vídeo
        $exerciciosRevisao = array_values(array_filter(
            $exerciciosData['exercicios'] ?? [],
            fn(array $e): bool => !in_array($e['tipo'] ?? '', ['introducao', 'video'], true)
        ));
        $respostasSalvas = [];
        if ($disciplinaId !== null && $atividadeId !== null) {
            $respostasSalvas = $this->chamarAPIGetRespostasAtividade($request, $disciplinaId, $atividadeId);
        }

        $html = $this->twig->render('aprender/revisao.html.twig', [
            'activeMenu' => 'home',
            'exercicios' => $exerciciosData,
            'exerciciosRevisao' => $exerciciosRevisao,
            'disciplinaId' => $disciplinaId,
            'atividadeId' => $atividadeId,
            'respostasSalvas' => $respostasSalvas
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    private static function isCmItemImagem(array $item): bool
    {
        $img = trim((string) ($item['imagem_url'] ?? ''));
        if ($img === '') {
            return false;
        }
        $tipo = strtolower(trim((string) ($item['tipo_opcao'] ?? 'texto')));

        return $tipo !== 'texto';
    }

    /**
     * @param list<array<string, mixed>> $lista
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function separarCmColunaPorTipo(array $lista): array
    {
        $texto = [];
        $imagem = [];
        foreach (array_values($lista) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (self::isCmItemImagem($item)) {
                $imagem[] = $item;
            } else {
                $texto[] = $item;
            }
        }

        return [$texto, $imagem];
    }

    /**
     * Embaralha por tipo: texto frente a texto, imagem frente a imagem (índice da linha).
     * Os pares corretos mantêm-se por id.
     *
     * @param list<array<string, mixed>> $esquerda
     * @param list<array<string, mixed>> $direita
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private static function embaralharColunasCorrelacionar(array $esquerda, array $direita): array
    {
        [$leftText, $leftImg] = self::separarCmColunaPorTipo($esquerda);
        [$rightText, $rightImg] = self::separarCmColunaPorTipo($direita);

        $leftText = self::embaralharListaExercicio($leftText);
        $rightText = self::embaralharListaExercicio($rightText);
        $leftImg = self::embaralharListaExercicio($leftImg);
        $rightImg = self::embaralharListaExercicio($rightImg);

        return [
            array_merge($leftImg, $leftText),
            array_merge($rightImg, $rightText),
        ];
    }

    /**
     * Embaralha uma lista (Fisher-Yates).
     *
     * @param list<array<string, mixed>> $lista
     * @return list<array<string, mixed>>
     */
    private static function embaralharListaExercicio(array $lista): array
    {
        $out = array_values($lista);
        $n = count($out);
        if ($n <= 1) {
            return $out;
        }
        for ($i = $n - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            $tmp = $out[$i];
            $out[$i] = $out[$j];
            $out[$j] = $tmp;
        }

        return $out;
    }

    /**
     * Lacunas para text_input quando só existe a frase com "______" (formato do CRM).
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

    /**
     * GET /api/v1/exercicios/respostas/{disciplina_id}/{atividade_id}
     * via backend (sessão), para a revisão ter respostas por exercício sem depender de cache do browser.
     *
     * @return array<int, array<string, mixed>>
     */
    private function chamarAPIGetRespostasAtividade(Request $request, int $disciplinaId, int $atividadeId): array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $token = (string) $_SESSION['token'];
        $apiBase = $this->resolverApiBaseUrl($request);
        $apiUrl = rtrim($apiBase, '/') . '/api/v1/exercicios/respostas/' . $disciplinaId . '/' . $atividadeId;

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => '',
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($curlError || $httpCode !== 200 || !$apiResponse) {
            return [];
        }
        $apiData = json_decode($apiResponse, true);
        if (!is_array($apiData) || !($apiData['success'] ?? false)) {
            return [];
        }
        $rows = $apiData['data']['respostas'] ?? [];
        return is_array($rows) ? $rows : [];
    }

    private static function coordenadaCorretaRawHasValue(mixed $v): bool
    {
        if ($v === null) {
            return false;
        }
        if (is_string($v)) {
            $t = trim($v);

            return $t !== '' && strtolower($t) !== 'null';
        }
        if (is_array($v)) {
            return $v !== [];
        }

        return true;
    }

    /**
     * @param array<string, mixed> $exercicio
     * @return array<string, mixed>
     */
    private static function mergeCoordenadaCorretaAliasesIntoExercicio(array $exercicio): array
    {
        if (self::coordenadaCorretaRawHasValue($exercicio['coordenada_correta'] ?? null)) {
            return $exercicio;
        }
        foreach (
            [
                'coordenadas_corretas',
                'coordenadas_carretas',
                'cordenadas_corretas',
                'cordenadas_carretas',
                'cordenada_correta',
                'cordenas_corretas',
                'coordenada_corretas',
            ] as $k
        ) {
            if (!array_key_exists($k, $exercicio)) {
                continue;
            }
            if (self::coordenadaCorretaRawHasValue($exercicio[$k])) {
                $exercicio['coordenada_correta'] = $exercicio[$k];
                break;
            }
        }

        return $exercicio;
    }

    /**
     * Classes de normalização ficam em /api/src; o dash usa autoload só de /src, por isso carregamos explicitamente.
     */
    private static function loadCoordenadaCorretaHelpersFromApiTree(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $base = dirname(__DIR__);
        require_once $base . '/api/src/Util/CoordenadaCorretaMerge.php';
        require_once $base . '/api/src/Service/ImageMultiRegions.php';
        $loaded = true;
    }

    /**
     * @param list<int> $ids
     * @return array<string, list<array<string, mixed>>>
     */
    private function fetchCoordenadaCorretaListagemPorIdsViaDatabase(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        self::loadCoordenadaCorretaHelpersFromApiTree();
        $conn = \MiniPassageiros\Api\Config\Database::getConnection();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = 'SELECT * FROM atividades_exercicios WHERE id IN (' . $placeholders . ')';
        $rows = $conn->fetchAllAssociative($sql, $ids);
        $porId = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = \MiniPassageiros\Api\Util\CoordenadaCorretaMerge::mergeIntoCoordenadaCorreta($row);
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $rawCoord = $row['coordenada_correta'] ?? null;
            $lista = \MiniPassageiros\Api\Service\ImageMultiRegions::coordenadaCorretaListForClient($rawCoord);
            $porId[(string) $id] = $lista;
        }

        return $porId;
    }

    /**
     * @param list<int> $ids
     * @return array<string, list<array<string, mixed>>>|null
     */
    private function fetchCoordenadaCorretaListagemPorIdsViaApiCurl(Request $request, array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['token'])) {
            return null;
        }
        $apiBase = $this->resolverApiBaseUrl($request);
        $apiUrl = rtrim($apiBase, '/') . '/api/v1/exercicios/coordenadas-corretas-por-ids';
        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['ids' => $ids]),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $_SESSION['token'],
            ],
            CURLOPT_TIMEOUT => 25,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if ($httpCode !== 200 || !$apiResponse) {
            return null;
        }
        $apiData = json_decode($apiResponse, true);
        if (!is_array($apiData) || empty($apiData['success'])) {
            return null;
        }
        $porId = $apiData['data']['por_id'] ?? null;

        return is_array($porId) ? $porId : null;
    }

    /**
     * @param array<string, mixed>|null $exerciciosData
     * @return array<string, mixed>|null
     */
    private function enriquecerCoordenadaCorretaImageMultiPoints(Request $request, ?array $exerciciosData): ?array
    {
        if ($exerciciosData === null || empty($exerciciosData['exercicios']) || !is_array($exerciciosData['exercicios'])) {
            return $exerciciosData;
        }
        $ids = [];
        foreach ($exerciciosData['exercicios'] as $ex) {
            if (!is_array($ex)) {
                continue;
            }
            if (!self::imageMultiPrecisaCoordenadaDaBd($ex)) {
                continue;
            }
            $id = isset($ex['id']) ? (int) $ex['id'] : 0;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return $exerciciosData;
        }

        $porId = [];
        try {
            $porId = $this->fetchCoordenadaCorretaListagemPorIdsViaDatabase($ids);
        } catch (\Throwable $e) {
            $porId = [];
        }
        $missing = false;
        foreach ($ids as $id) {
            $k = (string) $id;
            if (!isset($porId[$k]) || !is_array($porId[$k]) || $porId[$k] === []) {
                $missing = true;
                break;
            }
        }
        if ($missing) {
            $viaApi = $this->fetchCoordenadaCorretaListagemPorIdsViaApiCurl($request, $ids);
            if (is_array($viaApi) && $viaApi !== []) {
                foreach ($viaApi as $k => $lista) {
                    if (is_array($lista) && $lista !== []) {
                        $porId[(string) $k] = $lista;
                    }
                }
            }
        }

        if ($porId === []) {
            return $exerciciosData;
        }
        foreach ($exerciciosData['exercicios'] as $i => $ex) {
            if (!is_array($ex)) {
                continue;
            }
            if (!self::imageMultiPrecisaCoordenadaDaBd($ex)) {
                continue;
            }
            $idStr = (string) (int) ($ex['id'] ?? 0);
            if ($idStr === '0') {
                continue;
            }
            $lista = $porId[$idStr] ?? null;
            if (!is_array($lista) || $lista === []) {
                continue;
            }
            $exerciciosData['exercicios'][$i]['coordenada_correta'] = $lista;
            unset($exerciciosData['exercicios'][$i]['resposta_correta']);
        }

        return $exerciciosData;
    }

    /**
     * @param array<string, mixed> $ex
     */
    private static function imageMultiPrecisaCoordenadaDaBd(array $ex): bool
    {
        $tipo = strtolower(trim((string) ($ex['tipo'] ?? $ex['tipo_exercicio'] ?? '')));
        if ($tipo !== 'image_multi_points') {
            return false;
        }

        $raw = $ex['coordenada_correta'] ?? null;
        if (!self::coordenadaCorretaRawHasValue($raw)) {
            return true;
        }
        self::loadCoordenadaCorretaHelpersFromApiTree();
        try {
            $lista = \MiniPassageiros\Api\Service\ImageMultiRegions::coordenadaCorretaListForClient($raw);

            return $lista === [];
        } catch (\Throwable $e) {
            return true;
        }
    }
}

