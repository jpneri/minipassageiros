<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use MiniPassageiros\Api\Config\App;

class CorsMiddleware implements MiddlewareInterface
{
    public function process(Request $request, RequestHandler $handler): Response
    {
        $config = App::getConfig();
        $corsConfig = $config['cors'];
        $origin = $request->getHeaderLine('Origin');
        $allowedOrigins = $corsConfig['allowed_origins'] ?? [];

        $response = $handler->handle($request);

        $allowOrigin = null;
        if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
            $allowOrigin = $origin;
        } elseif (in_array('*', $allowedOrigins, true) && $origin === '') {
            $allowOrigin = '*';
        } elseif (in_array('*', $allowedOrigins, true) && !empty($allowedOrigins)) {
            // Wildcard explícito em desenvolvimento
            $allowOrigin = '*';
        }

        if ($allowOrigin !== null) {
            $response = $response->withHeader('Access-Control-Allow-Origin', $allowOrigin);
            if ($allowOrigin !== '*') {
                $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
            }
        }

        $response = $response->withHeader('Access-Control-Allow-Methods', implode(', ', $corsConfig['allowed_methods']));
        $response = $response->withHeader('Access-Control-Allow-Headers', implode(', ', $corsConfig['allowed_headers']));
        $response = $response->withHeader('Access-Control-Max-Age', '86400');

        if ($request->getMethod() === 'OPTIONS') {
            return $response->withStatus(204);
        }

        return $response;
    }
}
