<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class AjudaController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function index(Request $request, Response $response): Response
    {
        // Carregar dados do JSON
        $jsonPath = __DIR__ . '/../json/ajuda.json';
        
        $perguntas = [];
        if (file_exists($jsonPath)) {
            $jsonContent = file_get_contents($jsonPath);
            $data = json_decode($jsonContent, true);
            
            if ($data && isset($data['perguntas'])) {
                $perguntas = $data['perguntas'];
            }
        }

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        
        $html = $this->twig->render('ajuda/index.html.twig', [
            'activeMenu' => 'home',
            'perguntas' => $perguntas,
            'supportUser' => SuporteController::supportContext(),
            'apiBaseUrl' => SuporteController::resolveApiBaseUrl($request),
            'token' => $_SESSION['token'] ?? '',
        ]);
        $response->getBody()->write($html);
        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}

