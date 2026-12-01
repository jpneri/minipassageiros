<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class CursoController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function index(Request $request, Response $response, array $args): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $cursoId = isset($args['id']) ? (int)$args['id'] : null;
        
        // 1. Buscar dados do curso da API
        $cursoData = $this->buscarCursoDaAPI($cursoId);
        
        // Se o curso não foi encontrado ou o ID é inválido, redirecionar para home
        if ($cursoId === null || $cursoData === null) {
            return $response->withHeader('Location', '/dash/home')->withStatus(302);
        }
        
        // 1.5. Registar visualização do curso na API (para ranking "Mais Acedidos")
        $this->registarVisualizacaoCurso($cursoId);

        // 2. Usar atividades já completas da API (titulo, descricao, ano, disciplina, o_que_vais_aprender, naMinhaLista, ultima_nota, etc.)
        $atividadesCompletas = [];
        if (isset($cursoData['atividades']) && is_array($cursoData['atividades'])) {
            $ordem = 0;
            foreach ($cursoData['atividades'] as $at) {
                $ordem++;
                $corDisciplina = $at['disciplina_cor'] ?? $at['cor'] ?? null;
                $corDisciplina = is_string($corDisciplina) ? trim($corDisciplina) : null;

                $corBackground = $at['disciplina_cor_background']
                    ?? $at['cor_clara']
                    ?? $at['cor_background']
                    ?? $at['cor_borda']
                    ?? null;
                $corBackground = is_string($corBackground) ? trim($corBackground) : null;

                if (($corBackground === null || $corBackground === '') && is_string($corDisciplina) && preg_match('/^#[0-9a-fA-F]{6}$/', $corDisciplina) === 1) {
                    $corBackground = $corDisciplina . '1A';
                }

                $atividadesCompletas[] = [
                    'id' => (int) ($at['id'] ?? 0),
                    // Identificador único da linha em `cursos_atividades` (necessário para reordenar
                    // via PATCH /cursos/{id}/atividades/ordem). A API já o devolve em `obter()`.
                    'atividade_vinculo_id' => (int) ($at['atividade_vinculo_id'] ?? 0),
                    'disciplinaId' => (int) ($at['disciplina_id'] ?? $at['disciplinaId'] ?? 0),
                    'status' => $at['status'] ?? 'incompleto',
                    // `concluida` é a fonte de verdade para progresso do aluno (calculado na API
                    // a partir de usuarios_atividades_progresso + visualizacoes_atividades).
                    // O status legado continua a ser propagado para compatibilidade com o template.
                    'concluida' => !empty($at['concluida']),
                    'titulo' => $at['titulo'] ?? null,
                    'descricao' => $at['descricao'] ?? null,
                    'tema' => $at['tema'] ?? null,
                    'ano' => $at['ano'] ?? null,
                    'professor' => $at['professor'] ?? null,
                    'disciplina' => $at['disciplina'] ?? null,
                    'disciplinaSlug' => $at['disciplinaSlug'] ?? 'default',
                    /* Item 6 Fase 1: lista completa de disciplinas (multi-disciplina, ordenada
                       alfabeticamente pela API). Propagada como-está para o template. */
                    'disciplinas' => is_array($at['disciplinas'] ?? null) ? $at['disciplinas'] : [],
                    'disciplina_cor' => $corDisciplina,
                    'disciplina_cor_background' => $corBackground,
                    // Alias usados pelo JS/templating desta página (mantém compatibilidade)
                    'cor' => $corDisciplina,
                    'cor_clara' => $corBackground,
                    'imagem_url' => $at['imagem_url'] ?? null,
                    'o_que_vais_aprender' => $at['o_que_vais_aprender'] ?? [],
                    'naMinhaLista' => !empty($at['naMinhaLista']),
                    'ultima_nota' => isset($at['ultima_nota']) ? (float) $at['ultima_nota'] : null,
                    'ultimo_total' => isset($at['ultimo_total']) ? (int) $at['ultimo_total'] : null,
                ];
            }
        }

        // Calcular progresso (atividades concluídas / total).
        // Usa o campo `concluida` da API; recai no `status === 'completo'` legado
        // para que ambientes ainda sem a coluna do progresso continuem a funcionar.
        $totalAtividades = count($atividadesCompletas);
        $concluidas = 0;
        foreach ($atividadesCompletas as $atividade) {
            if (!empty($atividade['concluida']) || ($atividade['status'] ?? '') === 'completo') {
                $concluidas++;
            }
        }
        
        // Pode reordenar atividades quando: (a) sessão é de professor; (b) o nome do utilizador
        // logado coincide com `cursos.professor` deste percurso. O backend valida o mesmo no PATCH,
        // mas esconder o grip para quem não é dono evita 403 ruidosos no UI.
        $nomeUtilizadorSessao = trim((string) ($_SESSION['user']['nome_completo'] ?? ''));
        $professorCurso = trim((string) ($cursoData['professor'] ?? ''));
        $podeReordenar = $nomeUtilizadorSessao !== ''
            && $professorCurso !== ''
            && strcasecmp($nomeUtilizadorSessao, $professorCurso) === 0;

        $html = $this->twig->render('curso/index.html.twig', [
            'activeMenu' => 'atividades',
            'cursoId' => $cursoId,
            'curso' => $cursoData,
            'atividades' => $atividadesCompletas,
            'podeReordenar' => $podeReordenar,
            'progresso' => [
                'concluidas' => $concluidas,
                'total' => $totalAtividades
            ],
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function toggleNaMinhaLista(Request $request, Response $response, array $args): Response
    {
        $jsonPath = __DIR__ . '/../json/cursos.json';
        
        if (!file_exists($jsonPath)) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Ficheiro JSON não encontrado'
            ]));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }

        $jsonContent = file_get_contents($jsonPath);
        $data = json_decode($jsonContent, true);

        if (!$data || !isset($data['cursos'])) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Formato JSON inválido'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        $body = $request->getBody()->getContents();
        $params = json_decode($body, true);

        $cursoId = isset($params['cursoId']) ? (int)$params['cursoId'] : null;
        $naMinhaLista = isset($params['naMinhaLista']) ? (bool)$params['naMinhaLista'] : null;

        if ($cursoId === null || $naMinhaLista === null) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Parâmetros inválidos'
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }

        // Buscar e atualizar o curso
        $found = false;
        foreach ($data['cursos'] as &$curso) {
            if ($curso['id'] === $cursoId) {
                $curso['naMinhaLista'] = $naMinhaLista;
                $found = true;
                break;
            }
        }

        if (!$found) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Curso não encontrado'
            ]));
            return $response->withStatus(404)->withHeader('Content-Type', 'application/json');
        }

        // Salvar o JSON atualizado
        $jsonEncoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        
        if (file_put_contents($jsonPath, $jsonEncoded) === false) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => 'Erro ao salvar JSON'
            ]));
            return $response->withStatus(500)->withHeader('Content-Type', 'application/json');
        }

        $response->getBody()->write(json_encode([
            'success' => true,
            'message' => 'Atualizado com sucesso',
            'naMinhaLista' => $naMinhaLista
        ]));
        return $response->withHeader('Content-Type', 'application/json');
    }

    /**
     * Busca um curso específico da API externa usando CURL e o token da SESSION
     * 
     * @param int $cursoId ID do curso
     * @return array|null Dados do curso ou null em caso de erro
     */
    private function buscarCursoDaAPI(?int $cursoId): ?array
    {
        if ($cursoId === null) {
            return null;
        }

        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return null;
        }

        $token = $_SESSION['token'];
        $apiBase = getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL);
        $apiBase = rtrim($apiBase, '/');
        $apiUrl = $apiBase . '/api/v1/cursos/' . $cursoId;

        // Inicializar CURL
        $ch = curl_init();

        // Configurar opções do CURL
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $token
            ],
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        // Executar requisição
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        // Verificar erros do CURL
        if ($response === false) {
            error_log('Erro ao buscar curso da API: ' . $curlError);
            curl_close($ch);
            return null;
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar curso da API: ' . $httpCode);
            return null;
        }

        // Decodificar resposta JSON
        $data = json_decode($response, true);

        // Verificar se a decodificação foi bem-sucedida
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON da API: ' . json_last_error_msg());
            return null;
        }

        // Verificar estrutura da resposta
        if (!isset($data['success']) || !$data['success']) {
            error_log('API retornou success=false');
            return null;
        }

        // Retornar curso ou null
        if (isset($data['data']['curso']) && is_array($data['data']['curso'])) {
            return $data['data']['curso'];
        }

        return null;
    }

    /**
     * Regista visualização de um curso na API local (POST /api/v1/visualizacoes/cursos).
     * Usa INSERT ... ON DUPLICATE KEY UPDATE: primeira vez insere (usuario_id, curso_id);
     * visitas seguintes atualizam ultima_visualizacao.
     * Serve para o ranking "Mais Acedidos".
     * 
     * @param int $cursoId ID do curso
     * @return void Não bloqueia a renderização em caso de erro (apenas log)
     */
    private function registarVisualizacaoCurso(int $cursoId): void
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão - não é possível registar visualização');
            return;
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . '/api/v1/visualizacoes/cursos';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['curso_id' => $cursoId]),
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'content-type: application/json',
                'authorization: Bearer ' . $_SESSION['token']
            ],
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($response === false) {
            error_log('Erro ao registar visualização do curso ' . $cursoId . ': ' . $curlError);
            return;
        }

        if ($httpCode !== 200) {
            error_log('Erro HTTP ao registar visualização do curso ' . $cursoId . ': ' . $httpCode);
            return;
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            error_log('API retornou erro ao registar visualização do curso ' . $cursoId);
            return;
        }

        // Sucesso - visualização registada (não precisa fazer nada)
    }
}

