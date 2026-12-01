<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

class RoleMiddleware implements MiddlewareInterface
{
    private array $allowedRoles;

    public function __construct(array $allowedRoles)
    {
        $this->allowedRoles = $allowedRoles;
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $userRole = $request->getAttribute('tipo_usuario');
        
        if (!$userRole) {
            return $this->createErrorResponse('Utilizador não autenticado', 401);
        }

        if (!in_array($userRole, $this->allowedRoles)) {
            return $this->createErrorResponse('Acesso negado. Permissão insuficiente.', 403);
        }

        return $handler->handle($request);
    }

    private function createErrorResponse(string $message, int $statusCode): Response
    {
        $response = new \Slim\Psr7\Response($statusCode);
        $response->getBody()->write(json_encode([
            'error' => true,
            'message' => $message,
            'code' => $statusCode
        ]));
        
        return $response->withHeader('Content-Type', 'application/json');
    }
}
