<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use MiniPassageiros\Api\Auth\AuthService;

class AuthController
{
    private AuthService $authService;

    public function __construct()
    {
        $this->authService = new AuthService();
    }

    /**
     * POST /auth/register - Cadastra um novo usuário
     */
    public function register(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            if (empty($data)) {
                return $this->errorResponse($response, 'Dados não fornecidos', 400);
            }

            $result = $this->authService->register($data);
            
            return $this->successResponse($response, [
                'message' => 'Utilizador registado com sucesso',
                'user' => $result['user'],
                'token' => $result['token']
            ], 201);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * POST /auth/login - Autentica um usuário
     */
    public function login(Request $request, Response $response): Response
    {
        try {
            $data = $request->getParsedBody();
            
            if (empty($data['email']) || empty($data['senha'])) {
                return $this->errorResponse($response, 'Email e senha são obrigatórios', 400);
            }

            $result = $this->authService->login($data['email'], $data['senha']);
            
            return $this->successResponse($response, [
                'message' => 'Login realizado com sucesso',
                'user' => $result['user'],
                'token' => $result['token']
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * GET /auth/me - Retorna os dados do usuário autenticado
     */
    public function me(Request $request, Response $response): Response
    {
        try {
            $user = $request->getAttribute('user');
            
            if (!$user) {
                return $this->errorResponse($response, 'Utilizador não encontrado', 404);
            }

            return $this->successResponse($response, [
                'user' => $user
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * PUT /auth/me - Atualiza os dados do perfil do usuário
     */
    public function updateProfile(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $data = $request->getParsedBody();
            
            if (!$userId) {
                return $this->errorResponse($response, 'Utilizador não autenticado', 401);
            }

            if (empty($data)) {
                return $this->errorResponse($response, 'Nenhum dado fornecido para atualização', 400);
            }

            $updatedUser = $this->authService->updateProfile($userId, $data);
            
            return $this->successResponse($response, [
                'message' => 'Perfil atualizado com sucesso',
                'user' => $updatedUser
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * Cria uma resposta de sucesso
     */
    private function successResponse(Response $response, array $data, int $statusCode = 200): Response
    {
        $response->getBody()->write(json_encode([
            'success' => true,
            'data' => $data
        ]));
        
        return $response
            ->withStatus($statusCode)
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * Cria uma resposta de erro
     */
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
}
