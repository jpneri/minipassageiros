<?php

declare(strict_types=1);

ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/storage/logs/php-errors.log');

use Slim\Factory\AppFactory;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use MiniPassageiros\Api\Config\Database;
use MiniPassageiros\Api\Helpers\NotificacaoHelper;
use MiniPassageiros\Controllers\AuthController;
use MiniPassageiros\Controllers\HomeController;
use MiniPassageiros\Controllers\ProfessoresController;
use MiniPassageiros\Controllers\AtividadesController;
use MiniPassageiros\Controllers\RespostasController;
use MiniPassageiros\Controllers\NotificacoesController;
use MiniPassageiros\Controllers\ConfiguracoesController;
use MiniPassageiros\Controllers\DisciplinasController;
use MiniPassageiros\Controllers\PesquisaController;
use MiniPassageiros\Controllers\AjudaController;
use MiniPassageiros\Controllers\SuporteController;
use MiniPassageiros\Controllers\AprenderController;
use MiniPassageiros\Controllers\RegrasSegurancaController;
use MiniPassageiros\Controllers\CursoController;
use MiniPassageiros\Controllers\MatematicaController;
use MiniPassageiros\Controllers\CrmController;
use MiniPassageiros\Controllers\PerfisCriancaController;
use MiniPassageiros\Api\Middleware\SessionAuthMiddleware;

try {
    require_once __DIR__ . '/vendor/autoload.php';
} catch (Exception $e) {
    echo "<h2>ERRO AO INICIALIZAR:</h2>";
    echo "<pre>" . $e->getMessage() . "</pre>";
    exit(1);
}

// Alinha relógio PHP ao fuso da config (igual à API) — necessário para «tempo relativo» das notificações, etc.
\MiniPassageiros\Api\Config\App::loadEnvironment();
\MiniPassageiros\Api\Config\App::setTimezone();
\MiniPassageiros\Api\Config\App::setErrorHandling();
\MiniPassageiros\Api\Config\App::configureSession();

// URL pública base (definida no .env do servidor): APP_URL
if (!defined('MP_APP_URL')) {
    define('MP_APP_URL', rtrim((string) (getenv('APP_URL') ?: ($_ENV['APP_URL'] ?? '')), '/'));
}

// Cria a aplicação Slim
$app = AppFactory::create();

// Configura o Twig
$loader = new FilesystemLoader(__DIR__ . '/templates');
$twig = new Environment($loader, [
    'cache' => false, // Desabilita cache para desenvolvimento
    'debug' => true
]);

// Registra função customizada do Twig para obter ícones de notificações
$twig->addFunction(new TwigFunction('obterIconeSvg', function ($categoria, $tipo, $vistaProfessor = false) {
    return NotificacaoHelper::obterIconeSvg($categoria, $tipo, (bool) $vistaProfessor);
}, ['is_safe' => ['html']]));

// Filtro: formata ano letivo (1a, 2a, 3a, 4a, 5, 5º, 6º…) -> 1º ano, 2º ano, 3º ano, 4º ano, 5º ano, 6º ano…
$twig->addFilter(new TwigFilter('formatar_ano', function($val) {
    if ($val === null || $val === '') return $val;
    $s = is_string($val) ? trim($val) : (string) $val;
    if ($s === '') return $val;
    if (preg_match('/^(\d{1,2})/', $s, $m)) {
        $n = (int) $m[1];
        if ($n >= 1 && $n <= 12) return $n . 'º ano';
    }
    return $val;
}));

// Tipo de utilizador no painel (sessão), para Twig: sidebar por papel, etc. Fallback seguro = aluno.
$twig->addFunction(new TwigFunction('painel_tipo_usuario', static function (): string {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $tipo = strtolower((string) (($_SESSION['user']['tipo_usuario'] ?? '') ?: ''));
    if ($tipo === '') {
        return 'aluno';
    }
    return $tipo;
}));

