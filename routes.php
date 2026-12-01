<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Exception\HttpNotFoundException;
use Slim\Routing\RouteCollectorProxy;

/**
 * Content-Type para capas em /uploads/cursos_capas: não depende só de fileinfo (muitos hostings desativam).
 */
function mpMimeTypeCursoCapa(string $realPath, string $basename): string
{
    if (function_exists('mime_content_type')) {
        $detected = @mime_content_type($realPath);
        if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
            return $detected;
        }
    }
    if (class_exists(\finfo::class)) {
        try {
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $detected = @$finfo->file($realPath);
            if (is_string($detected) && $detected !== '' && $detected !== 'application/octet-stream') {
                return $detected;
            }
        } catch (\Throwable) {
            // fallback por extensão
        }
    }
    $ext = strtolower((string) pathinfo($basename, PATHINFO_EXTENSION));

    return match ($ext) {
        'jpg', 'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'svg' => 'image/svg+xml',
        default => 'application/octet-stream',
    };
}

/**
 * Define todas as rotas da aplicação
 * 
 * @param \Slim\App $app Aplicação Slim
 * @param array $controllers Array com todos os controllers instanciados
 * @param \MiniPassageiros\Api\Middleware\SessionAuthMiddleware $sessionAuthMiddleware Middleware de autenticação
 */
