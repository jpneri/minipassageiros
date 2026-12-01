<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use MiniPassageiros\Api\Auth\JWTService;

class AuthMiddleware implements MiddlewareInterface
{
    private JWTService $jwtService;

    public function __construct()
    {
        $this->jwtService = new JWTService();
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $authorizationHeader = $request->getHeaderLine('Authorization');
        
        if (empty($authorizationHeader)) {
            return $this->createErrorResponse('Token de autorização não fornecido', 401);
        }

        $token = $this->jwtService->extractTokenFromHeader($authorizationHeader);
        
        if (!$token) {
            return $this->createErrorResponse('Formato de token inválido', 401);
        }

        try {
            $decoded = $this->jwtService->validateToken($token);
            $userData = $decoded['data'] ?? [];
            
            // Adiciona os dados do usuário à requisição
            $request = $request->withAttribute('user', $userData);
            $request = $request->withAttribute('user_id', $userData['user_id']);
            $request = $request->withAttribute('tipo_usuario', $userData['tipo_usuario']);
            
            return $handler->handle($request);
            
        } catch (\Exception $e) {
            return $this->createErrorResponse($e->getMessage(), 401);
        }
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
