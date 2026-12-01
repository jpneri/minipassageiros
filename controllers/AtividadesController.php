<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Response as SlimResponse;
use Twig\Environment;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Service\MultipleChoiceOpcoes;

class AtividadesController
{
    private Environment $twig;
    private Connection $db;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
        $this->db = Database::getConnection();      
    }

    public function index(Request $request, Response $response): Response
    {
        try {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipoUsuario === 'professor') {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/percursos-aprendizagem')
                ->withStatus(302);
        }

        // Todas as recomendações vêm da API GET /destaques/recomendacoes
        $recomendacoes = $this->buscarRecomendacoesDaAPI();

        // Buscar disciplinas da API para obter informações completas (cores, etc)
        $disciplinasApiData = $this->buscarDisciplinasDaAPI();

        // Atividades atribuídas (aluno) + estilo dos cartões «Meu ano»
        $atribuicoesRecebidas = $this->enriquecerAtribuicoesRecebidasComEstiloContinue(
            $this->buscarAtribuicoesRecebidasDaAPI(),
            $disciplinasApiData
        );
        $atribuicoesPorGrupo = $this->agruparAtribuicoesRecebidasPorGrupo($atribuicoesRecebidas);
        
        // Buscar cursos incompletos da API (mesma lógica da home)
        $cursosIncompletos = $this->buscarCursosIncompletosDaAPI($disciplinasApiData);
        
        // Buscar atividades favoritas da API
        $atividadesFavoritas = $this->buscarAtividadesFavoritasDaAPI();
        
        // Buscar cursos favoritos da API
        $cursosFavoritos = $this->buscarCursosFavoritosDaAPI($disciplinasApiData);
        
        // Flags para ocultar seções vazias
        $mostrarFavoritos = count($atividadesFavoritas) > 0;
        $mostrarContinua = count($cursosIncompletos) > 0;
        $mostrarPercursosFavoritos = count($cursosFavoritos) > 0;

        $atividadesAnoLetivo = $this->buscarAtividadesCrmPorAnoLetivoDoAluno($atividadesFavoritas, $disciplinasApiData);
        $mostrarAtividadesAnoLetivo = count($atividadesAnoLetivo) > 0;

        $percursosProfessores = $this->buscarPercursosCrmLigadosProfessoresECiclo($disciplinasApiData);
        $mostrarPercursosProfessores = count($percursosProfessores) > 0;

        // Discovery: percursos publicados por outros professores da plataforma (compatíveis com o ciclo do aluno).
        // Exclui ids já listados em "Percursos dos teus professores" para não duplicar visualmente.
        $idsPercursosJaListados = array_values(array_filter(array_map(
            static fn ($p) => isset($p['id']) ? (int) $p['id'] : 0,
            $percursosProfessores
        )));
        $percursosPlataforma = $this->buscarPercursosPublicadosPlataforma(
            $disciplinasApiData,
            $idsPercursosJaListados
        );
        $mostrarPercursosPlataforma = count($percursosPlataforma) > 0;

        $mostrarMeuAnoTab = $mostrarAtividadesAnoLetivo
            || $mostrarPercursosProfessores
            || $mostrarPercursosPlataforma;

        $html = $this->twig->render('atividades/index.html.twig', [
            'activeMenu' => 'atividades',
            'atividadesFavoritas' => $atividadesFavoritas,
            'atribuicoesRecebidas' => $atribuicoesRecebidas,
            'atribuicoesPorGrupo' => $atribuicoesPorGrupo,
            'recomendacoes' => $recomendacoes,
            'continuaOndeParou' => $cursosIncompletos,
            'cursosFavoritos' => $cursosFavoritos,
            'mostrarFavoritos' => $mostrarFavoritos,
            'mostrarContinua' => $mostrarContinua,
            'mostrarPercursosFavoritos' => $mostrarPercursosFavoritos,
            'atividadesAnoLetivo' => $atividadesAnoLetivo,
            'mostrarAtividadesAnoLetivo' => $mostrarAtividadesAnoLetivo,
            'percursosProfessores' => $percursosProfessores,
            'mostrarPercursosProfessores' => $mostrarPercursosProfessores,
            'percursosPlataforma' => $percursosPlataforma,
            'mostrarPercursosPlataforma' => $mostrarPercursosPlataforma,
            'mostrarMeuAnoTab' => $mostrarMeuAnoTab,
            'disciplinas' => $disciplinasApiData,
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Professor: «Meus percursos de aprendizagem» (URL /dash/percursos-aprendizagem — não confundir com /dash/atividades do aluno).
     */
    public function percursosAprendizagemProfessor(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $tipoUsuario = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
            if ($tipoUsuario !== 'professor') {
                return (new SlimResponse())
                    ->withHeader('Location', '/dash/atividades')
                    ->withStatus(302);
            }

            $html = $this->twig->render('atividades/professor-percursos.html.twig', [
                'activeMenu' => 'percursos-aprendizagem',
                'apiBearerToken' => (string) ($_SESSION['token'] ?? ''),
                'nomeProfessorSessao' => trim((string) ($_SESSION['user']['nome_completo'] ?? '')),
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividade(Request $request, Response $response): Response
    {
        try {
            // Entrada do fluxo: manda para o primeiro passo.
            return (new SlimResponse())
                ->withHeader('Location', '/dash/criacao-atividade/basico?nova=1')
                ->withStatus(302);
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeBasico(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/basico.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);
            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeConteudo(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/conteudo.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeRevisao(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/revisao.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeModoAprender(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/modo-aprender.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeModoAprenderQuestionario(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/modo-aprender-questionario.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeModoPraticar(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/modo-praticar-escolha.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeModoPraticarConfig(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/modo-praticar.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeModoPraticarQuestionario(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = $_SESSION['token'] ?? '';
            $usuarioId = isset($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
            $html = $this->twig->render('atividades/criacao-atividade/modo-praticar-questionario.html.twig', [
                'activeMenu' => 'atividades',
                'apiBearerToken' => $token,
                'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
                'usuarioIdCriacaoAtividade' => $usuarioId > 0 ? $usuarioId : null,
            ]);
            $response->getBody()->write($html);

            return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    private function respostaCriacaoAtividadeEditar(Response $response, int $atividadeId, string $templateTwig): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $tipo = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        if ($tipo !== 'professor') {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/atividades')
                ->withStatus(302);
        }
        $professorId = (int) ($_SESSION['user']['id'] ?? 0);
        if ($professorId <= 0 || $atividadeId <= 0) {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/minhas-atividades')
                ->withStatus(302);
        }
        $row = $this->obterAtividadeProfessorParaEdicaoWizard($atividadeId, $professorId);
        if ($row === null) {
            return (new SlimResponse())
                ->withHeader('Location', '/dash/minhas-atividades')
                ->withStatus(302);
        }
        $token = (string) ($_SESSION['token'] ?? '');
        $usuarioId = $professorId > 0 ? $professorId : null;
        $pathPrefix = '/dash/criacao-atividade/editar/' . $atividadeId;
        $ehRascunho = (int) ($row['eh_rascunho'] ?? 0) === 1;
        $disciplinaIdEdicao = (int) ($row['disciplina_id'] ?? 0);
        $html = $this->twig->render($templateTwig, [
            'activeMenu' => 'atividades',
            'apiBearerToken' => $token,
            'apiBaseUrl' => $this->apiBaseUrlForCriacaoAtividadeViews(),
            'usuarioIdCriacaoAtividade' => $usuarioId,
            'criacaoAtividadePathPrefix' => $pathPrefix,
            'criacaoAtividadeEditarId' => $atividadeId,
            'criacaoAtividadeEditarDisciplinaId' => $disciplinaIdEdicao > 0 ? $disciplinaIdEdicao : null,
            'criacaoAtividadeEditarEhRascunho' => $ehRascunho,
            'criacaoAtividadeEditarPublicada' => !$ehRascunho,
        ]);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function criacaoAtividadeEditarBasico(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/basico.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarConteudo(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/conteudo.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarRevisao(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/revisao.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarModoAprender(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/modo-aprender.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarModoAprenderQuestionario(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/modo-aprender-questionario.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarModoPraticar(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/modo-praticar-escolha.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarModoPraticarConfig(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/modo-praticar.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeEditarModoPraticarQuestionario(Request $request, Response $response, array $args): Response
    {
        try {
            $id = isset($args['id']) ? (int) $args['id'] : 0;

            return $this->respostaCriacaoAtividadeEditar($response, $id, 'atividades/criacao-atividade/modo-praticar-questionario.html.twig');
        } catch (\Throwable $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    public function criacaoAtividadeApiCriarAtividade(Request $request, Response $response): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = (string) ($_SESSION['token'] ?? '');
            $payload = $request->getParsedBody();
            if (empty($payload)) {
                $raw = (string) $request->getBody();
                $payload = json_decode($raw, true) ?: [];
            }
            if (!is_array($payload)) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Payload inválido.'], 400);
            }

            $apiBaseUrl = $this->resolverApiBaseUrl($request);
            if ($apiBaseUrl === null) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Não foi possível resolver a URL base da API.'], 500);
            }

            $r = $this->requestJsonApi('POST', $apiBaseUrl, '/crm/atividades', $payload, $token);
            return $this->jsonResponse($response, $r['data'], $r['status']);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function criacaoAtividadeApiAtualizarAtividade(Request $request, Response $response, array $args): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $token = (string) ($_SESSION['token'] ?? '');
            $id = isset($args['id']) ? (int) $args['id'] : 0;
            if ($id <= 0) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'ID inválido.'], 400);
            }

            $payload = $request->getParsedBody();
            if (!is_array($payload) || $payload === []) {
                $raw = (string) $request->getBody();
                $payload = json_decode($raw, true) ?: [];
            }
            if (!is_array($payload)) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Payload inválido.'], 400);
            }

            $apiBaseUrl = $this->resolverApiBaseUrl($request);
            if ($apiBaseUrl === null) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Não foi possível resolver a URL base da API.'], 500);
            }

            // PUT da API exige senha; mantém segredo no servidor.
            $senha = (string) (getenv('CRM_ATIVIDADES_SENHA') ?: '');
            $path = '/crm/atividades/' . $id . '?senha=' . rawurlencode($senha);

            $r = $this->requestJsonApi('PUT', $apiBaseUrl, $path, $payload, $token);
            return $this->jsonResponse($response, $r['data'], $r['status']);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * JSON para hidratar o assistente de criação a partir de um rascunho guardado na conta (atividade.eh_rascunho = 1).
     */
    public function criacaoAtividadeApiRascunhoResume(Request $request, Response $response, array $args): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $professorId = (int) ($_SESSION['user']['id'] ?? 0);
            $tipo = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '')));
            $aid = isset($args['id']) ? (int) $args['id'] : 0;
            if ($professorId <= 0 || $tipo !== 'professor') {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Acesso negado.'], 403);
            }
            if ($aid <= 0) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'ID inválido.'], 400);
            }

            $row = $this->db->fetchAssociative(
                'SELECT * FROM atividades WHERE id = ? AND professor_id = ? AND COALESCE(eh_oficial, 0) = 0',
                [$aid, $professorId]
            );
            if (!$row) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Atividade não encontrada.'], 404);
            }
            if ((int) ($row['eh_rascunho'] ?? 0) !== 1) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Esta atividade não é um rascunho.'], 400);
            }

            $payload = $this->buildCriacaoWizardResumePayload($request, $row, $aid);

            return $this->jsonResponse($response, [
                'success' => true,
                'atividade_id' => $aid,
                'redirect_path' => $payload['redirect_path'],
                'basico' => $payload['basico'],
                'conteudo' => $payload['conteudo'],
                'exercicios' => $payload['exercicios'],
                'modo_aprender' => $payload['modo_aprender'],
                'modo_praticar' => $payload['modo_praticar'],
                'practice_config' => $payload['practice_config'],
            ]);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * JSON para hidratar o assistente de edição (rascunho ou publicada) — mesmo formato que rascunho-resume.
     */
    public function criacaoAtividadeApiEditarResume(Request $request, Response $response, array $args): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $professorId = (int) ($_SESSION['user']['id'] ?? 0);
            $tipo = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '')));
            $aid = isset($args['id']) ? (int) $args['id'] : 0;
            if ($professorId <= 0 || $tipo !== 'professor') {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Acesso negado.'], 403);
            }
            if ($aid <= 0) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'ID inválido.'], 400);
            }

            $row = $this->obterAtividadeProfessorParaEdicaoWizard($aid, $professorId);
            if (!$row) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Atividade não encontrada.'], 404);
            }

            $payload = $this->buildCriacaoWizardResumePayload($request, $row, $aid);
            $payload['redirect_path'] = $this->prefixCriacaoAtividadePathParaEdicao($aid, $payload['redirect_path']);

            return $this->jsonResponse($response, [
                'success' => true,
                'atividade_id' => $aid,
                'eh_rascunho' => (int) ($row['eh_rascunho'] ?? 0),
                'redirect_path' => $payload['redirect_path'],
                'basico' => $payload['basico'],
                'conteudo' => $payload['conteudo'],
                'exercicios' => $payload['exercicios'],
                'modo_aprender' => $payload['modo_aprender'],
                'modo_praticar' => $payload['modo_praticar'],
                'practice_config' => $payload['practice_config'],
            ]);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * JSON: exercícios normalizados para clonar/republicar (lê da BD se a API interna falhar).
     */
    public function criacaoAtividadeApiExerciciosResume(Request $request, Response $response, array $args): Response
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $professorId = (int) ($_SESSION['user']['id'] ?? 0);
            $tipo = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '')));
            $aid = isset($args['id']) ? (int) $args['id'] : 0;
            if ($professorId <= 0 || $tipo !== 'professor') {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Acesso negado.'], 403);
            }
            if ($aid <= 0) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'ID inválido.'], 400);
            }

            $row = $this->obterAtividadeProfessorParaEdicaoWizard($aid, $professorId);
            if (!$row) {
                return $this->jsonResponse($response, ['success' => false, 'message' => 'Atividade não encontrada.'], 404);
            }

            $exercicios = $this->resolverExerciciosWizardParaAtividade($request, $aid);

            return $this->jsonResponse($response, [
                'success' => true,
                'atividade_id' => $aid,
                'exercicios' => $exercicios,
                'total' => count($exercicios),
            ]);
        } catch (\Throwable $e) {
            return $this->jsonResponse($response, ['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * @param array<int, mixed> $blocks
     * @param array<int, mixed> $exercicios
     */
    private function computeCriacaoResumeRedirect(array $row, int $discCount, array $blocks, array $exercicios): string
    {
        if ($discCount === 0 || trim((string) ($row['titulo'] ?? '')) === '') {
            return '/dash/criacao-atividade/basico';
        }
        $html = trim((string) ($row['conteudo_html'] ?? ''));
        if ($html === '' && $blocks === []) {
            return '/dash/criacao-atividade/conteudo';
        }

        $nAp = 0;
        $nPr = 0;
        foreach ($exercicios as $ex) {
            if (!is_array($ex)) {
                continue;
            }
            $m = strtolower(trim((string) ($ex['modo_exercicio'] ?? '')));
            if ($m === 'aprender') {
                ++$nAp;
            } elseif ($m === 'praticar') {
                ++$nPr;
            }
        }

        // Ainda não há exercícios do modo Aprender: ir ao passo «Sim/Não», não saltar o questionário.
        // (modo_aprender = 1 é por defeito ao gravar rascunho antes de o professor escolher.)
        if ((int) ($row['modo_aprender'] ?? 0) === 1 && $nAp === 0) {
            return '/dash/criacao-atividade/modo-aprender';
        }
        if ((int) ($row['modo_praticar'] ?? 0) === 1 && $nPr === 0) {
            return '/dash/criacao-atividade/modo-praticar';
        }

        return '/dash/criacao-atividade/revisao';
    }

    /** Troca o prefixo do fluxo de criação pelo de edição (URLs com `/editar/{id}/`). */
    private function prefixCriacaoAtividadePathParaEdicao(int $atividadeId, string $path): string
    {
        if ($atividadeId <= 0) {
            return $path;
        }

        $prefixed = preg_replace(
            '#^/dash/criacao-atividade#',
            '/dash/criacao-atividade/editar/' . $atividadeId,
            $path
        );

        return is_string($prefixed) && $prefixed !== '' ? $prefixed : $path;
    }

    /**
     * Payload JSON comum a «retomar rascunho» e «editar atividade» (hidratar o assistente).
     *
     * @param array<string, mixed> $row linha `atividades` (SELECT *)
     *
     * @return array{basico: array, conteudo: array, exercicios: array, modo_aprender: int, modo_praticar: int, practice_config: array, redirect_path: string}
     */
    private function buildCriacaoWizardResumePayload(Request $request, array $row, int $aid): array
    {
        try {
            $discIds = $this->db->fetchFirstColumn(
                'SELECT disciplina_id FROM atividades_disciplinas WHERE atividade_id = ? ORDER BY disciplina_id ASC',
                [$aid]
            );
        } catch (\Throwable $e) {
            $discIds = [];
        }
        $discIds = array_values(array_filter(array_map('intval', is_array($discIds) ? $discIds : []), static function ($v) {
            return $v > 0;
        }));
        if ($discIds === [] && !empty($row['disciplina_id'])) {
            $discIds = [(int) $row['disciplina_id']];
        }

        try {
            $anoIds = $this->db->fetchFirstColumn(
                'SELECT ano_letivo_id FROM atividades_anos_letivos WHERE atividade_id = ? ORDER BY ano_letivo_id ASC',
                [$aid]
            );
        } catch (\Throwable $e) {
            $anoIds = [];
        }
        $anoIds = array_values(array_filter(array_map('intval', is_array($anoIds) ? $anoIds : []), static function ($v) {
            return $v > 0;
        }));
        if ($anoIds === [] && isset($row['ano_letivo_id']) && (int) $row['ano_letivo_id'] > 0) {
            $anoIds = [(int) $row['ano_letivo_id']];
        }

        $links = [];
        $blocks = [];
        if (!empty($row['conteudo_json'])) {
            $decoded = json_decode((string) $row['conteudo_json'], true);
            if (is_array($decoded)) {
                if (isset($decoded['links']) && is_array($decoded['links'])) {
                    $links = $decoded['links'];
                }
                if (isset($decoded['blocks']) && is_array($decoded['blocks'])) {
                    $blocks = $decoded['blocks'];
                } elseif ($this->isSequentialAssocArray($decoded)) {
                    $blocks = $decoded;
                }
            }
        }

        $discNomes = [];
        foreach ($discIds as $did) {
            try {
                $nome = $this->db->fetchOne('SELECT nome FROM disciplinas WHERE id = ? LIMIT 1', [$did]);
                if (is_string($nome) && trim($nome) !== '') {
                    $discNomes[] = trim($nome);
                }
            } catch (\Throwable $e) {
            }
        }
        $anoNomes = [];
        foreach ($anoIds as $yid) {
            try {
                $nome = $this->db->fetchOne('SELECT nome FROM anos_letivos WHERE id = ? LIMIT 1', [$yid]);
                if (is_string($nome) && trim($nome) !== '') {
                    $anoNomes[] = trim($nome);
                }
            } catch (\Throwable $e) {
            }
        }

        $exercicios = $this->resolverExerciciosWizardParaAtividade($request, $aid);

        // Recuperar o "guiao" (PDF principal) para hidratar o assistente ao retomar/editar.
        // Atualmente o wizard devolvia anexos vazios, o que fazia o front-end parecer que "o guiao não funciona".
        $guiaoRepoId = null;
        $guiaoUrl = null;
        $guiaoNome = null;

        try {
            $discPrincipalAtividade = (int) ($row['disciplina_id'] ?? 0);
            $discFiltro = isset($discIds[0]) ? (int) $discIds[0] : 0;
            if ($discFiltro <= 0) $discFiltro = $discPrincipalAtividade;
            if ($discPrincipalAtividade <= 0) $discPrincipalAtividade = $discFiltro;

            if ($discFiltro > 0 && $discPrincipalAtividade > 0) {
                $anexosRows = $this->db->fetchAllAssociative(
                    'SELECT
                        aa.id,
                        aa.nome_arquivo,
                        aa.caminho_arquivo,
                        aa.tipo_arquivo,
                        aa.pdf_principal,
                        ar.url_arquivo,
                        ar.nome_arquivo AS repo_nome_arquivo,
                        ar.caminho_arquivo AS repo_caminho_arquivo,
                        ar.tipo_arquivo AS repo_tipo_arquivo
                     FROM atividades_anexos aa
                     LEFT JOIN anexos_repositorio ar ON ar.id = aa.id
                     WHERE aa.atividade_id = ?
                       AND (aa.disciplina_id = ? OR aa.disciplina_id = ?)
                     ORDER BY (aa.pdf_principal = 1) DESC, aa.ordem ASC, aa.id ASC
                     LIMIT 5',
                    [$aid, $discFiltro, $discPrincipalAtividade]
                );

                if (!empty($anexosRows) && is_array($anexosRows)) {
                    $primeiro = $anexosRows[0] ?? null;
                    $principal = null;
                    foreach ($anexosRows as $r) {
                        if ((int) ($r['pdf_principal'] ?? 0) === 1) {
                            $principal = $r;
                            break;
                        }
                    }
                    $use = is_array($principal) && !empty($principal) ? $principal : (is_array($primeiro) ? $primeiro : null);

                    if ($use) {
                        $rid = isset($use['id']) ? (int) $use['id'] : 0;
                        if ($rid > 0) $guiaoRepoId = $rid;

                        $nomeCandidate = trim((string) ($use['repo_nome_arquivo'] ?? $use['nome_arquivo'] ?? ''));
                        $guiaoNome = $nomeCandidate !== '' ? $nomeCandidate : null;

                        $urlCandidate = trim((string) ($use['url_arquivo'] ?? $use['caminho_arquivo'] ?? ''));
                        if ($urlCandidate !== '') {
                            // Normaliza host absoluto para evitar diferenças entre /api/v1 e origem.
                            $pathUrl = parse_url($urlCandidate, PHP_URL_PATH) ?: '';
                            if ($pathUrl !== '') {
                                if (preg_match('#^/api/v1/crm/anexos/arquivo/\d+$#', $pathUrl) === 1) {
                                    $urlCandidate = $pathUrl;
                                } elseif (preg_match('#^/crm/anexos/arquivo/\d+$#', $pathUrl) === 1) {
                                    $urlCandidate = $pathUrl;
                                }
                            }
                            $guiaoUrl = $urlCandidate;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // mantém defaults (guiao null)
        }

        $boost = ['freeze' => 0, 'remove_wrong' => 0, 'skip' => 0];
        try {
            $bRows = $this->db->fetchAllAssociative(
                'SELECT bt.codigo, ab.quantidade FROM atividade_boosters ab INNER JOIN booster_tipos bt ON bt.id = ab.booster_tipo_id WHERE ab.atividade_id = ? AND ab.ativo = 1',
                [$aid]
            );
            foreach ($bRows as $br) {
                $c = (string) ($br['codigo'] ?? '');
                $q = (int) ($br['quantidade'] ?? 0);
                if ($c === 'congelar_tempo') {
                    $boost['freeze'] = $q;
                } elseif ($c === 'eliminar_alternativa') {
                    $boost['remove_wrong'] = $q;
                } elseif ($c === 'eliminar_pergunta') {
                    $boost['skip'] = $q;
                }
            }
        } catch (\Throwable $e) {
        }

        $practiceCfg = $this->buildPracticeConfigForWizardResume($row, $boost);

        $basicoPayload = [
            'titulo' => trim((string) ($row['titulo'] ?? '')),
            'subtitulo' => $row['subtitulo'] ?? null,
            'descricao' => $row['descricao'] ?? null,
            'tema' => $row['tema'] ?? null,
            'disciplina_id' => $discIds[0] ?? ((int) ($row['disciplina_id'] ?? 0) ?: null),
            'disciplina_ids' => $discIds,
            'ano_letivo_id' => $anoIds[0] ?? (isset($row['ano_letivo_id']) ? (int) $row['ano_letivo_id'] : null),
            'ano_letivo_ids' => $anoIds,
            'professor_id' => (int) ($row['professor_id'] ?? 0) ?: null,
            'miniatura_atividade' => $row['miniatura_atividade'] ?? null,
            'imagem_conteudo' => $row['imagem_conteudo'] ?? null,
            'exibir_destaque_imagem_conteudo' => (int) ($row['exibir_destaque_imagem_conteudo'] ?? 0),
            'links' => $links,
            // Guião (PDF principal)
            'anexos_ids' => $guiaoRepoId ? [$guiaoRepoId] : [],
            'anexo_principal_repo_id' => $guiaoRepoId ? $guiaoRepoId : null,
            'anexos_urls' => $guiaoUrl ? [$guiaoUrl] : [],
            '_ui' => [
                'disciplinas' => $discNomes,
                'anos' => $anoNomes,
                'disciplina_nome' => $discNomes[0] ?? null,
                'guiao_url' => $guiaoUrl,
                'guiao_nome_ficheiro' => $guiaoNome,
            ],
        ];

        $conteudoPayload = [
            'conteudo_html' => (string) ($row['conteudo_html'] ?? ''),
            'conteudo_json' => $blocks,
        ];

        $redirect = $this->computeCriacaoResumeRedirect($row, count($discIds), $blocks, $exercicios);

        return [
            'basico' => $basicoPayload,
            'conteudo' => $conteudoPayload,
            'exercicios' => $exercicios,
            'modo_aprender' => (int) ($row['modo_aprender'] ?? 1),
            'modo_praticar' => (int) ($row['modo_praticar'] ?? 1),
            'practice_config' => $practiceCfg,
            'redirect_path' => $redirect,
        ];
    }

    /** @return array<string, mixed>|null */
    private function obterAtividadeProfessorParaEdicaoWizard(int $atividadeId, int $professorId): ?array
    {
        $row = $this->db->fetchAssociative(
            'SELECT * FROM atividades WHERE id = ? AND professor_id = ? AND COALESCE(eh_oficial, 0) = 0',
            [$atividadeId, $professorId]
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Config do passo «Modo Praticar» (cronómetro + boosters) para hidratar o assistente.
     *
     * @param array<string, mixed> $row
     * @param array{freeze: int, remove_wrong: int, skip: int} $boost
     * @return array{time_minutes: int, custom_time: bool, boosters: array{freeze: int, remove_wrong: int, skip: int}}
     */
    private function buildPracticeConfigForWizardResume(array $row, array $boost): array
    {
        $presetTimes = [5, 10, 15, 0];
        $usarTempo = (int) ($row['usar_tempo_limite'] ?? 0) === 1;
        $tmRaw = $row['tempo_limite_minutos'] ?? null;
        $tm = is_numeric($tmRaw) ? (int) $tmRaw : 0;

        $customTime = false;
        $timeMinutes = 10;

        if (!$usarTempo) {
            $timeMinutes = 0;
        } elseif ($tm > 0 && !in_array($tm, $presetTimes, true)) {
            $customTime = true;
            $timeMinutes = $tm;
        } elseif ($tm === 0) {
            $timeMinutes = 10;
        } else {
            $timeMinutes = $tm;
        }

        return [
            'time_minutes' => $timeMinutes,
            'custom_time' => $customTime,
            'boosters' => [
                'freeze' => max(0, (int) ($boost['freeze'] ?? 0)),
                'remove_wrong' => max(0, (int) ($boost['remove_wrong'] ?? 0)),
                'skip' => max(0, (int) ($boost['skip'] ?? 0)),
            ],
        ];
    }

    /** Lista JSON de blocos (índices 0..n). */
    private function isSequentialAssocArray(array $a): bool
    {
        if ($a === []) {
            return false;
        }

        return array_keys($a) === range(0, count($a) - 1);
    }

    /**
     * Exercícios para wizard/clonar: tenta API CRM; se falhar, lê direto da BD.
     *
     * @return array<int, mixed>
     */
    private function resolverExerciciosWizardParaAtividade(Request $request, int $atividadeId): array
    {
        $fromApi = $this->crmGetExerciciosNormalizados($request, $atividadeId);
        if ($fromApi !== []) {
            return $fromApi;
        }

        return $this->lerExerciciosWizardDesdeDb($atividadeId);
    }

    /**
     * Mesma normalização que GET /crm/atividades/{id}/exercicios (uso interno após validar professor).
     *
     * @return array<int, mixed>
     */
    private function crmGetExerciciosNormalizados(Request $request, int $atividadeId): array
    {
        try {
            if (session_status() === PHP_SESSION_NONE) {
                session_start();
            }
            $apiBaseUrl = $this->resolverApiBaseUrl($request);
            if ($apiBaseUrl === null) {
                return [];
            }
            $base = preg_match('#/api/v1$#i', $apiBaseUrl) ? $apiBaseUrl : ($apiBaseUrl . '/api/v1');
            $senha = (string) (getenv('CRM_ATIVIDADES_SENHA') ?: ($_ENV['CRM_ATIVIDADES_SENHA'] ?? ''));
            $url = $base . '/crm/atividades/' . $atividadeId . '/exercicios?senha=' . rawurlencode($senha);
            $headers = ['Accept: application/json'];
            $token = trim((string) ($_SESSION['token'] ?? ''));
            if ($token !== '') {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            $ch = curl_init($url);
            if ($ch === false) {
                return [];
            }
            curl_setopt_array($ch, [
                CURLOPT_HTTPGET => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => $headers,
            ]);
            $raw = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw === false || $status < 200 || $status >= 300) {
                return [];
            }
            $dec = json_decode((string) $raw, true);
            if (!is_array($dec) || empty($dec['success'])) {
                return [];
            }
            $ex = $dec['data']['exercicios'] ?? null;

            return is_array($ex) ? $ex : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Fallback local: lê atividades_exercicios + exercicios_opcoes (formato wizard).
     *
     * @return array<int, mixed>
     */
    private function lerExerciciosWizardDesdeDb(int $atividadeId): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT * FROM atividades_exercicios WHERE atividade_id = ? ORDER BY ordem ASC, id ASC',
                [$atividadeId]
            );
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($rows) || $rows === []) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $exId = (int) ($r['id'] ?? 0);
            $tipo = strtolower(trim((string) ($r['tipo'] ?? '')));
            $modo = isset($r['modo_exercicio']) ? strtolower(trim((string) $r['modo_exercicio'])) : '';
            if ($modo !== 'aprender' && $modo !== 'praticar') {
                $modo = in_array($tipo, ['introducao', 'video'], true) ? 'aprender' : 'praticar';
            }

            $item = [
                'tipo' => 'exercicio',
                'tipo_exercicio' => $tipo,
                'modo_exercicio' => $modo,
                'titulo_exercicio' => $r['titulo'] ?? null,
                'descricao' => $r['descricao'] ?? null,
                'descricao_exercicio' => $r['descricao'] ?? null,
                'imagem_url' => $r['imagem_url'] ?? null,
                'imagem_legenda' => $r['imagem_legenda'] ?? null,
                'imagem_fonte' => $r['imagem_fonte'] ?? null,
                'opcoes' => [],
                'coluna_esquerda' => [],
                'coluna_direita' => [],
            ];

            if ($tipo === 'introducao') {
                $item['texto'] = (string) ($r['texto'] ?? '');
            } elseif ($tipo === 'video') {
                $item['video'] = isset($r['video_url']) ? (string) $r['video_url'] : null;
            } elseif ($tipo === 'true_false') {
                $rc = strtolower(trim((string) ($r['resposta_correta'] ?? '')));
                $item['resposta_booleana'] = in_array($rc, ['1', 'true', 'verdadeiro', 'sim', 'v'], true);
            } elseif ($tipo === 'multiple_choice' || $tipo === 'multiple_selection') {
                $respRaw = $r['resposta_correta'] ?? null;
                $respArr = is_string($respRaw) ? json_decode($respRaw, true) : $respRaw;
                if (!is_array($respArr)) {
                    $respArr = array_values(array_filter(array_map('trim', explode(',', (string) $respRaw))));
                }
                $item['resposta_correta'] = array_values(array_filter(array_map(function ($v) {
                    return strtoupper(trim((string) $v));
                }, $respArr), static fn ($v) => $v !== ''));
                if ($tipo === 'multiple_selection' && count($item['resposta_correta']) > 0) {
                    $item['respostas_corretas'] = $item['resposta_correta'];
                }
            } elseif ($tipo === 'column_matching') {
                $rels = $r['relacionamentos_corretos'] ?? null;
                $relsArr = is_string($rels) ? json_decode($rels, true) : $rels;
                if (is_array($relsArr)) {
                    $item['relacionamentos'] = array_values($relsArr);
                }
            } elseif ($tipo === 'drag_order') {
                $ord = trim((string) ($r['ordem_correta'] ?? ''));
                if ($ord !== '') {
                    $item['resposta_correta'] = array_values(array_filter(array_map('trim', explode(',', $ord))));
                }
            } elseif ($tipo === 'text_input' || $tipo === 'fill_blanks') {
                $item['frase_completa'] = $r['frase'] ?? ($r['frase_completa'] ?? null);
                $lac = $r['lacunas_json'] ?? null;
                $lacArr = is_string($lac) ? json_decode($lac, true) : $lac;
                if (is_array($lacArr)) {
                    $item['lacunas'] = array_values($lacArr);
                }
                if ($tipo === 'fill_blanks') {
                    $ops = $r['palavras_opcoes_json'] ?? ($r['palavras_opcoes'] ?? null);
                    $opsArr = is_string($ops) ? json_decode($ops, true) : (is_string($ops) ? explode(',', $ops) : $ops);
                    if (is_array($opsArr)) {
                        $item['palavras_opcoes'] = array_values($opsArr);
                    }
                }
            } elseif ($tipo === 'image_multi_points') {
                $coord = $r['coordenada_correta'] ?? null;
                $coordArr = is_string($coord) ? json_decode($coord, true) : $coord;
                $item['coordenada_correta'] = is_array($coordArr) ? array_values($coordArr) : [];
            }

            if ($exId > 0) {
                try {
                    $opts = $this->db->fetchAllAssociative(
                        'SELECT ' . MultipleChoiceOpcoes::selectColumnsSql()
                        . ' FROM exercicios_opcoes WHERE exercicio_id = ? ORDER BY ordem ASC, id ASC',
                        [$exId]
                    );
                    if ($tipo === 'multiple_choice' || $tipo === 'multiple_selection') {
                        $item['opcoes'] = array_values(array_map(static function ($o) {
                            $letra = isset($o['letra']) ? (string) $o['letra'] : null;
                            $decoded = MultipleChoiceOpcoes::decodeRow($o, $letra);
                            if ($letra !== null && $letra !== '' && empty($decoded['letra'])) {
                                $decoded['letra'] = strtoupper($letra);
                            }

                            return $decoded;
                        }, $opts));
                    } elseif ($tipo === 'drag_order') {
                        $item['opcoes'] = array_values(array_map(static function ($o) {
                            return [
                                'id' => isset($o['id_opcao']) ? (string) $o['id_opcao'] : null,
                                'texto' => isset($o['texto']) ? (string) $o['texto'] : '',
                            ];
                        }, $opts));
                    } elseif ($tipo === 'column_matching') {
                        $left = [];
                        $right = [];
                        foreach ($opts as $o) {
                            $col = isset($o['coluna']) ? strtolower(trim((string) $o['coluna'])) : '';
                            $row = MultipleChoiceOpcoes::decodeRow($o, null);
                            if (!empty($o['id_opcao'])) {
                                $row['id'] = (string) $o['id_opcao'];
                            }
                            if ($col === 'esquerda' || $col === 'left') {
                                $left[] = $row;
                            } elseif ($col === 'direita' || $col === 'right') {
                                $right[] = $row;
                            }
                        }
                        $item['coluna_esquerda'] = array_values($left);
                        $item['coluna_direita'] = array_values($right);
                    }
                } catch (\Throwable $e) {
                }
            }

            $out[] = $item;
        }

        return $out;
    }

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

    /**
     * Mesmo critério do CRM (CrmController::index) — o JS da criação de atividade
     * precisa do host canónico da API quando API_BASE_URL difere do origin do dashboard.
     */
    private function apiBaseUrlForCriacaoAtividadeViews(): string
    {
        return rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')), '/');
    }

    private function jsonResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode($data, JSON_UNESCAPED_UNICODE));
        return $response
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withStatus($statusCode);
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
     * @return array{ok: bool, status: int, data: array}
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
     * disciplinas principais + atividades_disciplinas (alinhado à API de detalhe / listagens).
     *
     * @return list<int>
     */
    private function listarDisciplinasIdsAtividade(int $atividadeId): array
    {
        if ($atividadeId <= 0) {
            return [];
        }
        try {
            $col = $this->db->fetchFirstColumn(
                'SELECT DISTINCT x.disciplina_id FROM (
                     SELECT a.disciplina_id AS disciplina_id FROM atividades a WHERE a.id = ?
                     UNION ALL
                     SELECT ad.disciplina_id FROM atividades_disciplinas ad WHERE ad.atividade_id = ?
                 ) AS x
                 WHERE x.disciplina_id IS NOT NULL AND x.disciplina_id > 0',
                [$atividadeId, $atividadeId]
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] listarDisciplinasIdsAtividade: ' . $e->getMessage());

            return [];
        }

        $ids = [];
        foreach ($col as $v) {
            $n = (int) $v;
            if ($n > 0) {
                $ids[] = $n;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Trilhas em que a atividade entra em cursos_atividades para alguma das disciplinas
     * válidas (tabela atividades + atividades_disciplinas) e/ou disciplinas do contexto
     * da página (rota, favoritos).
     *
     * @param list<int> $disciplinasContexto Ex.: rota, disciplinaIdParaToggle, disciplinaParaCursos
     *
     * @return list<array{id: int, nome: string, ano: string, totalAtividades: int}> No máximo 5 trilhas (sidebar «Veja também»).
     */
    private function buscarCursosOndeAtividadeAparece(int $atividadeId, array $disciplinasContexto): array
    {
        if ($atividadeId <= 0) {
            return [];
        }

        $disciplinas = $this->listarDisciplinasIdsAtividade($atividadeId);
        foreach ($disciplinasContexto as $d) {
            $n = (int) $d;
            if ($n > 0) {
                $disciplinas[] = $n;
            }
        }
        $disciplinas = array_values(array_unique(array_filter(
            $disciplinas,
            static fn (int $id): bool => $id > 0
        )));
        if ($disciplinas === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, \count($disciplinas), '?'));
        $params = array_merge([$atividadeId], $disciplinas);

        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT c.id, c.nome, c.ano,
                        (SELECT COUNT(*) FROM cursos_atividades ca_tot WHERE ca_tot.curso_id = c.id) AS total_atividades
                 FROM cursos c
                 INNER JOIN cursos_atividades ca ON c.id = ca.curso_id
                 WHERE ca.atividade_id = ? AND ca.disciplina_id IN (' . $placeholders . ')
                 GROUP BY c.id, c.nome, c.ano
                 ORDER BY c.id ASC
                 LIMIT 5',
                $params
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarCursosOndeAtividadeAparece: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'nome' => (string) ($row['nome'] ?? ''),
                'ano' => (string) ($row['ano'] ?? ''),
                'totalAtividades' => (int) ($row['total_atividades'] ?? 0),
            ];
        }

        return $out;
    }

    public function detalhes(Request $request, Response $response, array $args): Response
    {
        // Iniciar sessão se necessário
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $disciplinaId = isset($args['disciplinaId']) ? (int)$args['disciplinaId'] : null;
        $atividadeId = isset($args['atividadeId']) ? (int)$args['atividadeId'] : null;

        // Alias interno de rota: mantém URL acessada, mas renderiza outra atividade.
        // Ex.: /dash/atividades/detalhes/2/10 -> conteúdo da /dash/atividades/detalhes/9/37
        $atalhosDetalhes = [
            '2:10' => ['disciplinaId' => 9, 'atividadeId' => 37],
        ];
        $chaveAtalho = (string) ($disciplinaId ?? 0) . ':' . (string) ($atividadeId ?? 0);
        if (isset($atalhosDetalhes[$chaveAtalho])) {
            $disciplinaId = (int) $atalhosDetalhes[$chaveAtalho]['disciplinaId'];
            $atividadeId = (int) $atalhosDetalhes[$chaveAtalho]['atividadeId'];
        }

        // Registar visualização da atividade na API (para ranking "Mais Acedidos")
        if ($atividadeId !== null) {
            $this->registarVisualizacaoAtividade($atividadeId);
        }

        // Mínimo para o template + JS; hero no separador Conteúdo alinha ao valor real na BD (exibir_destaque / imagens).
        $exibirDestaqueImagemConteudo = 1;
        $imagemConteudoStub = null;
        $imagemSecundariaStub = null;
        $miniaturaAtividadeStub = null;
        $professorIdAtividadeDono = null;
        $ehRascunhoAtividade = 0;
        if ($atividadeId !== null && $atividadeId > 0) {
            try {
                $rowStub = $this->db->fetchAssociative(
                    'SELECT imagem_conteudo, conteudo_json, exibir_destaque_imagem_conteudo, miniatura_atividade, professor_id, eh_rascunho FROM atividades WHERE id = ? LIMIT 1',
                    [$atividadeId]
                );
                if (is_array($rowStub)) {
                    $pidStub = $rowStub['professor_id'] ?? null;
                    $professorIdAtividadeDono = ($pidStub === null || $pidStub === '') ? null : (int) $pidStub;
                    $ehRascunhoAtividade = ((int) ($rowStub['eh_rascunho'] ?? 0)) === 1 ? 1 : 0;
                    $mt = trim((string) ($rowStub['miniatura_atividade'] ?? ''));
                    $miniaturaAtividadeStub = $mt !== '' ? $mt : null;
                    $imagemConteudoStub = $rowStub['imagem_conteudo'] ?? null;
                    $exibirDestaqueImagemConteudo = ((int) ($rowStub['exibir_destaque_imagem_conteudo'] ?? 1)) === 1 ? 1 : 0;
                    $cjStub = $rowStub['conteudo_json'] ?? null;
                    if (is_string($cjStub) && trim($cjStub) !== '') {
                        $dJson = json_decode($cjStub, true);
                        if (is_array($dJson) && isset($dJson['imagem_secundaria'])) {
                            $imagemSecundariaStub = is_string($dJson['imagem_secundaria']) ? trim($dJson['imagem_secundaria']) : null;
                            if ($imagemSecundariaStub === '') {
                                $imagemSecundariaStub = null;
                            }
                        }
                    }
                }
            } catch (\Throwable $eStub) {
                if (str_contains(strtolower($eStub->getMessage()), 'exibir_destaque_imagem_conteudo')) {
                    try {
                        $rowStub = $this->db->fetchAssociative(
                            'SELECT imagem_conteudo, conteudo_json, miniatura_atividade, professor_id, eh_rascunho FROM atividades WHERE id = ? LIMIT 1',
                            [$atividadeId]
                        );
                        if (is_array($rowStub)) {
                            $pidStub = $rowStub['professor_id'] ?? null;
                            $professorIdAtividadeDono = ($pidStub === null || $pidStub === '') ? null : (int) $pidStub;
                            $ehRascunhoAtividade = ((int) ($rowStub['eh_rascunho'] ?? 0)) === 1 ? 1 : 0;
                            $mt = trim((string) ($rowStub['miniatura_atividade'] ?? ''));
                            $miniaturaAtividadeStub = $mt !== '' ? $mt : null;
                            $imagemConteudoStub = $rowStub['imagem_conteudo'] ?? null;
                            $cjStub = $rowStub['conteudo_json'] ?? null;
                            if (is_string($cjStub) && trim($cjStub) !== '') {
                                $dJson = json_decode($cjStub, true);
                                if (is_array($dJson) && isset($dJson['imagem_secundaria'])) {
                                    $imagemSecundariaStub = is_string($dJson['imagem_secundaria']) ? trim($dJson['imagem_secundaria']) : null;
                                    if ($imagemSecundariaStub === '') {
                                        $imagemSecundariaStub = null;
                                    }
                                }
                            }
                        }
                    } catch (\Throwable $e2) {
                        // mantém defaults
                    }
                }
            }
        }

        // Fase 2.5 (Jun 2026): se o utilizador for aluno e a atividade for rascunho
        // (e ele nao for o dono — caso de aluno vs professor nunca acontece, mas
        // mantemos a comparacao por simetria com o resto do sistema), respondemos
        // com 404 usando o template `errors/404.html.twig`. Evita expor URLs directos
        // a atividades nao publicadas.
        $tipoUsuarioParaGate = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        $userIdParaGate = (int) ($_SESSION['user']['id'] ?? 0);
        if (
            $atividadeId !== null
            && $atividadeId > 0
            && $ehRascunhoAtividade === 1
            && $tipoUsuarioParaGate === 'aluno'
            && ($professorIdAtividadeDono === null || $professorIdAtividadeDono !== $userIdParaGate)
        ) {
            $html404 = $this->twig->render('errors/404.html.twig');
            $response->getBody()->write($html404);
            return $response->withStatus(404);
        }

        // Contagem real de perguntas exportáveis (exclui blocos puramente narrativos
        // como `introducao`/`video` — mesma regra usada no JS que actualiza o badge
        // "X Perguntas" na metadata). Usado para desactivar "Exportar perguntas" no
        // menu kebab quando não há nada para exportar.
        $perguntasExportaveisCount = 0;
        if ($atividadeId !== null && $atividadeId > 0) {
            try {
                $perguntasExportaveisCount = (int) $this->db->fetchOne(
                    "SELECT COUNT(*) FROM atividades_exercicios WHERE atividade_id = ? AND COALESCE(tipo, '') NOT IN ('introducao', 'video')",
                    [$atividadeId]
                );
            } catch (\Throwable $eCount) {
                $perguntasExportaveisCount = 0;
            }
        }

        $atividadeData = [
            'id' => $atividadeId ?? 0,
            'perguntas' => [],
            'perguntas_exportaveis_count' => $perguntasExportaveisCount,
            'anexos' => [],
            'naMinhaLista' => false,
            'exibir_destaque_imagem_conteudo' => $exibirDestaqueImagemConteudo,
            'imagem_conteudo' => $imagemConteudoStub,
            'imagem_secundaria' => $imagemSecundariaStub,
            'miniatura_atividade' => $miniaturaAtividadeStub,
            'imagem_principal' => $miniaturaAtividadeStub,
            'eh_rascunho' => $ehRascunhoAtividade,
        ];

        // Carregar estado real dos favoritos para sincronizar o botão "Na minha lista"
        $disciplinaIdParaToggle = $disciplinaId ?? 0;
        if ($atividadeId !== null) {
            $favoritas = $this->buscarAtividadesFavoritasDaAPI();
            foreach ($favoritas as $fav) {
                if ((int)($fav['id'] ?? 0) === (int)$atividadeId) {
                    $atividadeData['naMinhaLista'] = true;
                    if ($disciplinaIdParaToggle === 0 && !empty($fav['disciplinaId'])) {
                        $disciplinaIdParaToggle = (int)$fav['disciplinaId'];
                    }
                    break;
                }
            }
        }

        $disciplinaParaCursos = (int) ($disciplinaId ?? 0);
        if ($disciplinaParaCursos === 0 && $disciplinaIdParaToggle > 0) {
            $disciplinaParaCursos = $disciplinaIdParaToggle;
        }

        $cursosVejaTambem = [];
        if ($atividadeId !== null && $atividadeId > 0) {
            $ctxDisciplinas = array_values(array_unique(array_filter(
                [(int) ($disciplinaId ?? 0), (int) $disciplinaIdParaToggle, (int) $disciplinaParaCursos],
                static fn (int $id): bool => $id > 0
            )));
            $cursosVejaTambem = $this->buscarCursosOndeAtividadeAparece((int) $atividadeId, $ctxDisciplinas);
        }

        $tipoUsuarioDetalhes = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: 'aluno'));
        $usuarioIdSessaoDetalhes = (int) ($_SESSION['user']['id'] ?? 0);
        $professorEhDonoAtividade = $tipoUsuarioDetalhes === 'professor'
            && $atividadeId !== null && $atividadeId > 0
            && $usuarioIdSessaoDetalhes > 0
            && $professorIdAtividadeDono !== null
            && $professorIdAtividadeDono === $usuarioIdSessaoDetalhes;

        $html = $this->twig->render('atividades/detalhes.html.twig', [
            'activeMenu' => 'atividades',
            'id' => $atividadeId,
            'disciplinaId' => $disciplinaIdParaToggle,
            'atividade' => $atividadeData,
            'apiToken' => $_SESSION['token'] ?? null,
            'cursosVejaTambem' => $cursosVejaTambem,
            'professorEhDonoAtividade' => $professorEhDonoAtividade,
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    public function downloadAnexoArquivo(Request $request, Response $response, array $args): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $token = $_SESSION['token'] ?? null;

        $id = isset($args['id']) ? (int) $args['id'] : 0;
        if ($id <= 0) {
            return $response->withStatus(400);
        }

        // 1) Tenta resolver localmente pelo banco (mais estável para download)
        $row = null;
        $idAlternativo = null;
        try {
            $row = $this->db->fetchAssociative(
                'SELECT id, nome_arquivo, caminho_arquivo, url_arquivo, tipo_arquivo, status
                 FROM anexos_repositorio
                 WHERE id = ?
                 LIMIT 1',
                [$id]
            );
            if ($row && isset($row['status']) && (string) $row['status'] !== 'ativo') {
                $row = null;
            }
        } catch (\Throwable $e) {
            $row = null;
        }
        if (!$row) {
            try {
                $row = $this->db->fetchAssociative(
                    'SELECT id, nome_arquivo, caminho_arquivo, tipo_arquivo
                     FROM atividades_anexos
                     WHERE id = ?
                     LIMIT 1',
                    [$id]
                );
            } catch (\Throwable $e) {
                $row = null;
            }
        }

        if ($row) {
            $fontes = [];
            $caminho = trim((string) ($row['caminho_arquivo'] ?? ''));
            $urlArquivo = trim((string) ($row['url_arquivo'] ?? ''));
            if ($caminho !== '') {
                $fontes[] = $caminho;
            }
            if ($urlArquivo !== '') {
                $fontes[] = $urlArquivo;
            }
            $fontes = array_values(array_unique($fontes));

            foreach ($fontes as $fonte) {
                if (preg_match('#/api/v1/crm/anexos/arquivo/(\d+)#i', $fonte, $mAlt) && !empty($mAlt[1])) {
                    $alt = (int) $mAlt[1];
                    if ($alt > 0 && $alt !== $id) {
                        $idAlternativo = $alt;
                    }
                }

                if (preg_match('#^https?://#i', $fonte)) {
                    $headersHttp = [];
                    if (!empty($token)) {
                        $headersHttp[] = 'Authorization: Bearer ' . $token;
                    }
                    $capturedHeaders = [];
                    $chFile = curl_init();
                    curl_setopt_array($chFile, [
                        CURLOPT_URL => $fonte,
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_HTTPGET => true,
                        CURLOPT_TIMEOUT => 20,
                        CURLOPT_CONNECTTIMEOUT => 6,
                        CURLOPT_HTTPHEADER => $headersHttp,
                        CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$capturedHeaders) {
                            $len = strlen($header);
                            $line = trim($header);
                            if ($line === '' || strpos($line, ':') === false) {
                                return $len;
                            }
                            [$name, $value] = explode(':', $line, 2);
                            $capturedHeaders[strtolower(trim($name))] = trim($value);
                            return $len;
                        },
                    ]);
                    $bodyHttp = curl_exec($chFile);
                    $httpCodeHttp = (int) curl_getinfo($chFile, CURLINFO_HTTP_CODE);
                    curl_close($chFile);
                    if ($bodyHttp !== false && $httpCodeHttp === 200) {
                        $nomeArquivo = trim((string) ($row['nome_arquivo'] ?? ('anexo-' . $id)));
                        $mime = trim((string) ($capturedHeaders['content-type'] ?? $row['tipo_arquivo'] ?? 'application/octet-stream'));
                        $response->getBody()->write($bodyHttp);
                        $response = $response
                            ->withHeader('Content-Type', $mime)
                            ->withHeader('Content-Disposition', 'attachment; filename="' . addslashes($nomeArquivo) . '"');
                        if (!empty($capturedHeaders['content-length'])) {
                            $response = $response->withHeader('Content-Length', (string) $capturedHeaders['content-length']);
                        }
                        return $response;
                    }
                    continue;
                }

                $pathNormalizado = str_replace(['..', '\\'], ['', '/'], $fonte);
                if (strpos($pathNormalizado, '/') !== 0) {
                    $pathNormalizado = '/' . $pathNormalizado;
                }

                $candidatos = [
                    __DIR__ . '/../api/public' . $pathNormalizado,
                    __DIR__ . '/../public' . $pathNormalizado,
                ];
                foreach ($candidatos as $arquivoAbs) {
                    if (!is_file($arquivoAbs) || !is_readable($arquivoAbs)) {
                        continue;
                    }

                    $mime = trim((string) ($row['tipo_arquivo'] ?? ''));
                    if ($mime === '') {
                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        $mimeDetectado = $finfo ? finfo_file($finfo, $arquivoAbs) : false;
                        if ($finfo) finfo_close($finfo);
                        $mime = is_string($mimeDetectado) && $mimeDetectado !== '' ? $mimeDetectado : 'application/octet-stream';
                    }
                    $nomeArquivo = trim((string) ($row['nome_arquivo'] ?? ('anexo-' . $id)));
                    $conteudo = file_get_contents($arquivoAbs);
                    if ($conteudo === false) {
                        continue;
                    }

                    $response->getBody()->write($conteudo);
                    return $response
                        ->withHeader('Content-Type', $mime)
                        ->withHeader('Content-Length', (string) filesize($arquivoAbs))
                        ->withHeader('Content-Disposition', 'attachment; filename="' . addslashes($nomeArquivo) . '"');
                }
            }
        }

        // 2) Fallback: proxy para API remota
        $bases = [];
        $apiBaseEnv = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        if ($apiBaseEnv !== '') {
            $bases[] = rtrim($apiBaseEnv, '/');
        }
        $uri = $request->getUri();
        $scheme = $uri->getScheme() ?: (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
        $authority = $uri->getAuthority();
        if ($authority === '') {
            $authority = $_SERVER['HTTP_HOST'] ?? '';
        }
        $bases[] = rtrim($scheme . '://' . $authority, '/');
        $bases[] = MP_APP_URL;
        $bases = array_values(array_unique($bases));

        $idsParaTentarApi = [$id];
        if ($idAlternativo !== null && $idAlternativo > 0) {
            $idsParaTentarApi[] = $idAlternativo;
        }
        $idsParaTentarApi = array_values(array_unique($idsParaTentarApi));

        foreach ($idsParaTentarApi as $idApi) {
            foreach ($bases as $base) {
                $apiUrl = \MiniPassageiros\Api\Helpers\AnexoSignedUrlHelper::buildUrl($idApi);
                if (!str_starts_with($apiUrl, 'http')) {
                    $apiUrl = rtrim($base, '/') . $apiUrl;
                }
            $capturedHeaders = [];
            $ch = curl_init();
            $headers = [];
            if (!empty($token)) {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            curl_setopt_array($ch, [
                CURLOPT_URL => $apiUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$capturedHeaders) {
                    $len = strlen($header);
                    $line = trim($header);
                    if ($line === '' || strpos($line, ':') === false) {
                        return $len;
                    }
                    [$name, $value] = explode(':', $line, 2);
                    $capturedHeaders[strtolower(trim($name))] = trim($value);
                    return $len;
                },
            ]);
            $body = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            curl_close($ch);

            if ($body === false || $httpCode !== 200) {
                error_log('[downloadAnexoArquivo] Falha fallback id=' . $idApi . ' base=' . $base . ' http=' . $httpCode . ' curl=' . $curlErr);
                continue;
            }

            $contentType = $capturedHeaders['content-type'] ?? 'application/octet-stream';
            $contentDisposition = $capturedHeaders['content-disposition'] ?? ('attachment; filename="anexo-' . $id . '"');
            $contentLength = $capturedHeaders['content-length'] ?? null;

            $response->getBody()->write($body);
            $response = $response
                ->withHeader('Content-Type', $contentType)
                ->withHeader('Content-Disposition', $contentDisposition);
            if ($contentLength !== null && $contentLength !== '') {
                $response = $response->withHeader('Content-Length', $contentLength);
            }
            return $response;
            }
        }

        error_log('[downloadAnexoArquivo] Anexo não encontrado id=' . $id . ($idAlternativo ? (' alt=' . $idAlternativo) : ''));
        return $response->withStatus(404);
    }

    /** @return string "r, g, b" para CSS var(--continue-rgb) */
    private function hexParaRgbString(string $hex): string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', $hex);
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if (strlen($hex) !== 6) {
            return '119, 153, 234';
        }

        return hexdec(substr($hex, 0, 2)) . ', ' . hexdec(substr($hex, 2, 2)) . ', ' . hexdec(substr($hex, 4, 2));
    }

    /**
     * Cor clara por nome (mapa + correspondência parcial).
     *
     * @param array<string, string> $coresClarasMaterias
     */
    private function corClaraParaNomeDisciplina(string $nome, array $coresClarasMaterias): ?string
    {
        $nome = trim($nome);
        if ($nome === '') {
            return null;
        }
        if (isset($coresClarasMaterias[$nome])) {
            return $coresClarasMaterias[$nome];
        }
        foreach ($coresClarasMaterias as $k => $v) {
            if (stripos($nome, $k) !== false || stripos($k, $nome) !== false) {
                return $v;
            }
        }

        return null;
    }

    /**
     * Cores dos cartões "Continua de onde parou" / ano letivo (API Balanzzy + BD local disciplinas).
     *
     * @return array{corBorda: string, corTag: string, backgroundColor: string, disciplina: string, continueRgb: string}
     */
    private function coresEstiloContinueCard(?int $disciplinaId, string $nomeDisciplinaFallback, array $disciplinasApiData): array
    {
        $coresClarasMaterias = [
            'Português' => '#DBEAFE',
            'Matemática' => '#DCFCE1',
            'História e Geografia' => '#FFF7D7',
            'Inglês' => '#DCFFFF',
            'Educação Física' => '#FAEDFF',
            'Ciências Naturais' => '#F0FAD1',
            'Educação Visual' => '#f3e5f5',
            'Educação Tecnológica' => '#fff3e0',
            'Educação Musical' => '#ffebee',
        ];
        $disciplinasMap = [];
        foreach ($disciplinasApiData as $disciplina) {
            $id = (int) ($disciplina['id'] ?? 0);
            if ($id > 0) {
                $disciplinasMap[$id] = $disciplina;
            }
        }
        $primeiraDisciplina = null;
        if ($disciplinaId !== null && $disciplinaId > 0 && isset($disciplinasMap[$disciplinaId])) {
            $primeiraDisciplina = $disciplinasMap[$disciplinaId];
        }
        if ($primeiraDisciplina === null && trim($nomeDisciplinaFallback) !== '') {
            $nomeTrim = trim($nomeDisciplinaFallback);
            foreach ($disciplinasApiData as $d) {
                if (strcasecmp(trim((string) ($d['nome'] ?? '')), $nomeTrim) === 0) {
                    $primeiraDisciplina = $d;
                    break;
                }
            }
        }
        if ($primeiraDisciplina === null && $disciplinaId !== null && $disciplinaId > 0) {
            try {
                $localNome = $this->db->fetchOne(
                    'SELECT nome FROM disciplinas WHERE id = ? LIMIT 1',
                    [$disciplinaId]
                );
            } catch (\Throwable $e) {
                $localNome = null;
            }
            if ($localNome) {
                $nomeTrim = trim((string) $localNome);
                foreach ($disciplinasApiData as $d) {
                    if (strcasecmp(trim((string) ($d['nome'] ?? '')), $nomeTrim) === 0) {
                        $primeiraDisciplina = $d;
                        break;
                    }
                }
            }
        }

        if ($primeiraDisciplina !== null) {
            $corDisciplina = trim((string) ($primeiraDisciplina['cor'] ?? ''));
            if ($corDisciplina === '' || strpos($corDisciplina, '#') !== 0) {
                $corDisciplina = '#FFD300';
            }
            $nomeDisciplina = trim((string) ($primeiraDisciplina['nome'] ?? ''));
            if ($nomeDisciplina === '') {
                $nomeDisciplina = trim($nomeDisciplinaFallback) !== '' ? trim($nomeDisciplinaFallback) : 'Disciplina';
            }
            $corClara = $this->corClaraParaNomeDisciplina($nomeDisciplina, $coresClarasMaterias) ?? '#E5E7EB';

            return [
                'corBorda' => $corClara,
                'corTag' => $corDisciplina,
                'backgroundColor' => $corClara,
                'disciplina' => $nomeDisciplina,
                'continueRgb' => $this->hexParaRgbString($corDisciplina),
            ];
        }

        if ($disciplinaId !== null && $disciplinaId > 0) {
            try {
                $local = $this->db->fetchAssociative(
                    'SELECT nome, cor, cor_background FROM disciplinas WHERE id = ? LIMIT 1',
                    [$disciplinaId]
                );
            } catch (\Throwable $e) {
                $local = null;
            }
            if ($local && trim((string) ($local['nome'] ?? '')) !== '') {
                $nomeL = trim((string) $local['nome']);
                $corTag = trim((string) ($local['cor'] ?? ''));
                if ($corTag === '' || strpos($corTag, '#') !== 0) {
                    $corTag = '#FFD300';
                }
                $bg = trim((string) ($local['cor_background'] ?? ''));
                $corClara = ($bg !== '' && strpos($bg, '#') === 0) ? $bg : null;
                if ($corClara === null) {
                    $corClara = $this->corClaraParaNomeDisciplina($nomeL, $coresClarasMaterias);
                }
                if ($corClara === null) {
                    $corClara = '#E5E7EB';
                }

                return [
                    'corBorda' => $corClara,
                    'corTag' => $corTag,
                    'backgroundColor' => $corClara,
                    'disciplina' => $nomeL,
                    'continueRgb' => $this->hexParaRgbString($corTag),
                ];
            }
        }

        $nomeF = trim($nomeDisciplinaFallback) !== '' ? trim($nomeDisciplinaFallback) : 'Disciplina';
        $corTag = '#FFD300';
        $corClara = $this->corClaraParaNomeDisciplina($nomeF, $coresClarasMaterias) ?? '#E5E7EB';

        return [
            'corBorda' => $corClara,
            'corTag' => $corTag,
            'backgroundColor' => $corClara,
            'disciplina' => $nomeF,
            'continueRgb' => $this->hexParaRgbString($corTag),
        ];
    }

    /**
     * Resolve o id em anos_letivos para o aluno (preferência: usuarios.ano_letivo_id).
     */
    private function resolverAnoLetivoIdAluno(int $userId): ?int
    {
        try {
            $row = $this->db->fetchAssociative(
                'SELECT ano_letivo_id, ano_letivo, tipo_usuario FROM usuarios WHERE id = ? LIMIT 1',
                [$userId]
            );
        } catch (\Throwable $e) {
            return null;
        }
        if (!$row || ($row['tipo_usuario'] ?? '') !== 'aluno') {
            return null;
        }
        $aid = (int) ($row['ano_letivo_id'] ?? 0);
        if ($aid > 0) {
            return $aid;
        }
        $anoTxt = trim((string) ($row['ano_letivo'] ?? ''));
        if ($anoTxt === '') {
            return null;
        }
        try {
            $byName = $this->db->fetchOne(
                'SELECT id FROM anos_letivos WHERE TRIM(nome) = TRIM(?) LIMIT 1',
                [$anoTxt]
            );
            if ($byName) {
                return (int) $byName;
            }
            if (is_numeric($anoTxt)) {
                $byId = $this->db->fetchOne('SELECT id FROM anos_letivos WHERE id = ? LIMIT 1', [(int) $anoTxt]);
                if ($byId) {
                    return (int) $byId;
                }
            }
            if (preg_match('/^(\d{1,2})/', $anoTxt, $m)) {
                $n = (int) $m[1];
                $byNum = $this->db->fetchOne('SELECT id FROM anos_letivos WHERE id = ? LIMIT 1', [$n]);
                if ($byNum) {
                    return (int) $byNum;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }
        return null;
    }

    /**
     * Atividades criadas no CRM (BD local) visíveis para o ano letivo do aluno.
     *
     * @param array $atividadesFavoritas Lista da API Balanzzy (para marcar naMinhaLista por id local coincidente)
     * @param array $disciplinasApiData Disciplinas da API (cores / nomes, igual a «Continua»)
     * @return array<int, array<string, mixed>>
     */
    private function buscarAtividadesCrmPorAnoLetivoDoAluno(array $atividadesFavoritas, array $disciplinasApiData): array
    {
        if (!isset($_SESSION['user']['id'])) {
            return [];
        }
        $userId = (int) $_SESSION['user']['id'];
        $anoId = $this->resolverAnoLetivoIdAluno($userId);
        if ($anoId === null || $anoId <= 0) {
            return [];
        }

        $favIds = [];
        foreach ($atividadesFavoritas as $f) {
            $favIds[(int) ($f['id'] ?? 0)] = true;
        }

        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT a.id, a.disciplina_id, a.titulo, a.descricao, a.tema, d.nome AS disciplina_nome
                 FROM atividades a
                 LEFT JOIN disciplinas d ON d.id = a.disciplina_id
                 WHERE (
                     EXISTS (
                         SELECT 1 FROM atividades_anos_letivos aa
                         WHERE aa.atividade_id = a.id AND aa.ano_letivo_id = ?
                     )
                     OR (
                         NOT EXISTS (SELECT 1 FROM atividades_anos_letivos aa2 WHERE aa2.atividade_id = a.id)
                         AND a.ano_letivo_id = ?
                     )
                 )
                 ORDER BY a.created_at DESC, a.id DESC
                 LIMIT 40',
                [$anoId, $anoId]
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarAtividadesCrmPorAnoLetivoDoAluno: ' . $e->getMessage());
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $aid = (int) ($row['id'] ?? 0);
            if ($aid <= 0) {
                continue;
            }
            $disciplinaId = (int) ($row['disciplina_id'] ?? 0);
            if ($disciplinaId <= 0) {
                try {
                    $disciplinaId = (int) $this->db->fetchOne(
                        'SELECT disciplina_id FROM atividades_disciplinas WHERE atividade_id = ? ORDER BY disciplina_id ASC LIMIT 1',
                        [$aid]
                    );
                } catch (\Throwable $e) {
                    $disciplinaId = 0;
                }
            }
            if ($disciplinaId <= 0) {
                continue;
            }
            $nomeLocal = trim((string) ($row['disciplina_nome'] ?? ''));
            $cores = $this->coresEstiloContinueCard($disciplinaId, $nomeLocal, $disciplinasApiData);
            $tema = trim((string) ($row['tema'] ?? ''));
            $out[] = [
                'id' => $aid,
                'disciplinaId' => $disciplinaId,
                'titulo' => trim((string) ($row['titulo'] ?? '')),
                'descricao' => trim((string) ($row['descricao'] ?? '')),
                'tema' => $tema,
                'disciplina' => $cores['disciplina'],
                'corBorda' => $cores['corBorda'],
                'corTag' => $cores['corTag'],
                'backgroundColor' => $cores['backgroundColor'],
                'continueRgb' => $cores['continueRgb'],
                'anoLinha' => $tema,
                'naMinhaLista' => isset($favIds[$aid]),
            ];
        }

        return $out;
    }

    /**
     * Ciclo do aluno e do professor são compatíveis para mostrar percursos CRM.
     * `ambos` no professor inclui qualquer ciclo definido no aluno; NULL em qualquer lado não bloqueia.
     */
    private function ciclosEscolaresCompativeis(?string $cicloAluno, ?string $cicloProfessor): bool
    {
        if ($cicloProfessor === null || $cicloProfessor === '') {
            return true;
        }
        if ($cicloAluno === null || $cicloAluno === '') {
            return true;
        }
        if ($cicloProfessor === 'ambos') {
            return true;
        }

        return $cicloProfessor === $cicloAluno;
    }

    /**
     * Percursos (cursos) publicados de professores ligados ao aluno (`professor_aluno.connected`)
     * e com ciclo escolar compatível (`usuarios.ciclo_escolar`).
     * O autor do percurso é identificado por `cursos.professor` (= nome_completo na criação).
     *
     * @param array $disciplinasApiData Disciplinas da API (cores / nomes)
     * @return array<int, array<string, mixed>>
     */
    private function buscarPercursosCrmLigadosProfessoresECiclo(array $disciplinasApiData): array
    {
        if (!isset($_SESSION['user']['id'])) {
            return [];
        }
        $userId = (int) $_SESSION['user']['id'];

        try {
            $cicloAlunoRow = $this->db->fetchAssociative(
                'SELECT ciclo_escolar FROM usuarios WHERE id = ? AND tipo_usuario = \'aluno\' LIMIT 1',
                [$userId]
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarPercursosCrmLigadosProfessoresECiclo (ciclo aluno): ' . $e->getMessage());

            return [];
        }
        $cicloAluno = null;
        if (is_array($cicloAlunoRow) && isset($cicloAlunoRow['ciclo_escolar'])) {
            $cicloAluno = $cicloAlunoRow['ciclo_escolar'] !== null ? (string) $cicloAlunoRow['ciclo_escolar'] : null;
        }

        try {
            $profRows = $this->db->fetchAllAssociative(
                'SELECT DISTINCT u.nome_completo, u.ciclo_escolar
                 FROM professor_aluno pa
                 INNER JOIN usuarios u ON u.id = pa.id_professor AND u.tipo_usuario = \'professor\'
                 WHERE pa.id_aluno = ? AND pa.status = \'connected\'',
                [$userId]
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarPercursosCrmLigadosProfessoresECiclo (vínculos): ' . $e->getMessage());

            return [];
        }

        $seenNome = [];
        $paramsLower = [];
        foreach ($profRows as $pr) {
            if (!is_array($pr)) {
                continue;
            }
            $cicloProf = isset($pr['ciclo_escolar']) && $pr['ciclo_escolar'] !== null
                ? (string) $pr['ciclo_escolar']
                : null;
            if (!$this->ciclosEscolaresCompativeis($cicloAluno, $cicloProf)) {
                continue;
            }
            $nome = trim((string) ($pr['nome_completo'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $low = mb_strtolower($nome, 'UTF-8');
            if (!isset($seenNome[$low])) {
                $seenNome[$low] = true;
                $paramsLower[] = $low;
            }
        }

        if ($paramsLower === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($paramsLower), '?'));

        try {
            $rows = $this->db->fetchAllAssociative(
                'SELECT c.id, c.nome, c.ano, c.tema, c.disciplina_id, c.imagem, d.nome AS disciplina_nome
                 FROM cursos c
                 LEFT JOIN disciplinas d ON d.id = c.disciplina_id
                 WHERE c.eh_rascunho = 0
                 AND LOWER(TRIM(c.professor)) IN (' . $placeholders . ')
                 ORDER BY c.updated_at DESC, c.id DESC
                 LIMIT 40',
                $paramsLower
            );
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarPercursosCrmLigadosProfessoresECiclo: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }
            $disciplinaId = (int) ($row['disciplina_id'] ?? 0);
            if ($disciplinaId <= 0) {
                try {
                    $disciplinaId = (int) $this->db->fetchOne(
                        'SELECT disciplina_id FROM cursos_atividades WHERE curso_id = ? ORDER BY ordem ASC, id ASC LIMIT 1',
                        [$cid]
                    );
                } catch (\Throwable $e) {
                    $disciplinaId = 0;
                }
            }
            if ($disciplinaId <= 0) {
                continue;
            }
            $nomeLocal = trim((string) ($row['disciplina_nome'] ?? ''));
            $cores = $this->coresEstiloContinueCard($disciplinaId, $nomeLocal, $disciplinasApiData);
            $tema = trim((string) ($row['tema'] ?? ''));
            $anoTxt = trim((string) ($row['ano'] ?? ''));
            $out[] = [
                'id' => $cid,
                'disciplinaId' => $disciplinaId,
                'titulo' => trim((string) ($row['nome'] ?? '')),
                'tema' => $tema,
                'ano' => $anoTxt,
                'imagem' => trim((string) ($row['imagem'] ?? '')),
                'disciplina' => $cores['disciplina'],
                'corBorda' => $cores['corBorda'],
                'corTag' => $cores['corTag'],
                'backgroundColor' => $cores['backgroundColor'],
                'continueRgb' => $cores['continueRgb'],
                'anoLinha' => $tema !== '' ? $tema : $anoTxt,
            ];
        }

        return $out;
    }

    /**
     * Procura percursos publicados na plataforma (de qualquer professor) compatíveis com o ciclo escolar do aluno.
     * Exclui ids já listados em "Percursos dos teus professores" para evitar duplicação visual.
     * Ordenado por popularidade (`visualizacoes_cursos`) e recência (`c.updated_at`); LIMIT efectivo = 12.
     *
     * Conceptualmente é o "Explora percursos" — secção paralela à que filtra apenas pelos profs vinculados.
     * Reutiliza a mesma estrutura de payload do método irmão `buscarPercursosCrmLigadosProfessoresECiclo`,
     * portanto o template pode renderizá-los com o mesmo `.continue-card`.
     *
     * @param array<int|string, mixed> $disciplinasApiData Resultado em cache de `buscarDisciplinasDaAPI` (para cores e nomes).
     * @param int[]                    $excluirIds         Ids de percursos a omitir (tipicamente os já em "dos teus professores").
     * @param string|null              $cicloAluno         Quando passado, evita re-fetch; null = ler de `usuarios.ciclo_escolar`.
     *
     * @return array<int, array<string, mixed>>
     */
    private function buscarPercursosPublicadosPlataforma(array $disciplinasApiData, array $excluirIds = [], ?string $cicloAluno = null): array
    {
        if (!isset($_SESSION['user']['id'])) {
            return [];
        }
        $userId = (int) $_SESSION['user']['id'];

        if ($cicloAluno === null) {
            try {
                $cicloAlunoRow = $this->db->fetchAssociative(
                    'SELECT ciclo_escolar FROM usuarios WHERE id = ? AND tipo_usuario = \'aluno\' LIMIT 1',
                    [$userId]
                );
            } catch (\Throwable $e) {
                error_log('[AtividadesController] buscarPercursosPublicadosPlataforma (ciclo aluno): ' . $e->getMessage());

                return [];
            }
            if (is_array($cicloAlunoRow) && isset($cicloAlunoRow['ciclo_escolar']) && $cicloAlunoRow['ciclo_escolar'] !== null) {
                $cicloAluno = (string) $cicloAlunoRow['ciclo_escolar'];
            }
        }

        // Lista de exclusão (ids já mostrados na secção "Percursos dos teus professores").
        $excluirIdsLimpos = [];
        foreach ($excluirIds as $id) {
            $n = (int) $id;
            if ($n > 0) {
                $excluirIdsLimpos[$n] = true;
            }
        }
        $excluirIdsLimpos = array_keys($excluirIdsLimpos);

        // Buscamos um pool maior do que o LIMIT final (24 em vez de 12) porque o filtro de
        // compatibilidade de ciclo escolar acontece em PHP — alguns percursos do pool podem
        // ser descartados nessa segunda passagem.
        $poolSize = 24;
        $finalLimit = 12;

        $sql = 'SELECT c.id, c.nome, c.ano, c.tema, c.disciplina_id, c.imagem, c.updated_at,
                       d.nome AS disciplina_nome,
                       u.ciclo_escolar AS ciclo_professor,
                       (SELECT COUNT(*) FROM visualizacoes_cursos vc WHERE vc.curso_id = c.id) AS popularidade
                FROM cursos c
                LEFT JOIN disciplinas d ON d.id = c.disciplina_id
                LEFT JOIN usuarios u ON LOWER(TRIM(u.nome_completo)) = LOWER(TRIM(c.professor))
                                    AND u.tipo_usuario = \'professor\'
                WHERE c.eh_rascunho = 0';

        $params = [];
        if ($excluirIdsLimpos !== []) {
            $sql .= ' AND c.id NOT IN (' . implode(', ', array_fill(0, count($excluirIdsLimpos), '?')) . ')';
            $params = array_merge($params, $excluirIdsLimpos);
        }
        $sql .= ' ORDER BY popularidade DESC, c.updated_at DESC, c.id DESC LIMIT ' . $poolSize;

        try {
            $rows = $this->db->fetchAllAssociative($sql, $params);
        } catch (\Throwable $e) {
            error_log('[AtividadesController] buscarPercursosPublicadosPlataforma: ' . $e->getMessage());

            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            $cid = (int) ($row['id'] ?? 0);
            if ($cid <= 0) {
                continue;
            }

            // Filtro pedagógico: só mostrar percursos cujo professor é de um ciclo compatível com o do aluno.
            // Tolerância: quando não conseguimos resolver o ciclo do professor (JOIN sem match por nome),
            // mantemos o percurso visível em vez de o omitir — degrada para inclusivo.
            $cicloProf = isset($row['ciclo_professor']) && $row['ciclo_professor'] !== null
                ? (string) $row['ciclo_professor']
                : null;
            if ($cicloProf !== null && !$this->ciclosEscolaresCompativeis($cicloAluno, $cicloProf)) {
                continue;
            }

            $disciplinaId = (int) ($row['disciplina_id'] ?? 0);
            if ($disciplinaId <= 0) {
                try {
                    $disciplinaId = (int) $this->db->fetchOne(
                        'SELECT disciplina_id FROM cursos_atividades WHERE curso_id = ? ORDER BY ordem ASC, id ASC LIMIT 1',
                        [$cid]
                    );
                } catch (\Throwable $e) {
                    $disciplinaId = 0;
                }
            }
            if ($disciplinaId <= 0) {
                continue;
            }

            $nomeLocal = trim((string) ($row['disciplina_nome'] ?? ''));
            $cores = $this->coresEstiloContinueCard($disciplinaId, $nomeLocal, $disciplinasApiData);
            $tema = trim((string) ($row['tema'] ?? ''));
            $anoTxt = trim((string) ($row['ano'] ?? ''));

            $out[] = [
                'id' => $cid,
                'disciplinaId' => $disciplinaId,
                'titulo' => trim((string) ($row['nome'] ?? '')),
                'tema' => $tema,
                'ano' => $anoTxt,
                'imagem' => trim((string) ($row['imagem'] ?? '')),
                'disciplina' => $cores['disciplina'],
                'corBorda' => $cores['corBorda'],
                'corTag' => $cores['corTag'],
                'backgroundColor' => $cores['backgroundColor'],
                'continueRgb' => $cores['continueRgb'],
                'anoLinha' => $tema !== '' ? $tema : $anoTxt,
            ];

            if (count($out) >= $finalLimit) {
                break;
            }
        }

        return $out;
    }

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

        $disciplinasMap = [];
        foreach ($disciplinasData as $disciplina) {
            $id = (int) ($disciplina['id'] ?? 0);
            if ($id > 0) {
                $disciplinasMap[$id] = $disciplina;
            }
        }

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
                $disciplinaIdCurso = null;
                foreach ($curso['atividades'] as $atividade) {
                    $d = (int) ($atividade['disciplina_id'] ?? 0);
                    if ($d > 0 && isset($disciplinasMap[$d])) {
                        $disciplinaIdCurso = $d;
                        break;
                    }
                }
                if ($disciplinaIdCurso === null) {
                    foreach ($curso['atividades'] as $atividade) {
                        $d = (int) ($atividade['disciplina_id'] ?? 0);
                        if ($d <= 0) {
                            continue;
                        }
                        try {
                            $existeLocal = $this->db->fetchOne(
                                'SELECT 1 FROM disciplinas WHERE id = ? LIMIT 1',
                                [$d]
                            );
                        } catch (\Throwable $e) {
                            $existeLocal = null;
                        }
                        if ($existeLocal) {
                            $disciplinaIdCurso = $d;
                            break;
                        }
                    }
                }
                if ($disciplinaIdCurso === null) {
                    foreach ($curso['atividades'] as $atividade) {
                        $d = (int) ($atividade['disciplina_id'] ?? 0);
                        if ($d > 0) {
                            $disciplinaIdCurso = $d;
                            break;
                        }
                    }
                }
                $cores = $this->coresEstiloContinueCard($disciplinaIdCurso, '', $disciplinasData);

                $cursosIncompletos[] = [
                    'titulo' => $curso['nome'] ?? 'Curso',
                    'ano' => $curso['ano'] ?? '',
                    'disciplina' => $cores['disciplina'],
                    'corBorda' => $cores['corBorda'],
                    'corTag' => $cores['corTag'],
                    'backgroundColor' => $cores['backgroundColor'],
                    'continueRgb' => $cores['continueRgb'],
                    'cursoId' => $curso['id'] ?? null,
                    'ativo' => true
                ];
            }
        }

        return $cursosIncompletos;
    }

    /**
     * Busca atividades favoritas da API externa usando CURL e o token da SESSION
     * 
     * @return array Array de atividades favoritas formatadas ou array vazio em caso de erro
     */
    private function buscarAtividadesFavoritasDaAPI(): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/favoritos/atividades';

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
            error_log('Erro ao buscar atividades favoritas da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar atividades favoritas da API: ' . $httpCode);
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

        // Verificar se há atividades favoritas
        if (!isset($data['data']['atividades']) || !is_array($data['data']['atividades'])) {
            return [];
        }

        $atividadesFavoritas = [];
        
        // Formatar atividades no formato esperado pelo template
        foreach ($data['data']['atividades'] as $atividade) {
            $atividadesFavoritas[] = [
                'id' => (int) ($atividade['atividade_id'] ?? 0),
                'disciplinaId' => (int) ($atividade['disciplina_id'] ?? 0),
                'titulo' => $atividade['titulo'] ?? '',
                'descricao' => $atividade['descricao'] ?? '',
                'ano' => $atividade['ano'] ?? '',
                'tema' => $atividade['tema'] ?? '',
                'professor' => $atividade['professor'] ?? '',
                'disciplina' => $atividade['disciplina_nome'] ?? '',
                'naMinhaLista' => true // Sempre true pois são favoritas
            ];
        }

        return $atividadesFavoritas;
    }

    /**
     * Busca recomendações dos professores da API local GET /destaques/recomendacoes.
     * Todos os dados do card "Recomendados por Professores" vêm desta API.
     *
     * @return array Lista de recomendações (titulo, descricao, id_atividade, disciplina_id, link, professor_nome, data_recomendacao, disciplina_nome, ano)
     */
    private function buscarRecomendacoesDaAPI(): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL)), '/');
        $apiUrl = $apiBase . '/api/v1/destaques/recomendacoes';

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
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            return [];
        }
        if (!isset($data['data']['recomendacoes']) || !is_array($data['data']['recomendacoes'])) {
            return [];
        }

        return $data['data']['recomendacoes'];
    }

    /**
     * Atividades atribuídas ao aluno pelo professor: GET /atribuicoes/recebidas.
     *
     * @return list<array{atribuicao_id: int, atividade_id: int, disciplina_id: int, titulo: string, descricao: string, professor_nome: string, grupo_id: int, grupo_nome: ?string, status_geral: string, status_label: string, data_atribuicao: ?string, link: string}>
     */
    private function buscarAtribuicoesRecebidasDaAPI(): array
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            return [];
        }

        $apiBase = rtrim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? MP_APP_URL)), '/');
        $apiUrl = $apiBase . '/api/v1/atribuicoes/recebidas?limit=50&page=1';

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

        if ($response === false || $httpCode === 403) {
            return [];
        }
        if ($httpCode !== 200) {
            return [];
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            return [];
        }
        $payload = $data['data'] ?? null;
        $rows = null;
        if (is_array($payload) && isset($payload['atribuicoes']) && is_array($payload['atribuicoes'])) {
            $rows = $payload['atribuicoes'];
        } elseif (is_array($payload) && $payload !== [] && array_key_exists(0, $payload)) {
            // API legada: data = lista indexada diretamente
            $rows = $payload;
        }
        if ($rows === null || !is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $atribuicaoId = (int) ($row['id'] ?? 0);
            $atividadeId = (int) ($row['atividade_id'] ?? 0);
            $disciplinaId = (int) ($row['disciplina_atividade_id'] ?? $row['disciplina_id'] ?? 0);
            $status = (string) ($row['status_geral'] ?? 'pendente');
            $statusLabel = match ($status) {
                'concluido', 'concluído' => 'Concluída',
                'em_andamento', 'em andamento' => 'Em andamento',
                'cancelado' => 'Cancelada',
                default => 'Pendente',
            };
            $link = ($disciplinaId > 0 && $atividadeId > 0)
                ? '/dash/atividades/detalhes/' . $disciplinaId . '/' . $atividadeId
                : '/dash/atividades';

            $grupoId = (int) ($row['grupo_id'] ?? 0);

            $out[] = [
                'atribuicao_id' => $atribuicaoId,
                'atividade_id' => $atividadeId,
                'disciplina_id' => $disciplinaId,
                'titulo' => (string) ($row['titulo'] ?? ''),
                'descricao' => (string) ($row['descricao'] ?? ''),
                'professor_nome' => (string) ($row['professor_nome'] ?? ''),
                'grupo_id' => $grupoId,
                'grupo_nome' => isset($row['grupo_nome']) && $row['grupo_nome'] !== '' ? (string) $row['grupo_nome'] : null,
                'status_geral' => $status,
                'status_label' => $statusLabel,
                'data_atribuicao' => isset($row['data_atribuicao']) ? (string) $row['data_atribuicao'] : null,
                'link' => $link,
            ];
        }

        return $out;
    }

    /**
     * Agrupa atribuições por grupo do aluno (vários grupos) ou «diretas» sem grupo.
     *
     * @param list<array<string, mixed>> $atribuicoes
     * @return list<array{grupo_id: int, grupo_titulo: string, atribuicoes: list<array<string, mixed>>}>
     */
    private function agruparAtribuicoesRecebidasPorGrupo(array $atribuicoes): array
    {
        if ($atribuicoes === []) {
            return [];
        }

        /** @var array<string, array{grupo_id: int, grupo_titulo: string, atribuicoes: list<array<string, mixed>>}> $map */
        $map = [];

        foreach ($atribuicoes as $a) {
            if (!is_array($a)) {
                continue;
            }
            $gid = (int) ($a['grupo_id'] ?? 0);
            $key = $gid > 0 ? 'g' . $gid : 'diretas';

            if (!isset($map[$key])) {
                $nomeGrupo = isset($a['grupo_nome']) && $a['grupo_nome'] !== '' ? (string) $a['grupo_nome'] : '';
                $titulo = $gid > 0
                    ? ($nomeGrupo !== '' ? $nomeGrupo : ('Grupo #' . $gid))
                    : 'Atribuídas diretamente a ti';

                $map[$key] = [
                    'grupo_id' => $gid,
                    'grupo_titulo' => $titulo,
                    'atribuicoes' => [],
                ];
            }

            $map[$key]['atribuicoes'][] = $a;
        }

        $out = array_values($map);
        usort($out, static function (array $x, array $y): int {
            $xid = (int) ($x['grupo_id'] ?? 0);
            $yid = (int) ($y['grupo_id'] ?? 0);
            if ($xid === 0 && $yid > 0) {
                return 1;
            }
            if ($xid > 0 && $yid === 0) {
                return -1;
            }

            return strcasecmp((string) ($x['grupo_titulo'] ?? ''), (string) ($y['grupo_titulo'] ?? ''));
        });

        return $out;
    }

    /**
     * Aplica o mesmo estilo visual dos cartões «Atividades do teu ano letivo» (coresEstiloContinueCard).
     *
     * @param list<array<string, mixed>> $atribuicoes
     * @return list<array<string, mixed>>
     */
    private function enriquecerAtribuicoesRecebidasComEstiloContinue(array $atribuicoes, array $disciplinasApiData): array
    {
        if ($atribuicoes === []) {
            return [];
        }

        // Pré-carrega tema + nome do ano lectivo para todas as atividades referidas (1 query batch).
        // Necessário para alinhar o rodapé destes cartões com os demais (`anoLinha`).
        $atividadeIds = [];
        foreach ($atribuicoes as $a) {
            if (!is_array($a)) {
                continue;
            }
            $aid = (int) ($a['atividade_id'] ?? 0);
            if ($aid > 0) {
                $atividadeIds[$aid] = true;
            }
        }
        $atividadeIds = array_keys($atividadeIds);

        $meta = [];
        if ($atividadeIds !== []) {
            try {
                $placeholders = implode(', ', array_fill(0, count($atividadeIds), '?'));
                $rows = $this->db->fetchAllAssociative(
                    'SELECT a.id, a.tema, al.nome AS ano_nome
                     FROM atividades a
                     LEFT JOIN anos_letivos al ON al.id = a.ano_letivo_id
                     WHERE a.id IN (' . $placeholders . ')',
                    $atividadeIds
                );
                foreach ($rows as $row) {
                    $rid = (int) ($row['id'] ?? 0);
                    if ($rid <= 0) {
                        continue;
                    }
                    $meta[$rid] = [
                        'tema' => trim((string) ($row['tema'] ?? '')),
                        'ano' => trim((string) ($row['ano_nome'] ?? '')),
                    ];
                }
            } catch (\Throwable $e) {
                error_log('[AtividadesController] enriquecerAtribuicoesRecebidasComEstiloContinue: ' . $e->getMessage());
                $meta = [];
            }
        }

        $out = [];
        foreach ($atribuicoes as $a) {
            if (!is_array($a)) {
                continue;
            }
            $discId = (int) ($a['disciplina_id'] ?? 0);
            $cores = $this->coresEstiloContinueCard($discId > 0 ? $discId : null, '', $disciplinasApiData);

            $aid = (int) ($a['atividade_id'] ?? 0);
            $tema = $meta[$aid]['tema'] ?? '';
            $anoTxt = $meta[$aid]['ano'] ?? '';
            $anoLinha = $tema !== '' ? $tema : $anoTxt;

            $out[] = array_merge($a, [
                'corBorda' => $cores['corBorda'],
                'corTag' => $cores['corTag'],
                'backgroundColor' => $cores['backgroundColor'],
                'continueRgb' => $cores['continueRgb'],
                'disciplina' => $cores['disciplina'],
                'tema' => $tema,
                'ano' => $anoTxt,
                'anoLinha' => $anoLinha,
            ]);
        }

        return $out;
    }

    /**
     * Busca cursos favoritos da API externa usando CURL e o token da SESSION
     * 
     * @param array $disciplinasData Array de disciplinas para buscar cores e nomes
     * @return array Array de cursos favoritos formatados ou array vazio em caso de erro
     */
    private function buscarCursosFavoritosDaAPI(array $disciplinasData): array
    {
        // Verificar se o token existe na sessão
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão');
            return [];
        }

        $token = $_SESSION['token'];
        $apiUrl = MP_APP_URL . '/api/v1/favoritos/cursos';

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
            error_log('Erro ao buscar cursos favoritos da API: ' . $curlError);
            curl_close($ch);
            return [];
        }

        curl_close($ch);

        // Verificar código HTTP
        if ($httpCode !== 200) {
            error_log('Erro HTTP ao buscar cursos favoritos da API: ' . $httpCode);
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

        // Verificar se há cursos favoritos
        if (!isset($data['data']['cursos']) || !is_array($data['data']['cursos'])) {
            return [];
        }

        $cursosFavoritos = [];
        
        // Buscar cursos completos da API para obter a primeira atividade e definir a disciplina
        $cursosCompletos = $this->buscarTodosCursosDaAPI();
        
        // Criar mapa de cursos por ID para buscar disciplina
        $cursosMap = [];
        foreach ($cursosCompletos as $curso) {
            if (isset($curso['atividades']) && !empty($curso['atividades'])) {
                $primeiraAtividade = $curso['atividades'][0] ?? null;
                $disciplinaId = $primeiraAtividade['disciplina_id'] ?? null;
                $cursosMap[$curso['id']] = $disciplinaId;
            }
        }
        
        // Criar mapa de disciplinas por ID
        $disciplinasMap = [];
        foreach ($disciplinasData as $disciplina) {
            $disciplinasMap[$disciplina['id']] = $disciplina;
        }
        
        // Formatar cursos no formato esperado pelo template
        foreach ($data['data']['cursos'] as $curso) {
            $cursoId = (int) ($curso['curso_id'] ?? 0);
            $disciplinaId = $cursosMap[$cursoId] ?? null;
            
            // Buscar disciplina usando o ID
            $disciplina = null;
            if ($disciplinaId !== null && isset($disciplinasMap[$disciplinaId])) {
                $disciplina = $disciplinasMap[$disciplinaId];
            }
            
            $nomeDisciplina = $disciplina['nome'] ?? 'Disciplina';
            
            $cursosFavoritos[] = [
                'id' => $cursoId,
                'titulo' => $curso['nome'] ?? 'Curso',
                'descricao' => $curso['tema'] ?? '',
                'ano' => $curso['ano'] ?? '',
                'disciplina' => $nomeDisciplina,
                'cursoId' => $cursoId
            ];
        }

        return $cursosFavoritos;
    }

    /**
     * Busca todos os cursos da API para obter informações sobre atividades e disciplinas
     * 
     * @return array Array de cursos completos ou array vazio em caso de erro
     */
    private function buscarTodosCursosDaAPI(): array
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

        // Retornar cursos ou array vazio
        if (isset($data['data']['cursos']) && is_array($data['data']['cursos'])) {
            return $data['data']['cursos'];
        }

        return [];
    }

    /**
     * Regista visualização de uma atividade na API local (POST /api/v1/visualizacoes/atividades).
     * Usa INSERT ... ON DUPLICATE KEY UPDATE: primeira vez insere (usuario_id, atividade_id);
     * visitas seguintes atualizam ultima_visualizacao.
     * Serve para o ranking "Mais Acedidos".
     *
     * @param int $atividadeId ID da atividade
     * @return void Não bloqueia a renderização em caso de erro (apenas log)
     */
    private function registarVisualizacaoAtividade(int $atividadeId): void
    {
        if (!isset($_SESSION['token']) || empty($_SESSION['token'])) {
            error_log('Token não encontrado na sessão - não é possível registar visualização');
            return;
        }

        $baseUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
            . '://' . ($_SERVER['HTTP_HOST'] ?? '');
        $apiUrl = rtrim($baseUrl, '/') . '/api/v1/visualizacoes/atividades';

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $apiUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['atividade_id' => $atividadeId]),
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
            error_log('Erro ao registar visualização da atividade ' . $atividadeId . ': ' . $curlError);
            return;
        }

        if ($httpCode !== 200) {
            error_log('Erro HTTP ao registar visualização da atividade ' . $atividadeId . ': ' . $httpCode);
            return;
        }

        $data = json_decode($response, true);
        if (json_last_error() !== JSON_ERROR_NONE || !isset($data['success']) || !$data['success']) {
            error_log('API retornou erro ao registar visualização da atividade ' . $atividadeId);
            return;
        }
    }
}

