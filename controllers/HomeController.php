<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\ProgressaoAnoHelper;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class HomeController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    /**
     * Carrega a fotografia de progressão do aluno (ciclo, ano, sugestão, etc.)
     * para alimentar o modal de progressão. Tolerante a falhas: se a BD/colunas
     * ainda não existirem, devolve um payload "não precisa" sem quebrar a home.
     *
     * @return array<string, mixed>
     */
    private function carregarProgressaoAluno(int $userId): array
    {
        $base = [
            'precisa' => false,
            'ciclo' => '',
            'janela_aberta' => false,
            'janela_fim_ms' => 0,
            'ano_atual' => null,
            'sugestao' => null,
            'curriculo_adaptado' => false,
        ];

        if ($userId <= 0) {
            return $base;
        }

        try {
            return ProgressaoAnoHelper::precisaConfirmar(Database::getConnection(), $userId);
        } catch (\Throwable $e) {
            error_log('[HomeController::carregarProgressaoAluno] ' . $e->getMessage());
            return $base;
        }
    }

    /**
     * Página de preview do modal de progressão de ano.
     *
     * Não substitui a lógica real: força apenas {@code precisa=true} no
     * contexto para que o partial seja renderizado e o JS ligue listeners.
     * O modal abre só quando o utilizador clica no botão (o partial recebe
     * `previewMode=true`, ou seja, `data-autoshow="0"`).
     */
    public function previewProgressao(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = (string) ($_SESSION['user']['tipo_usuario'] ?? '');
        $userId = (int) ($_SESSION['user']['id'] ?? 0);

        $progressao = $this->carregarProgressaoAluno($userId);

        if ($tipoUsuario === 'aluno' && $userId > 0) {
            // Preview: forçamos `precisa=true` mesmo fora da janela de setembro
            // ou se o aluno já confirmou este ciclo. Só assim o partial é
            // renderizado e conseguimos abrir o modal manualmente.
            $progressao['precisa'] = true;
        }

        $sessionToken = (string) ($_SESSION['token'] ?? '');

        $html = $this->twig->render('preview/progressao.html.twig', [
            'progressao'   => $progressao,
            'previewMode'  => true,
            'sessionToken' => $sessionToken,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function index(Request $request, Response $response): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = (string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: '');
        if ($tipoUsuario === '') {
            // Fallback seguro: mantém portal "aluno" quando não houver informação.
            $tipoUsuario = 'aluno';
        }
        
        // Buscar disciplinas da API externa usando CURL e SESSION
        $disciplinasData = $this->buscarDisciplinasDaAPI();
        
        // Carregar dados da home do JSON
        $homePath = __DIR__ . '/../json/home.json';
        $homeData = [
            'continuaOndeParou' => [],
            'destaques' => [
                'maisAcedidos' => [],
                'recomendados' => [],
                'favoritosAlunos' => []
            ]
        ];
        
        if (file_exists($homePath)) {
            $jsonContent = file_get_contents($homePath);
            $data = json_decode($jsonContent, true);
            $homeData = $data ?? $homeData;
        }
        
        if ($tipoUsuario === 'professor') {
            // Portal do professor: dados reais das suas atividades (API local)
            $continuaCompleto = $this->buscarAtividadesRecentesProfessorDaAPILocal($disciplinasData);
            $maisAcedidos = $this->buscarMaisAcedidosProfessorDaAPILocal();
            $recomendados = $this->buscarMaisRecentesProfessorDaAPILocal();
            $destaquesFavoritos = $this->buscarMaisGuardadasProfessorDaAPILocal();
        } else {
            // Portal do aluno: mantém comportamento atual
            $cursosIncompletos = $this->buscarCursosIncompletosDaAPI($disciplinasData);
            $continuaCompleto = $cursosIncompletos;

            // Buscar destaques da API (Favoritos dos alunos - Mais vezes salvo)
            $destaquesFavoritos = $this->buscarDestaquesDaAPI();

            // Mais Acedidos: dinâmico via API GET /mais-acedidos (se vazio, o cartão mostra estado vazio na home)
            $maisAcedidosRaw = $this->buscarMaisAcedidosDaAPILocal();
            if ($maisAcedidosRaw === null) {
                $maisAcedidos = [];
            } else {
                $maisAcedidos = [];
                foreach ($maisAcedidosRaw as $item) {
                    $tipo = $item['tipo'] ?? '';
                    $itemId = $item['item_id'] ?? 0;
                    $disciplinaId = $item['disciplina_id'] ?? null;

                    $link = '';
                    if ($tipo === 'Curso') {
                        $link = '/dash/curso/' . $itemId;
                    } elseif ($tipo === 'Atividade' && $disciplinaId !== null) {
                        $link = '/dash/atividades/detalhes/' . $disciplinaId . '/' . $itemId;
                    } elseif ($tipo === 'Atividade') {
                        $link = '/dash/atividades';
                    }

                    $maisAcedidos[] = [
                        'titulo' => $item['titulo'] ?? '',
                        'tipo' => $tipo,
                        'descricao' => $item['descricao'] ?? null,
                        'link' => $link
                    ];
                }
            }

            // Recomendados: dinâmico via API GET /destaques/recomendacoes (recomendações dos professores)
            $recomendados = $this->buscarRecomendacoesDaAPILocal();
            if ($recomendados === null) {
                $recomendados = $homeData['destaques']['recomendados'] ?? [];
            }
        }
        
        $progressao = null;
        if ($tipoUsuario === 'aluno') {
            $userIdSessao = (int) ($_SESSION['user']['id'] ?? 0);
            $progressao = $this->carregarProgressaoAluno($userIdSessao);
        }

        $sessionToken = (string) ($_SESSION['token'] ?? '');

        $html = $this->twig->render('home/index.html.twig', [
            'activeMenu' => 'home',
            'tipoUsuario' => $tipoUsuario,
            'disciplinas' => $disciplinasData,
            'continuaOndeParou' => $continuaCompleto,
            'destaques' => [
                'maisAcedidos' => $maisAcedidos,
                'recomendados' => $recomendados,
                'favoritosAlunos' => $destaquesFavoritos
            ],
            'progressao' => $progressao,
            'sessionToken' => $sessionToken,
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Busca disciplinas da API externa usando CURL e o token da SESSION
     * 
     * @return array Array de disciplinas ou array vazio em caso de erro
     */
    private function buscarDisciplinasDaAPI(): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/disciplinas';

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
            error_log('Erro ao buscar disciplinas da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar disciplinas da API: ' . $httpCode);
            return [];
        }

        // Decodificar resposta JSON
        $data = json_decode($response, true);

        // Verificar se a decodificação foi bem-sucedida
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON da API: ' . json_last_error_msg());
            return [];
        }

        // Verificar estrutura da resposta
        if (!isset($data['success']) || !$data['success']) {
            error_log('API retornou success=false');
            return [];
        }

        // Retornar disciplinas ou array vazio
        if (isset($data['data']['disciplinas']) && is_array($data['data']['disciplinas'])) {
            return $data['data']['disciplinas'];
        }

        return [];
    }

    /**
     * Busca cursos incompletos da API externa usando CURL e o token da SESSION
     * Retorna apenas cursos que têm entre 1 e (total-1) atividades concluídas
     * A matéria do curso é definida pela primeira atividade do curso
     * 
     * @param array $disciplinasData Array de disciplinas para buscar cores
     * @return array Array de cursos formatados ou array vazio em caso de erro
     */
    private function buscarCursosIncompletosDaAPI(array $disciplinasData): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/cursos';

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
            error_log('Erro ao buscar cursos da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar cursos da API: ' . $httpCode);
            return [];
        }

        // Decodificar resposta JSON
        $data = json_decode($response, true);

        // Verificar se a decodificação foi bem-sucedida
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON da API: ' . json_last_error_msg());
            return [];
        }

        // Verificar estrutura da resposta
        if (!isset($data['success']) || !$data['success']) {
            error_log('API retornou success=false');
            return [];
        }

        // Verificar se há cursos
        if (!isset($data['data']['cursos']) || !is_array($data['data']['cursos'])) {
            return [];
        }

        $cursos = $data['data']['cursos'];
        $cursosIncompletos = [];

        // Criar mapa de disciplinas por ID para busca rápida
        $disciplinasMap = [];
        foreach ($disciplinasData as $disciplina) {
            $disciplinasMap[$disciplina['id']] = $disciplina;
        }

        // Mapeamento de cores claras (mesmas usadas em /dash/professores)
        $coresClarasMaterias = [
            'Português' => '#DBEAFE',
            'Matemática' => '#DCFCE1',
            'História e Geografia' => '#FFF7D7',
            'Inglês' => '#DCFFFF',
            'Educação Física' => '#FAEDFF',
            'Ciências Naturais' => '#F0FAD1',
            'Educação Visual' => '#f3e5f5',
            'Educação Tecnológica' => '#fff3e0',
            'Educação Musical' => '#ffebee'
        ];

        foreach ($cursos as $curso) {
            // Verificar se o curso tem atividades
            if (!isset($curso['atividades']) || empty($curso['atividades'])) {
                continue;
            }

            $totalAtividades = count($curso['atividades']);
            $concluidas = 0;

            // Contar atividades concluídas
            foreach ($curso['atividades'] as $atividade) {
                if (($atividade['status'] ?? '') === 'completo') {
                    $concluidas++;
                }
            }

            // Filtro: mínimo 1 atividade concluída e máximo (total - 1)
            // Se todas estiverem concluídas (concluidas === total), não incluir
            if ($concluidas >= 1 && $concluidas < $totalAtividades) {
                // Buscar primeira atividade para definir a matéria
                $primeiraAtividade = $curso['atividades'][0] ?? null;
                $disciplinaId = $primeiraAtividade['disciplina_id'] ?? null;
                
                // Buscar disciplina usando o ID da primeira atividade
                $primeiraDisciplina = null;
                if ($disciplinaId !== null && isset($disciplinasMap[$disciplinaId])) {
                    $primeiraDisciplina = $disciplinasMap[$disciplinaId];
                }

                $corDisciplina = $primeiraDisciplina['cor'] ?? '#FFD300';
                $nomeDisciplina = $primeiraDisciplina['nome'] ?? 'Disciplina';
                $corClara = $coresClarasMaterias[$nomeDisciplina] ?? '#E5E7EB';

                $cursosIncompletos[] = [
                    'titulo' => $curso['nome'] ?? 'Curso',
                    'ano' => $curso['ano'] ?? '',
                    'disciplina' => $nomeDisciplina,
                    'corBorda' => $corClara,
                    'corTag' => $corDisciplina,
                    'backgroundColor' => $corClara,
                    'cursoId' => $curso['id'] ?? null,
                    'ativo' => true
                ];
            }
        }

        return $cursosIncompletos;
    }

    /**
     * Busca destaques (itens mais favoritados) da API externa usando CURL e o token da SESSION
     * 
     * @return array Array de destaques formatados ou array vazio em caso de erro
     */
    private function buscarDestaquesDaAPI(): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/destaques';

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
            error_log('Erro ao buscar destaques da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar destaques da API: ' . $httpCode);
            return [];
        }

        // Decodificar resposta JSON
        $data = json_decode($response, true);

        // Verificar se a decodificação foi bem-sucedida
        if (json_last_error() !== JSON_ERROR_NONE) {
            error_log('Erro ao decodificar JSON da API: ' . json_last_error_msg());
            return [];
        }

        // Verificar estrutura da resposta
        if (!isset($data['success']) || !$data['success']) {
            error_log('API retornou success=false');
            return [];
        }

        // Verificar se há destaques
        if (!isset($data['data']['destaques']) || !is_array($data['data']['destaques'])) {
            return [];
        }

        $destaques = $data['data']['destaques'];
        $destaquesFormatados = [];

        // Formatar destaques para o template
        foreach ($destaques as $destaque) {
            $tipo = $destaque['tipo'] ?? '';
            $itemId = $destaque['item_id'] ?? 0;
            $nomeItem = $destaque['nome_item'] ?? '';
            $disciplinaId = $destaque['disciplina_id'] ?? null;
            
            // Criar link baseado no tipo
            $link = '';
            if ($tipo === 'Curso') {
                $link = '/dash/curso/' . $itemId;
            } elseif ($tipo === 'Atividade' && $disciplinaId !== null) {
                // Para atividades, usar o formato correto: /dash/atividades/detalhes/{disciplina_id}/{atividade_id}
                $link = '/dash/atividades/detalhes/' . $disciplinaId . '/' . $itemId;
            } elseif ($tipo === 'Atividade') {
                // Fallback se não houver disciplina_id
                $link = '/dash/atividades';
            }
            
            $destaquesFormatados[] = [
                'titulo' => $nomeItem,
                'tipo' => $tipo,
                'item_id' => $itemId,
                'link' => $link
            ];
        }

        return $destaquesFormatados;
    }

    /**
     * Busca "Mais Acedidos" da API local GET /mais-acedidos (ranking dinâmico por visualizações).
     * Retorna null em caso de falha; array vazio faz o card não ser exibido.
     *
     * @return array|null Lista de itens com titulo, tipo e popularidade
     */
    private function buscarMaisAcedidosDaAPILocal(): ?array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return null;
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . '/api/v1/mais-acedidos';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $_SESSION['token']
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return null;
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            return null;
        }
        if (!isset($data['data']['maisAcedidos']) || !is_array($data['data']['maisAcedidos'])) {
            return [];
        }

        return $data['data']['maisAcedidos'];
    }

    /**
     * Busca recomendações dos professores da API local GET /destaques/recomendacoes.
     * Retorna null em caso de falha; usa fallback do home.json se necessário.
     *
     * @return array|null Lista de recomendações formatadas ou null
     */
    private function buscarRecomendacoesDaAPILocal(): ?array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return null;
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . '/api/v1/destaques/recomendacoes';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $_SESSION['token']
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return null;
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            return null;
        }
        if (!isset($data['data']['recomendacoes']) || !is_array($data['data']['recomendacoes'])) {
            return [];
        }

        // Formatar para o template (já vem formatado da API, mas garantir estrutura)
        $recomendados = [];
        foreach ($data['data']['recomendacoes'] as $rec) {
            $recomendados[] = [
                'id' => $rec['item_id'] ?? 0,
                'titulo' => $rec['titulo'] ?? '',
                'descricao' => $rec['descricao'] ?? null,
                'tipo' => $rec['tipo'] ?? '',
                'link' => $rec['link'] ?? null
            ];
        }

        return $recomendados;
    }

    /**
     * Professor: últimas atividades publicadas (para o bloco "Suas atividades recentes").
     * Mapeia para o formato usado pelo Twig na home (continue-card).
     */
    private function buscarAtividadesRecentesProfessorDaAPILocal(array $disciplinasData): array
    {
        $atividades = $this->fetchApiLocal('/api/v1/professor/home/recentes?limit=3');
        $rows = is_array($atividades['data']['atividades'] ?? null) ? $atividades['data']['atividades'] : [];

        $disciplinasMap = [];
        foreach ($disciplinasData as $d) {
            if (isset($d['id'])) {
                $disciplinasMap[(int) $d['id']] = $d;
            }
        }

        $out = [];
        foreach ($rows as $r) {
            $discId = (int) ($r['disciplina_id'] ?? 0);
            $disc = $disciplinasMap[$discId] ?? null;
            $corTag = (string) (($disc['cor'] ?? '') ?: ($r['disciplina_cor'] ?? '#1F2937'));
            $bg = (string) (($disc['cor_background'] ?? '') ?: ($disc['cor_borda'] ?? '#E5E7EB'));
            $borda = (string) (($disc['cor_borda'] ?? '') ?: $bg);
            $atividadeId = (int) ($r['atividade_id'] ?? 0);
            $createdAtRaw = (string) ($r['created_at'] ?? '');
            $labelPublicado = $this->formatarPublicadoEmPtPt($createdAtRaw);

            $out[] = [
                'titulo' => (string) ($r['titulo'] ?? ''),
                // No portal do professor, o rodapé do card deve indicar quando foi publicada.
                'ano' => $labelPublicado,
                'disciplina' => (string) (($disc['nome'] ?? '') ?: ($r['disciplina'] ?? '')),
                'corBorda' => $borda,
                'corTag' => $corTag,
                'backgroundColor' => $bg,
                'link' => ($discId > 0 && $atividadeId > 0) ? ('/dash/atividades/detalhes/' . $discId . '/' . $atividadeId) : '/dash/percursos-aprendizagem',
            ];
        }

        return $out;
    }

    private function formatarPublicadoEmPtPt(string $ts): string
    {
        $ts = trim($ts);
        if ($ts === '') {
            return 'Publicado recentemente';
        }

        try {
            // Aceita "YYYY-MM-DD HH:MM:SS" e variantes compatíveis com DateTime.
            $dt = new \DateTime($ts);
            return 'Publicado em ' . $dt->format('d/m');
        } catch (\Exception $e) {
            return 'Publicado recentemente';
        }
    }

    /**
     * Professor: ranking das minhas atividades por visualizações.
     * Alimenta o card "Mais Acedidos".
     */
    private function buscarMaisAcedidosProfessorDaAPILocal(): array
    {
        $res = $this->fetchApiLocal('/api/v1/professor/home/mais-acedidos?limit=5');
        $rows = is_array($res['data']['maisAcedidos'] ?? null) ? $res['data']['maisAcedidos'] : [];

        $out = [];
        foreach ($rows as $r) {
            $discId = (int) ($r['disciplina_id'] ?? 0);
            $atividadeId = (int) ($r['atividade_id'] ?? 0);
            $out[] = [
                'titulo' => (string) ($r['titulo'] ?? ''),
                'tipo' => 'Atividade',
                'descricao' => $r['descricao'] ?? null,
                'link' => ($discId > 0 && $atividadeId > 0) ? ('/dash/atividades/detalhes/' . $discId . '/' . $atividadeId) : '/dash/percursos-aprendizagem',
            ];
        }
        return $out;
    }

    /**
     * Professor: "Mais Recentes" no card do meio.
     * Usa as próprias atividades recentes (com descrição) para "Novidades".
     */
    private function buscarMaisRecentesProfessorDaAPILocal(): array
    {
        $res = $this->fetchApiLocal('/api/v1/professor/home/recentes?limit=2');
        $rows = is_array($res['data']['atividades'] ?? null) ? $res['data']['atividades'] : [];

        $out = [];
        foreach ($rows as $r) {
            $discId = (int) ($r['disciplina_id'] ?? 0);
            $atividadeId = (int) ($r['atividade_id'] ?? 0);
            $out[] = [
                'id' => $atividadeId,
                'titulo' => (string) ($r['titulo'] ?? ''),
                'descricao' => $r['descricao'] ?? null,
                'tipo' => 'Atividade',
                'link' => ($discId > 0 && $atividadeId > 0) ? ('/dash/atividades/detalhes/' . $discId . '/' . $atividadeId) : '/dash/percursos-aprendizagem',
            ];
        }
        return $out;
    }

    /**
     * Professor: ranking por "Na minha lista" (favoritos) das minhas atividades.
     * Alimenta o card "Seus alunos gostam".
     */
    private function buscarMaisGuardadasProfessorDaAPILocal(): array
    {
        $res = $this->fetchApiLocal('/api/v1/professor/home/mais-guardadas?limit=5');
        $rows = is_array($res['data']['maisGuardadas'] ?? null) ? $res['data']['maisGuardadas'] : [];

        $out = [];
        foreach ($rows as $r) {
            $discId = (int) ($r['disciplina_id'] ?? 0);
            $atividadeId = (int) ($r['atividade_id'] ?? 0);
            $out[] = [
                'titulo' => (string) ($r['titulo'] ?? ''),
                'tipo' => 'Atividade',
                'item_id' => $atividadeId,
                'link' => ($discId > 0 && $atividadeId > 0) ? ('/dash/atividades/detalhes/' . $discId . '/' . $atividadeId) : '/dash/percursos-aprendizagem',
            ];
        }
        return $out;
    }

    /**
     * Helper para chamar a API local com Bearer token da sessão.
     *
     * @return array<string,mixed>
     */
    private function fetchApiLocal(string $path): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . $path;

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'accept: application/json',
                'authorization: Bearer ' . $_SESSION['token'],
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
            return [];
        }

        return $data;
    }
}

