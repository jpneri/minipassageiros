<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Middleware;

use MiniPassageiros\Api\Auth\JWTService;
use MiniPassageiros\Api\Config\App;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

class SessionAuthMiddleware implements MiddlewareInterface
{
    private function clearSessionAndRedirectToLogin(Request $request): Response
    {
        $currentPath = $request->getUri()->getPath();
        $queryString = $request->getUri()->getQuery();
        $redirectUrl = $currentPath;
        if (!empty($queryString)) {
            $redirectUrl .= '?' . $queryString;
        }

        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params['path'], $params['domain'],
                $params['secure'], $params['httponly']
            );
        }
        session_destroy();

        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['redirect_after_login'] = $redirectUrl;

        $response = new \Slim\Psr7\Response();
        return $response
            ->withStatus(302)
            ->withHeader('Location', '/');
    }

    /**
     * Renova JWT na sessão só quando falta pouco para expirar e ainda dentro
     * do tecto absoluto (max_session_age). Operação leve: no máximo ~2 decode/encode
     * por pedido e só na última meia hora de cada janela de 7 h.
     */
    private function tryRefreshSessionTokens(JWTService $jwtService): void
    {
        $config = App::getConfig();
        $maxAge = (int) ($config['jwt']['max_session_age'] ?? 86400);

        $loginAt = (int) ($_SESSION['login_at'] ?? 0);
        if ($loginAt <= 0) {
            $_SESSION['login_at'] = time();
            $loginAt = (int) $_SESSION['login_at'];
        }

        if ($maxAge > 0 && (time() - $loginAt) >= $maxAge) {
            return;
        }

        $this->refreshTokenIfNearExpiry($jwtService, 'token');

        if (
            isset($_SESSION['tutor_token'])
            && is_string($_SESSION['tutor_token'])
            && $_SESSION['tutor_token'] !== ''
        ) {
            $this->refreshTokenIfNearExpiry($jwtService, 'tutor_token');
        }
    }

    private function refreshTokenIfNearExpiry(JWTService $jwtService, string $sessionKey): void
    {
        $token = (string) ($_SESSION[$sessionKey] ?? '');
        if ($token === '') {
            return;
        }

        try {
            if (!$jwtService->isTokenNearExpiration($token)) {
                return;
            }
            $_SESSION[$sessionKey] = $jwtService->refreshToken($token);
        } catch (\Exception) {
            // validateToken/refresh falhou — o passo seguinte trata o logout.
        }
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        if (!isset($_SESSION['token']) || !isset($_SESSION['user'])) {
            $currentPath = $request->getUri()->getPath();
            $queryString = $request->getUri()->getQuery();
            $redirectUrl = $currentPath;
            if (!empty($queryString)) {
                $redirectUrl .= '?' . $queryString;
            }
            $_SESSION['redirect_after_login'] = $redirectUrl;
            $response = new \Slim\Psr7\Response();
            return $response
                ->withStatus(302)
                ->withHeader('Location', '/');
        }

        $jwtService = new JWTService();

        try {
            $jwtService->validateToken((string) $_SESSION['token']);
        } catch (\Exception $e) {
            return $this->clearSessionAndRedirectToLogin($request);
        }

        $this->tryRefreshSessionTokens($jwtService);

        $request = $request->withAttribute('user', $_SESSION['user']);
        $request = $request->withAttribute('token', $_SESSION['token']);

        return $handler->handle($request);
    }
}