function registerRoutes($app, $controllers, $sessionAuthMiddleware) {
    // Rotas de Autenticação (públicas - sem middleware)
    $app->get('/', [$controllers['authController'], 'index']);
    $app->get('/login', [$controllers['authController'], 'login']);
    $app->post('/login', [$controllers['authController'], 'processLogin']); // ✅ COMPLETO COM API
    $app->get('/recuperar-palavra-passe', [$controllers['authController'], 'recuperarPalavraPasse']);
    $app->post('/recuperar-palavra-passe', [$controllers['authController'], 'processRecuperarPalavraPasse']);
    $app->get('/redefinir-palavra-passe', [$controllers['authController'], 'redefinirPalavraPasse']);
    $app->post('/redefinir-palavra-passe', [$controllers['authController'], 'processRedefinirPalavraPasse']);
    $app->get('/logout', [$controllers['authController'], 'logout']);
    $app->get('/cadastro', [$controllers['authController'], 'cadastro']);
    $app->get('/privacidade', [$controllers['suporteController'], 'privacidadePublic']);
    $app->get('/termos', [$controllers['suporteController'], 'termosPublic']);

    // Tela "Quem vai embarcar hoje?" — seleção de perfil-criança (tutor logado).
    // O controller valida internamente a sessão (igual ao AuthController), por isso fica fora de /dash.
    $app->get('/perfis', [$controllers['perfisCriancaController'], 'index']);

    // Activação de perfil-criança — ponte front-PHP → API.
    //
    // O JS de /perfis chama esta rota (em vez de bater directamente em
    // `/api/v1/perfis-crianca/{id}/ativar`) para que o backend PHP consiga
    // actualizar `$_SESSION['user']` para o aluno-real associado ao perfil
    // (com backup do token original do tutor em `$_SESSION['tutor_token']`).
    // Sem este passo, o JWT muda mas a sessão PHP continuaria a ser do tutor
    // — e todos os controllers (sidebar, configurações, etc.) renderizariam
    // dados do tutor.
    $app->post('/perfis/ativar/{id:[0-9]+}', [$controllers['perfisCriancaController'], 'ativar']);

    // "Link mágico" usado nos emails enviados ao tutor (Fase 2 — S1.T3).
    // O email recebe um botão tipo `/perfis/abrir/<usuarios.id do filho>?destino=/dash/atividades/123`.
    // O endpoint:
    //   - Garante login do tutor (redireccionando para /login?next=... se necessário).
    //   - Activa o perfil-criança certo (reutiliza POST /api/v1/perfis-crianca/{id}/ativar).
    //   - Grava o JWT do aluno-real no localStorage do browser.
    //   - Reencaminha para `destino` (sanitizado para evitar open redirect).
    // É o "deep link" que faz o email funcionar como porta de entrada,
    // sem obrigar o tutor a passar manualmente por /perfis.
    $app->get('/perfis/abrir/{id:[0-9]+}', [$controllers['perfisCriancaController'], 'abrir']);

    // Capas de curso gravadas pela API em public/uploads/cursos_capas (URL relativa /uploads/cursos_capas/...)
    $app->get('/uploads/cursos_capas/{filename:[^/\\\\]+}', function (
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface {
        $safeName = basename((string) ($args['filename'] ?? ''));
        if ($safeName === '') {
            throw new HttpNotFoundException($request);
        }
        $uploadRoot = __DIR__ . '/public/uploads/cursos_capas';
        $realBase = realpath($uploadRoot);
        if ($realBase === false) {
            throw new HttpNotFoundException($request);
        }
        $path = $realBase . DIRECTORY_SEPARATOR . $safeName;
        if (!is_file($path)) {
            throw new HttpNotFoundException($request);
        }
        $realFile = realpath($path);
        if ($realFile === false || dirname($realFile) !== $realBase) {
            throw new HttpNotFoundException($request);
        }
        $mime = mpMimeTypeCursoCapa($realFile, $safeName);
        $response->getBody()->write((string) file_get_contents($realFile));

        return $response
            ->withHeader('Content-Type', $mime)
            ->withHeader('Cache-Control', 'public, max-age=3600');
    });

    // Rotas protegidas com prefixo /dash (requerem autenticação)
    $app->group('/dash', function (RouteCollectorProxy $group) use ($controllers) {
        // Rota de Logout (dentro do dash)
        $group->get('/logout', [$controllers['authController'], 'logout']);
        
        // Rotas de Home
        $group->get('/home', [$controllers['homeController'], 'index']); // ⚠️ PARCIAL: Usa API para disciplinas e cursos (continua de onde parou), mas ainda usa JSON para home.json (destaques)

        // 🔧 Preview do modal de progressão de ano (uso interno/teste). Renderiza
        // o MESMO modal/JS de produção, mas com `data-autoshow="0"` para abrir
        // só via botão. O "Confirmar" continua a chamar a API real.
        $group->get('/preview-progressao', [$controllers['homeController'], 'previewProgressao']);

        // Rotas de Professores
        $group->get('/professores', [$controllers['professoresController'], 'index']); // ✅ COMPLETO COM API
        // Professor: meus alunos (rotas dedicadas para evitar ambiguidade com a rota do aluno)
        $group->get('/meus-alunos', [$controllers['professoresController'], 'meusAlunos']);
        $group->get('/meus-alunos/{aluno_id:[0-9]+}', [$controllers['professoresController'], 'alunoPerfil']);
        $group->get('/meus-grupos', [$controllers['professoresController'], 'meusGrupos']);
        $group->get('/meus-grupos/{grupo_id:[0-9]+}', [$controllers['professoresController'], 'grupoPerfil']);
        // Legacy: manter URL antiga e redirecionar
        $group->get('/professores/aluno/{aluno_id:[0-9]+}', [$controllers['professoresController'], 'alunoPerfilLegacy']); // Perfil do aluno (vista professor)
        $group->post('/professores/cancelar-convite', [$controllers['professoresController'], 'cancelarConvite']); // ⚠️ PARCIAL: Método existe mas endpoint da API não implementado (TODO)
        $group->post('/professores/validar-codigo', [$controllers['professoresController'], 'validarCodigo']); // ✅ COMPLETO COM API
        $group->post('/professores/desconectar', [$controllers['professoresController'], 'desconectar']); // ✅ COMPLETO COM API
        $group->post('/professores/aceitar-convite', [$controllers['professoresController'], 'aceitarConvite']); // ⚠️ PARCIAL: Método existe mas endpoint da API não implementado (TODO)

        // Rotas de Atividades
        $group->get('/atividades', [$controllers['atividadesController'], 'index']); // Aluno: lista; professor: redireciona para /dash/percursos-aprendizagem
        $group->get('/percursos-aprendizagem', [$controllers['atividadesController'], 'percursosAprendizagemProfessor']); // Professor: percursos (evita confusão com /dash/atividades do aluno)
        $group->get('/atividades/detalhes/{disciplinaId}/{atividadeId}', [$controllers['atividadesController'], 'detalhes']); // ❌ USA APENAS JSON
        $group->get('/anexos/arquivo/{id}', [$controllers['atividadesController'], 'downloadAnexoArquivo']);

        // Rotas de Respostas
        $group->get('/respostas', [$controllers['respostasController'], 'index']); // Aluno: respostas; professor: redireciona para /dash/minhas-atividades
        $group->get('/minhas-atividades', [$controllers['respostasController'], 'minhasAtividadesProfessor']); // Professor: atividades criadas (evita confusão com «respostas» do aluno)
        $group->post('/respostas/salvar', [$controllers['respostasController'], 'salvar']); // ❌ USA APENAS JSON

        // Rotas de Notificações
        $group->get('/notificacoes', [$controllers['notificacoesController'], 'index']); // ❌ USA APENAS JSON
        $group->post('/notificacoes/marcar-lida', [$controllers['notificacoesController'], 'marcarComoLida']); // ❌ USA APENAS JSON
        $group->post('/notificacoes/marcar-todas-lidas', [$controllers['notificacoesController'], 'marcarTodasComoLidas']); // ❌ USA APENAS JSON
        $group->post('/notificacoes/enviar-email-manual', [$controllers['notificacoesController'], 'enviarEmailManual']); // 🟡 Envio manual sem gatilho automático
        // Convites (aceitar/recusar) via dashboard: chama a API com Bearer token da sessão e redireciona.
        $group->get('/notificacoes/convites/professor/aceitar', [$controllers['notificacoesController'], 'conviteProfessorAceitar']);
        $group->get('/notificacoes/convites/professor/recusar', [$controllers['notificacoesController'], 'conviteProfessorRecusar']);
        $group->get('/notificacoes/convites/aluno/aceitar', [$controllers['notificacoesController'], 'conviteAlunoAceitar']);
        $group->get('/notificacoes/convites/aluno/recusar', [$controllers['notificacoesController'], 'conviteAlunoRecusar']);
        $group->get('/notificacoes/teste-email-crk', [$controllers['notificacoesController'], 'paginaTesteEmailCrk']); // 🔧 Temporário: página de teste de e-mail
        $group->get('/notificacoes/teste-email-crk/enviar', [$controllers['notificacoesController'], 'testeEmailCrk']); // 🔧 Temporário: dispara e-mail de teste
        $group->post('/notificacoes/arquivar', [$controllers['notificacoesController'], 'arquivar']); // 🟡 Soft archive (move para «Arquivadas»)
        $group->post('/notificacoes/desarquivar', [$controllers['notificacoesController'], 'desarquivar']); // 🟡 Reverter soft archive

        // Rotas de Configurações
        $group->get('/configuracoes', [$controllers['configuracoesController'], 'index']); // Perfil/conta: API auth/me; resto ainda JSON

        // Rotas de Disciplinas
        $group->get('/disciplinas/detalhes/{id}', [$controllers['disciplinasController'], 'detalhes']); // ❌ USA APENAS JSON
        $group->post('/disciplinas/atividade/toggle-lista', [$controllers['disciplinasController'], 'toggleNaMinhaLista']); // ❌ USA APENAS JSON

        // Rotas de Pesquisa
        $group->get('/pesquisa/detalhes', [$controllers['pesquisaController'], 'detalhes']); // ❌ USA APENAS JSON

        // Rotas de Ajuda
        $group->get('/ajuda', [$controllers['ajudaController'], 'index']); // ❌ USA APENAS JSON
        $group->get('/reportar-problema', [$controllers['suporteController'], 'reportar']);
        $group->get('/privacidade', [$controllers['suporteController'], 'privacidadeDash']);
        $group->get('/termos', [$controllers['suporteController'], 'termosDash']);

        // Rotas de Aprender / Praticar (URLs distintas; mesma renderização que index)
        $group->get('/aprender', [$controllers['aprenderController'], 'index']); // ❌ USA APENAS JSON
        $group->get('/praticar/{disciplinaId}/{atividadeId}', [$controllers['aprenderController'], 'atividade']);
        $group->get('/aprender/{disciplinaId}/{atividadeId}', [$controllers['aprenderController'], 'atividade']); // ❌ USA APENAS JSON
        $group->post('/aprender/salvar-respostas-exercicios', [$controllers['aprenderController'], 'salvarRespostasExercicios']);
        $group->post('/aprender/marcar-aprender-concluido', [$controllers['aprenderController'], 'marcarAprenderConcluido']);
        $group->get('/aprender/revisao/{disciplinaId}/{atividadeId}', [$controllers['aprenderController'], 'revisao']); // ❌ USA APENAS JSON
        $group->get('/aprender/revisao-fluxo', [$controllers['aprenderController'], 'revisaoFluxo']); // ❌ USA APENAS JSON

        // Rotas de Curso (genérica para todos os cursos)
        $group->get('/curso/{id}', [$controllers['cursoController'], 'index']); // ⚠️ PARCIAL: Usa API para dados do curso (header e progresso), mas ainda usa JSON para atividades e sistema "na minha lista"
        $group->post('/curso/toggle-lista', [$controllers['cursoController'], 'toggleNaMinhaLista']); // ❌ USA APENAS JSON

        // CRM - gestão (atividades e outras entidades)
        $group->get('/crm', [$controllers['crmController'], 'index']);
        $group->post('/crm/atividades-completas', [$controllers['crmController'], 'criarAtividadeCompleta']);

        // Criação de atividade (nova página para usuários)
        $group->get('/criacao-atividade', [$controllers['atividadesController'], 'criacaoAtividade']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/modo-aprender/questionario', [$controllers['atividadesController'], 'criacaoAtividadeEditarModoAprenderQuestionario']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/modo-praticar/questionario', [$controllers['atividadesController'], 'criacaoAtividadeEditarModoPraticarQuestionario']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/modo-praticar/config', [$controllers['atividadesController'], 'criacaoAtividadeEditarModoPraticarConfig']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/basico', [$controllers['atividadesController'], 'criacaoAtividadeEditarBasico']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/conteudo', [$controllers['atividadesController'], 'criacaoAtividadeEditarConteudo']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/revisao', [$controllers['atividadesController'], 'criacaoAtividadeEditarRevisao']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/modo-aprender', [$controllers['atividadesController'], 'criacaoAtividadeEditarModoAprender']);
        $group->get('/criacao-atividade/editar/{id:[0-9]+}/modo-praticar', [$controllers['atividadesController'], 'criacaoAtividadeEditarModoPraticar']);
        $group->get('/criacao-atividade/basico', [$controllers['atividadesController'], 'criacaoAtividadeBasico']);
        $group->get('/criacao-atividade/conteudo', [$controllers['atividadesController'], 'criacaoAtividadeConteudo']);
        $group->get('/criacao-atividade/revisao', [$controllers['atividadesController'], 'criacaoAtividadeRevisao']);
        $group->get('/criacao-atividade/modo-aprender/questionario', [$controllers['atividadesController'], 'criacaoAtividadeModoAprenderQuestionario']);
        $group->get('/criacao-atividade/modo-praticar', [$controllers['atividadesController'], 'criacaoAtividadeModoPraticar']);
        $group->get('/criacao-atividade/modo-praticar/questionario', [$controllers['atividadesController'], 'criacaoAtividadeModoPraticarQuestionario']);
        $group->get('/criacao-atividade/modo-praticar/config', [$controllers['atividadesController'], 'criacaoAtividadeModoPraticarConfig']);
        $group->get('/criacao-atividade/modo-aprender', [$controllers['atividadesController'], 'criacaoAtividadeModoAprender']);
        $group->post('/criacao-atividade/api/atividades', [$controllers['atividadesController'], 'criacaoAtividadeApiCriarAtividade']);
        $group->put('/criacao-atividade/api/atividades/{id:[0-9]+}', [$controllers['atividadesController'], 'criacaoAtividadeApiAtualizarAtividade']);
        $group->get('/criacao-atividade/api/rascunho-resume/{id:[0-9]+}', [$controllers['atividadesController'], 'criacaoAtividadeApiRascunhoResume']);
        $group->get('/criacao-atividade/api/editar-resume/{id:[0-9]+}', [$controllers['atividadesController'], 'criacaoAtividadeApiEditarResume']);
        $group->get('/criacao-atividade/api/exercicios-resume/{id:[0-9]+}', [$controllers['atividadesController'], 'criacaoAtividadeApiExerciciosResume']);
        $group->post('/criacao-atividade/api/exercicios-replace/{id:[0-9]+}', [$controllers['crmController'], 'substituirExerciciosAtividade']);
    })->add($sessionAuthMiddleware); 
}

