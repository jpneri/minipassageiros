<?php

declare(strict_types=1);

use Psr\Http\Message\ResponseInterface;
use Slim\Exception\HttpNotFoundException;
use Twig\Environment;

// Carrega o bootstrap da aplicação
$bootstrap = require_once __DIR__ . '/bootstrap.php';

// Extrai os objetos do bootstrap
$app = $bootstrap['app'];
/** @var Environment $twig */
$twig = $bootstrap['twig'];
$sessionAuthMiddleware = $bootstrap['sessionAuthMiddleware'];
$controllers = [
    'authController' => $bootstrap['authController'],
    'homeController' => $bootstrap['homeController'],
    'professoresController' => $bootstrap['professoresController'],
    'atividadesController' => $bootstrap['atividadesController'],
    'respostasController' => $bootstrap['respostasController'],
    'notificacoesController' => $bootstrap['notificacoesController'],
    'configuracoesController' => $bootstrap['configuracoesController'],
    'disciplinasController' => $bootstrap['disciplinasController'],
    'pesquisaController' => $bootstrap['pesquisaController'],
    'ajudaController' => $bootstrap['ajudaController'],
    'suporteController' => $bootstrap['suporteController'],
    'aprenderController' => $bootstrap['aprenderController'],
    'regrasSegurancaController' => $bootstrap['regrasSegurancaController'],
    'cursoController' => $bootstrap['cursoController'],
    'matematicaController' => $bootstrap['matematicaController'],
    'crmController' => $bootstrap['crmController'],
    'perfisCriancaController' => $bootstrap['perfisCriancaController'],
];

// Carrega e registra as rotas
require_once __DIR__ . '/routes.php';
registerRoutes($app, $controllers, $sessionAuthMiddleware);

// Adiciona middleware de tratamento de erros
$errorMiddleware = $app->addErrorMiddleware((bool) (\MiniPassageiros\Api\Config\App::getConfig()['app']['debug'] ?? false), true, true);
$errorMiddleware->setErrorHandler(
    HttpNotFoundException::class,
    function (
        $request,
        \Throwable $exception,
        bool $displayErrorDetails,
        bool $logErrors,
        bool $logErrorDetails
    ) use ($twig, $app): ResponseInterface {
        $html = $twig->render('errors/404.html.twig');
        $response = $app->getResponseFactory()->createResponse(404);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    },
    true
);

// Executa a aplicação
$app->run();
