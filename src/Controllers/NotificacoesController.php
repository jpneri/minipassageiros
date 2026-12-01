<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class NotificacoesController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /notificacoes - Lista as notificações do usuário autenticado
     */
    public function listar(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');
            $queryParams = $request->getQueryParams();

            $sql = "
                SELECT * FROM notificacoes 
                WHERE destinatario_id = ?
            ";

            $params = [$userId];

            // Filtro por status de leitura
            if (isset($queryParams['lida'])) {
                $lida = filter_var($queryParams['lida'], FILTER_VALIDATE_BOOLEAN);
                $sql .= " AND lida = ?";
                $params[] = $lida ? 1 : 0;
            }

            // Filtro por tipo de notificação
            if (!empty($queryParams['tipo'])) {
                $sql .= " AND tipo_notificacao = ?";
                $params[] = $queryParams['tipo'];
            }

            $sql .= " ORDER BY criado_em DESC";

            // Paginação
            $page = (int) ($queryParams['page'] ?? 1);
            $limit = (int) ($queryParams['limit'] ?? 20);
            $offset = ($page - 1) * $limit;

            $sql .= " LIMIT ? OFFSET ?";
            $params[] = $limit;
            $params[] = $offset;

            $notificacoes = $this->db->fetchAllAssociative($sql, $params);

            // Conta total de notificações não lidas
            $totalNaoLidas = $this->db->fetchOne(
                'SELECT COUNT(*) FROM notificacoes WHERE destinatario_id = ? AND lida = 0',
                [$userId]
            );

            return $this->successResponse($response, [
                'notificacoes' => $notificacoes,
                'total_nao_lidas' => (int) $totalNaoLidas,
                'pagination' => [
                    'page' => $page,
                    'limit' => $limit
                ]
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * POST /notificacoes/marcar-como-lidas - Marca todas as notificações como lidas
     */
    public function marcarComoLidas(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id');

            $this->db->update('notificacoes', 
                ['lida' => true], 
                ['destinatario_id' => $userId, 'lida' => false]
            );

            $afetadas = $this->db->rowCount();

            return $this->successResponse($response, [
                'message' => "{$afetadas} notificações marcadas como lidas"
            ]);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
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
