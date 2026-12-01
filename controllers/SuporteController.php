<?php

declare(strict_types=1);

namespace MiniPassageiros\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Twig\Environment;

class SuporteController
{
    private Environment $twig;

    public function __construct(Environment $twig)
    {
        $this->twig = $twig;
    }

    public function reportar(Request $request, Response $response): Response
    {
        $referer = $request->getHeaderLine('Referer');
        $target = '/dash/configuracoes?reportar=1';

        if ($referer !== '') {
            if (str_contains($referer, '/dash/ajuda')) {
                $target = '/dash/ajuda?reportar=1';
            } elseif (str_contains($referer, '/dash/privacidade')) {
                $target = '/dash/privacidade?reportar=1';
            } elseif (str_contains($referer, '/dash/termos')) {
                $target = '/dash/termos?reportar=1';
            }
        }

        return $response
            ->withHeader('Location', $target)
            ->withStatus(302);
    }

    /**
     * @return array{email: string, tipo: string, nome: string}
     */
    public static function supportContext(): array
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
            return ['email' => '', 'tipo' => 'Utilizador', 'nome' => ''];
        }

        $user = $_SESSION['user'];
        $tipo = strtolower(trim((string) ($user['tipo_usuario'] ?? '')));
        $tipoLabel = match ($tipo) {
            'professor' => 'Professor',
            'tutor' => 'Tutor',
            'aluno', 'estudante' => 'Aluno',
            default => $tipo !== '' ? ucfirst($tipo) : 'Utilizador',
        };

        return [
            'email' => trim((string) ($user['email'] ?? '')),
            'tipo' => $tipoLabel,
            'nome' => trim((string) ($user['nome_completo'] ?? '')),
        ];
    }

    public static function resolveApiBaseUrl(Request $request): string
    {
        $apiBase = trim((string) (getenv('API_BASE_URL') ?: ($_ENV['API_BASE_URL'] ?? '')));
        if ($apiBase === '') {
            $uri = $request->getUri();
            $scheme = $uri->getScheme() ?: (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http');
            $authority = $uri->getAuthority();
            if ($authority === '') {
                $authority = $_SERVER['HTTP_HOST'] ?? '';
            }
            $apiBase = $scheme . '://' . $authority;
        }

        return rtrim($apiBase, '/');
    }

    public function privacidadeDash(Request $request, Response $response): Response
    {
        return $this->renderLegal($response, 'privacidade', 'dash', $request);
    }

    public function termosDash(Request $request, Response $response): Response
    {
        return $this->renderLegal($response, 'termos', 'dash', $request);
    }

    public function privacidadePublic(Request $request, Response $response): Response
    {
        return $this->renderLegal($response, 'privacidade', 'public', $request);
    }

    public function termosPublic(Request $request, Response $response): Response
    {
        return $this->renderLegal($response, 'termos', 'public', $request);
    }

    private function renderLegal(Response $response, string $docKey, string $layout, Request $request): Response
    {
        $doc = $this->loadJsonDoc($docKey);
        $isPrivacidade = $docKey === 'privacidade';

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        return $this->render($response, $isPrivacidade ? 'suporte/privacidade.html.twig' : 'suporte/termos.html.twig', [
            'activeMenu' => 'home',
            'layout' => $layout,
            'backUrl' => $layout === 'dash' ? '/dash/configuracoes' : '/login',
            'backLabel' => $layout === 'dash' ? 'Voltar às Configurações' : 'Voltar ao login',
            'doc' => $doc,
            'secoes' => $doc['secoes'] ?? [],
            'atualizadoEm' => $doc['atualizadoEm'] ?? '',
            'docTitulo' => $doc['titulo'] ?? ($isPrivacidade ? 'Política de Privacidade' : 'Termos de Uso'),
            'docSubtitulo' => $doc['subtitulo'] ?? '',
            'docIcone' => $doc['icone'] ?? ($isPrivacidade ? 'fa-shield-alt' : 'fa-file-contract'),
            'docLinkRelacionado' => $isPrivacidade
                ? ['url' => $layout === 'dash' ? '/dash/termos' : '/termos', 'label' => 'Termos de Uso']
                : ['url' => $layout === 'dash' ? '/dash/privacidade' : '/privacidade', 'label' => 'Política de Privacidade'],
            'supportUser' => $layout === 'dash' ? self::supportContext() : ['email' => '', 'tipo' => 'Utilizador', 'nome' => ''],
            'docKey' => $docKey,
            'docPage' => true,
            'apiBaseUrl' => $layout === 'dash' ? self::resolveApiBaseUrl($request) : '',
            'token' => $layout === 'dash' ? ($_SESSION['token'] ?? '') : '',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function loadJsonDoc(string $key): array
    {
        $jsonPath = __DIR__ . '/../json/' . $key . '.json';
        if (!file_exists($jsonPath)) {
            return ['secoes' => []];
        }

        $data = json_decode((string) file_get_contents($jsonPath), true);

        return is_array($data) ? $data : ['secoes' => []];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(Response $response, string $template, array $data): Response
    {
        $html = $this->twig->render($template, $data);
        $response->getBody()->write($html);

        return $response->withHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
