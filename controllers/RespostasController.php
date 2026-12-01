<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Api\Helpers\PreferenciasUsuarioHelper;
use MiniPassageiros\Api\Services\NotificationEmailService;
use MiniPassageiros\Api\Services\NotificationEmailTriggerService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as SlimResponse;
use Twig\Environment;

class RespostasController
{
    private Environment $twig;
    private Connection $db;
    private NotificationEmailTriggerService $notificationEmailTriggerService;

    public function __construct(Environment $twig, Connection $db)
    {
        $this->twig = $twig;
        $this->db = $db;
        $this->notificationEmailTriggerService = new NotificationEmailTriggerService($db, $twig);
    }

    public function index(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));

        if ($tipoUsuario === 'professor') {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/minhas-atividades')
                ->withStatus(302);
        }

        $respostasData = $this->buscarRespostasDaAPI($request);

        if ($respostasData === null) {
            // Fallback: carregar do JSON (comportamento anterior)
            $jsonPath = __DIR__ . '/../json/respostas.json';
            $respostasData = [];
            if (file_exists($jsonPath)) {
                $jsonContent = file_get_contents($jsonPath);
                $data = json_decode($jsonContent, true);
                $respostasData = $data['respostas'] ?? [];
                usort($respostasData, function ($a, $b) {
                    return ($b['id'] ?? 0) - ($a['id'] ?? 0);
                });
            }
        }

        $html = $this->twig->render('respostas/index.html.twig', [
            'activeMenu' => 'respostas',
            'respostas' => $respostasData
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Professor: lista «Minhas atividades» (URL /dash/minhas-atividades — não confundir com respostas do aluno em /dash/respostas).
     */
    public function minhasAtividadesProfessor(Request $request, Response $response): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario !== 'professor') {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/respostas')
                ->withStatus(302);
        }

        $html = $this->twig->render('respostas/professor-minhas-atividades.html.twig', [
            'activeMenu' => 'minhas-atividades',
            'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /**
     * Busca lista de respostas na API (usuarios_atividades_respostas).
     * Retorna array de respostas ou null em caso de falha/sem token.
     */
    private function buscarRespostasDaAPI(Request $request): ?array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return null;
        }

        $apiBase = getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '');
        $apiBase = trim((string) $apiBase);
        if ($apiBase === '') {
            $uri = $request->getUri();
            $scheme = $uri->getScheme() ?: (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
            $authority = $uri->getAuthority();
            if ($authority === '') {
                $authority = $_SERVER['HTTP_HOST'] ?? '';
            }
            $apiBase = $scheme . '://' . $authority;
        }
        $apiBase = rtrim($apiBase, '/');
        $apiUrl = $apiBase . '/api/v1/respostas';

        $curl = curl_init();
        curl_setopt_array($curl, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer ' . $_SESSION['token'],
            ],
        ]);
        $apiResponse = curl_exec($curl);
        $httpCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);

        if ($httpCode !== 200 || $apiResponse === false) {
            return null;
        }

        $data = json_decode($apiResponse, true);
        if (!is_array($data) || !isset($data['success']) || !$data['success']) {
            return null;
        }
        $respostas = $data['data']['respostas'] ?? $data['respostas'] ?? null;
        return is_array($respostas) ? $respostas : null;
    }

    public function salvar(Request $request, Response $response): Response
    {
        try {
            // Usar getParsedBody() que já faz o parse do JSON via middleware
            $data = $request->getParsedBody();
            
            // Se getParsedBody() retornar null, tentar ler o body diretamente
            if ($data === null || empty($data)) {
                $bodyContent = $request->getBody()->getContents();
                $data = json_decode($bodyContent, true);
            }
            
            // Validações (usar isset() ao invés de empty() porque 0 é um valor válido)
            if (empty($data) || !isset($data['disciplinaId']) || !isset($data['atividadeId']) || !isset($data['correct']) || !isset($data['total'])) {
                $errorMsg = 'Dados obrigatórios: disciplinaId, atividadeId, correct, total. Recebido: ' . json_encode($data);
                throw new \Exception($errorMsg);
            }
            
            $disciplinaId = (int)$data['disciplinaId'];
            $atividadeId = (int)$data['atividadeId'];
            $correct = (int)$data['correct'];
            $total = (int)$data['total'];
            
            // Calcular nota em escala 0–100 (uma casa decimal)
            $nota = round(($correct / $total) * 100, 1);
            
            // Buscar dados da atividade
            $disciplinasPath = __DIR__ . '/../json/disciplinas.json';
            $atividadeNome = '';
            $disciplinaNome = '';
            $disciplinaSlug = '';
            $ano = '';
            $anoSlug = '';
            $tema = '';
            $professor = 'meus'; // padrão
            
            if (file_exists($disciplinasPath)) {
                $disciplinasContent = file_get_contents($disciplinasPath);
                $disciplinasData = json_decode($disciplinasContent, true);
                
                if (isset($disciplinasData['disciplinas'])) {
                    foreach ($disciplinasData['disciplinas'] as $disciplina) {
                        if (isset($disciplina['id']) && (int) $disciplina['id'] === $disciplinaId) {
                            $disciplinaNome = $disciplina['nome'] ?? '';
                            $disciplinaSlug = $disciplina['slug'] ?? '';
                            
                            if (isset($disciplina['atividades'])) {
                                foreach ($disciplina['atividades'] as $atividade) {
                                    if (isset($atividade['id']) && (int) $atividade['id'] === $atividadeId) {
                                        $atividadeNome = $atividade['titulo'] ?? '';
                                        $ano = $atividade['ano'] ?? '';
                                        $anoSlug = preg_replace('/[^0-9]/', '', $ano);
                                        $tema = $atividade['tema'] ?? '';
                                        $professor = $atividade['professor'] ?? 'meus';
                                        // Verificar se professor contém "todos" ou similar
                                        if (stripos($professor, 'todos') !== false || stripos($professor, 'todos os') !== false) {
                                            $professor = 'todos';
                                        } else {
                                            $professor = 'meus';
                                        }
                                        break 2;
                                    }
                                }
                            }
                            break;
                        }
                    }
                }
            }

            if ($atividadeNome === '') {
                $tituloPedido = isset($data['atividadeTitulo']) ? trim((string) $data['atividadeTitulo']) : '';
                if ($tituloPedido === '' && isset($data['tituloAtividade'])) {
                    $tituloPedido = trim((string) $data['tituloAtividade']);
                }
                if ($tituloPedido !== '') {
                    $atividadeNome = $tituloPedido;
                }
            }

            if ($atividadeNome === '' && $atividadeId > 0) {
                try {
                    $rowTitulo = $this->db->fetchAssociative(
                        'SELECT titulo FROM atividades WHERE id = ?',
                        [$atividadeId]
                    );
                    if ($rowTitulo !== false && !empty($rowTitulo['titulo'])) {
                        $atividadeNome = trim((string) $rowTitulo['titulo']);
                    }
                } catch (\Throwable $e) {
                    // ignorar: sem BD ou tabela
                }
            }
            
            // Carregar respostas existentes
            $jsonPath = __DIR__ . '/../json/respostas.json';
            $respostasData = ['respostas' => []];
            
            if (file_exists($jsonPath)) {
                $jsonContent = file_get_contents($jsonPath);
                $respostasData = json_decode($jsonContent, true);
                if (!isset($respostasData['respostas'])) {
                    $respostasData['respostas'] = [];
                }
            }
            
            // Gerar próximo ID
            $nextId = 1;
            if (!empty($respostasData['respostas'])) {
                $ids = array_column($respostasData['respostas'], 'id');
                $nextId = max($ids) + 1;
            }
            
            // Data atual no formato DD/MM/YYYY
            $dataAtual = date('d/m/Y');
            
            // Criar nova resposta
            $novaResposta = [
                'id' => $nextId,
                'atividade' => $atividadeNome,
                'data' => $dataAtual,
                'disciplina' => $disciplinaNome,
                'disciplinaSlug' => $disciplinaSlug,
                'disciplinaId' => $disciplinaId,
                'atividadeId' => $atividadeId,
                'ano' => $ano,
                'anoSlug' => $anoSlug,
                'tema' => $tema,
                'nota' => (string)$nota,
                'professor' => $professor
            ];
            
            // Adicionar à lista
            $respostasData['respostas'][] = $novaResposta;
            
            // Salvar no arquivo
            $jsonContent = json_encode($respostasData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            
            // Verificar se o diretório existe e tem permissão de escrita
            $jsonDir = dirname($jsonPath);
            if (!is_dir($jsonDir)) {
                throw new \Exception('Diretório JSON não existe: ' . $jsonDir);
            }
            
            if (!is_writable($jsonDir)) {
                throw new \Exception('Diretório JSON não tem permissão de escrita: ' . $jsonDir);
            }
            
            // Tentar salvar o arquivo
            $result = file_put_contents($jsonPath, $jsonContent);
            
            if ($result === false) {
                throw new \Exception('Erro ao guardar o ficheiro JSON. Verifique as permissões do ficheiro: ' . $jsonPath);
            }

            // Gera notificação de resultado também no fluxo do dashboard (/dash/respostas/salvar).
            // Isso mantém paridade com o comportamento da API de atribuições.
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $destinatarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            if ($destinatarioId > 0) {
                $pontosNotif = (int) round($nota);
                $percentNotif = $total > 0 ? (int) round(($correct / $total) * 100) : 0;
                $tituloAtv = $atividadeNome !== '' ? $atividadeNome : 'Atividade';
                $tempoSegundos = 0;
                if (isset($data['tempoGastoSegundos']) && is_numeric($data['tempoGastoSegundos'])) {
                    $tempoSegundos = max(0, (int) $data['tempoGastoSegundos']);
                } elseif (isset($data['tempo_gasto_segundos']) && is_numeric($data['tempo_gasto_segundos'])) {
                    $tempoSegundos = max(0, (int) $data['tempo_gasto_segundos']);
                }
                $usaTemporizadorAtividade = false;
                $limiteMinutosAtividade = 0;
                if ($atividadeId > 0) {
                    try {
                        $cfgT = $this->db->fetchAssociative(
                            'SELECT usar_tempo_limite, tempo_limite_minutos FROM atividades WHERE id = ?',
                            [$atividadeId]
                        );
                        if ($cfgT !== false) {
                            $usaTemporizadorAtividade = isset($cfgT['usar_tempo_limite']) && (int) $cfgT['usar_tempo_limite'] === 1;
                            if (isset($cfgT['tempo_limite_minutos']) && $cfgT['tempo_limite_minutos'] !== null && $cfgT['tempo_limite_minutos'] !== '') {
                                $limiteMinutosAtividade = max(0, (int) $cfgT['tempo_limite_minutos']);
                            }
                        }
                    } catch (\Throwable $e) {
                        $usaTemporizadorAtividade = false;
                        $limiteMinutosAtividade = 0;
                    }
                }
                $tempoGastoLabel = '—';
                $tempoGastoSegundosJson = null;
                if (!$usaTemporizadorAtividade) {
                    // sem temporizador: não exibir tempo
                } elseif ($limiteMinutosAtividade > 0) {
                    $tempoGastoLabel = NotificacaoHelper::formatarTempoGastoVersusLimite($tempoSegundos, $limiteMinutosAtividade);
                    $tempoGastoSegundosJson = $tempoSegundos;
                } elseif ($tempoSegundos > 0) {
                    $tempoGastoLabel = NotificacaoHelper::formatarTempoGastoSegundos($tempoSegundos);
                    $tempoGastoSegundosJson = $tempoSegundos;
                }
                $mensagemResultado = sprintf(
                    'Resultado da atividade «%s»: %d pontos',
                    $tituloAtv,
                    $pontosNotif
                );
                $dadosExtraNotif = json_encode([
                    'atividade_titulo' => $tituloAtv,
                    'resultado' => [
                        'pontuacao' => $pontosNotif,
                        'total' => 100,
                        'percentagem' => $percentNotif,
                        'questoesCorretas' => $correct,
                        'questoesTotal' => max(1, $total),
                        'tempoGasto' => $tempoGastoLabel,
                        'tempoGastoSegundos' => $tempoGastoSegundosJson,
                    ],
                ], JSON_UNESCAPED_UNICODE);
                $linkRelResultado = '/dash/atividades';
                if ($atividadeId > 0) {
                    $ld = NotificacaoHelper::linkDashDetalhesAtividadeResultado($this->db, 'atividade', $atividadeId);
                    if ($ld !== null) {
                        $linkRelResultado = $ld;
                    }
                }
                // Jun 2026: prefs de notificação (plataforma + email) são do tutor para alunos-criança.
                $tipoResAtv = 'resultado_atividade';
                $platResAtv = PreferenciasUsuarioHelper::podeNotificarPlataformaParaDestino($this->db, (int) $destinatarioId, $tipoResAtv);
                $mailResAtv = PreferenciasUsuarioHelper::podeNotificarEmailParaDestino($this->db, (int) $destinatarioId, $tipoResAtv);
                if ($platResAtv) {
                    $okInsNotif = NotificacaoHelper::inserirNotificacaoValidada($this->db, [
                        'destinatario_id' => $destinatarioId,
                        'tipo_notificacao' => $tipoResAtv,
                        'mensagem' => $mensagemResultado,
                        'link_relacionado' => $linkRelResultado,
                        'entidade_tipo' => 'atividade',
                        'entidade_id' => $atividadeId > 0 ? $atividadeId : null,
                        'dados_extra' => $dadosExtraNotif,
                        'lida' => 0,
                    ]);
                    if ($okInsNotif) {
                        $notificacaoId = (int) $this->db->lastInsertId();
                        try {
                            $this->notificationEmailTriggerService->onCreated($notificacaoId, $destinatarioId);
                        } catch (\Throwable $e) {
                            // Gatilho de e-mail nunca deve bloquear o fluxo principal da resposta.
                        }
                    }
                } elseif ($mailResAtv) {
                    try {
                        (new NotificationEmailService($this->db, $this->twig))->enviarEmailComLinhaSintetica($destinatarioId, [
                            'tipo_notificacao' => $tipoResAtv,
                            'mensagem' => $mensagemResultado,
                            'link_relacionado' => $linkRelResultado,
                            'entidade_tipo' => 'atividade',
                            'entidade_id' => $atividadeId > 0 ? $atividadeId : null,
                            'dados_extra' => $dadosExtraNotif,
                        ]);
                    } catch (\Throwable $e) {
                        // Envio sintético não deve bloquear o fluxo principal.
                    }
                }
            }
            
            $response->getBody()->write(json_encode([
                'success' => true,
                'message' => 'Resposta salva com sucesso!',
                'data' => $novaResposta
            ]));
            
            return $response->withHeader('Content-Type', 'application/json');
            
        } catch (\Exception $e) {
            $response->getBody()->write(json_encode([
                'success' => false,
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]));
            return $response->withStatus(400)->withHeader('Content-Type', 'application/json');
        }
    }
}