/**
 * Fase 2 — devolve à Twig os metadados Tutor+filhos da sessão actual.
 *
 * Estrutura:
 *   [
 *     'tutor'         => array|null,  // dados do tutor-pai (id, nome, email)
 *                                     // quando o user em sessão é aluno-criança
 *     'perfil'        => array|null,  // linha de perfis_crianca
 *     'perfis_irmaos' => array,       // lista de perfis-irmãos para o switcher
 *                                     // [{perfil_id, aluno_id, nome, avatar,
 *                                     //   notificacoes_nao_lidas, eh_atual}, ...]
 *   ]
 *
 * Usar em templates assim:
 *   {% set meta = painel_user_meta() %}
 *   {% if meta.perfis_irmaos|length > 1 %}
 *     {# render switcher com avatares dos outros irmãos #}
 *   {% endif %}
 *
 * Devolve struct vazia para utilizadores não geridos por tutor.
 */
$twig->addFunction(new TwigFunction('painel_user_meta', static function (): array {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $u = $_SESSION['user'] ?? [];
    if (!is_array($u)) {
        return ['tutor' => null, 'perfil' => null, 'perfis_irmaos' => []];
    }
    return [
        'tutor' => is_array($u['_tutor'] ?? null) ? $u['_tutor'] : null,
        'perfil' => is_array($u['_perfil'] ?? null) ? $u['_perfil'] : null,
        'perfis_irmaos' => is_array($u['_perfis_irmaos'] ?? null) ? $u['_perfis_irmaos'] : [],
    ];
}));

// JWT actual da sessão PHP (para sincronizar localStorage no painel).
$twig->addFunction(new TwigFunction('session_api_token', static function (): string {
    if (session_status() === PHP_SESSION_NONE) {
        return '';
    }

    return (string) ($_SESSION['token'] ?? '');
}));

// Adiciona middleware de parsing JSON
$app->addBodyParsingMiddleware();

// Middleware de autenticação baseado em sessão
$sessionAuthMiddleware = new SessionAuthMiddleware();

// Conexão com a base de dados (para notificações e outros dados dinâmicos)
$db = Database::getConnection();

// Instancia os controllers
$authController = new AuthController($twig);
$homeController = new HomeController($twig);
$professoresController = new ProfessoresController($twig);
$atividadesController = new AtividadesController($twig);
$respostasController = new RespostasController($twig, $db);
$notificacoesController = new NotificacoesController($twig, $db);
$configuracoesController = new ConfiguracoesController($twig);
$disciplinasController = new DisciplinasController($twig);
$pesquisaController = new PesquisaController($twig);
$ajudaController = new AjudaController($twig);
$suporteController = new SuporteController($twig);
$aprenderController = new AprenderController($twig);
$regrasSegurancaController = new RegrasSegurancaController($twig);
$cursoController = new CursoController($twig);
$matematicaController = new MatematicaController($twig);
$crmController = new CrmController($twig, $db);
$perfisCriancaController = new PerfisCriancaController($twig);

// Retorna os objetos necessários
return [
    'app' => $app,
    'twig' => $twig,
    'db' => $db,
    'sessionAuthMiddleware' => $sessionAuthMiddleware,
    'authController' => $authController,
    'homeController' => $homeController,
    'professoresController' => $professoresController,
    'atividadesController' => $atividadesController,
    'respostasController' => $respostasController,
    'notificacoesController' => $notificacoesController,
    'configuracoesController' => $configuracoesController,
    'disciplinasController' => $disciplinasController,
    'pesquisaController' => $pesquisaController,
    'ajudaController' => $ajudaController,
    'suporteController' => $suporteController,
    'aprenderController' => $aprenderController,
    'regrasSegurancaController' => $regrasSegurancaController,
    'cursoController' => $cursoController,
    'matematicaController' => $matematicaController,
    'crmController' => $crmController,
    'perfisCriancaController' => $perfisCriancaController,
];

