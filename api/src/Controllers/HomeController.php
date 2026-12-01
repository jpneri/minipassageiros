<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Doctrine\DBAL\Connection;
use MiniPassageiros\Api\Config\Database;

class HomeController
{
    private Connection $db;

    public function __construct()
    {
        $this->db = Database::getConnection();
    }

    /**
     * GET /home - Retorna dados da página inicial
     * Retorna estrutura similar ao json/home.json
     * Requer autenticação (token JWT)
     */
    public function obter(Request $request, Response $response): Response
    {
        try {
            $userId = $request->getAttribute('user_id'); // Sempre disponível (rota protegida)

            // Buscar atividades recentes do usuário (continuaOndeParou)
            // Pegar a primeira atividade de cada disciplina (id=1) para corresponder ao JSON original
            $continuaOndeParou = $this->db->fetchAllAssociative(
                'SELECT a.id, a.titulo, a.ano, a.disciplina,
                        d.id as disciplinaId, d.nome as disciplinaNome, 
                        d.cor as corTag, d.cor_borda as corBorda, d.cor_background as backgroundColor
                 FROM atividades a
                 INNER JOIN disciplinas d ON a.disciplina_id = d.id
                 WHERE a.id = 1  -- Pegar apenas a primeira atividade de cada disciplina
                 ORDER BY d.id ASC
                 LIMIT 9'
            );

            // Formatar atividades com cores e informações adicionais
            $atividadesFormatadas = [];
            $idSequencial = 1; // ID único sequencial para corresponder ao JSON
            
            foreach ($continuaOndeParou as $atividade) {
                // Usar cores diretamente do banco de dados
                $corBorda = $atividade['corBorda'] ?? $this->lightenColor($atividade['corTag'], 0.9);
                $backgroundColor = $atividade['backgroundColor'] ?? $this->lightenColor($atividade['corTag'], 0.9);
                $corTag = $atividade['corTag'];

                $atividadesFormatadas[] = [
                    'id' => $idSequencial++, // ID único sequencial
                    'titulo' => $atividade['titulo'],
                    'disciplinaId' => (int) $atividade['disciplinaId'],
                    'disciplina' => $atividade['disciplinaNome'],
                    'ano' => $atividade['ano'],
                    'corBorda' => $corBorda,
                    'corTag' => $corTag,
                    'backgroundColor' => $backgroundColor,
                    'ativo' => true // Por enquanto sempre true, pode ser calculado baseado no progresso
                ];
            }

            // Destaques (mais acedidos por visualizações, recomendados, favoritos)
            $maisAcedidos = $this->buscarMaisAcedidos();
            $destaques = [
                'maisAcedidos' => $maisAcedidos,
                'recomendados' => [
                    [
                        'id' => 1,
                        'titulo' => 'Jogo Explorador da Cidade',
                        'descricao' => 'Uma nova aventura espera no centro da cidade. Consegues completar a missão?'
                    ],
                    [
                        'id' => 2,
                        'titulo' => 'Atividade: Escolhas Verdes',
                        'descricao' => 'Aprende como as tuas escolhas de viagem impactam o ambiente.'
                    ]
                ],
                'favoritosAlunos' => [
                    [
                        'id' => 1,
                        'titulo' => 'Futuros Sustentáveis',
                        'descricao' => null
                    ],
                    [
                        'id' => 2,
                        'titulo' => 'Exploração: Mapa Urbano',
                        'descricao' => null
                    ]
                ]
            ];

            // Se usuário autenticado, buscar favoritos reais
            if ($userId) {
                $favoritosReais = $this->db->fetchAllAssociative(
                    'SELECT a.id, a.titulo, a.descricao
                     FROM atividades a
                     INNER JOIN usuarios_atividades_favoritas uaf 
                        ON a.id = uaf.atividade_id AND a.disciplina_id = uaf.disciplina_id
                     WHERE uaf.usuario_id = ?
                     LIMIT 2',
                    [$userId]
                );

                if (!empty($favoritosReais)) {
                    $destaques['favoritosAlunos'] = array_map(function($fav) {
                        return [
                            'id' => (int) $fav['id'],
                            'titulo' => $fav['titulo'],
                            'descricao' => $fav['descricao']
                        ];
                    }, $favoritosReais);
                }
            }

            $resultado = [
                'continuaOndeParou' => $atividadesFormatadas,
                'destaques' => $destaques
            ];

            return $this->successResponse($response, $resultado);

        } catch (\Exception $e) {
            return $this->errorResponse($response, $e->getMessage(), 500);
        }
    }

    /**
     * Busca os 5 itens mais acedidos (cursos e atividades) por popularidade.
     * Usa LEFT JOIN e COUNT(v.id) AS total_views; popularidade = SUM(total_views).
     * Só retorna itens com pelo menos 5 utilizadores únicos (popularidade >= 5).
     *
     * @return array Lista com titulo, tipo e popularidade (apenas itens com popularidade >= 5)
     */
    private function buscarMaisAcedidos(): array
    {
        try {
            $rows = $this->db->fetchAllAssociative(
                "SELECT 
                    item_nome, 
                    tipo, 
                    item_descricao,
                    item_id,
                    disciplina_id,
                    SUM(total_views) AS popularidade
                FROM (
                    SELECT 
                        c.nome AS item_nome, 
                        'Curso' AS tipo,
                        COALESCE(c.tema, '') AS item_descricao,
                        c.id AS item_id,
                        NULL AS disciplina_id,
                        COUNT(v.id) AS total_views
                    FROM cursos c
                    LEFT JOIN visualizacoes_cursos v ON c.id = v.curso_id
                    WHERE COALESCE(c.eh_rascunho, 0) = 0
                    GROUP BY c.id, c.nome, c.tema

                    UNION ALL

                    SELECT 
                        a.titulo AS item_nome, 
                        'Atividade' AS tipo,
                        COALESCE(a.descricao, a.subtitulo, '') AS item_descricao,
                        a.id AS item_id,
                        a.disciplina_id,
                        COUNT(va.id) AS total_views
                    FROM atividades a
                    LEFT JOIN visualizacoes_atividades va ON a.id = va.atividade_id
                    GROUP BY a.id, a.titulo, a.descricao, a.subtitulo, a.disciplina_id
                ) AS ranking_geral
                GROUP BY item_nome, tipo, item_descricao, item_id, disciplina_id
                HAVING popularidade >= 5
                ORDER BY popularidade DESC
                LIMIT 5"
            );
        } catch (\Exception $e) {
            return [];
        }

        $result = [];
        foreach ($rows as $row) {
            $popularidade = (int) ($row['popularidade'] ?? 0);
            if ($popularidade < 5) {
                continue;
            }
            $itemId = (int) ($row['item_id'] ?? 0);
            $disciplinaId = isset($row['disciplina_id']) && $row['disciplina_id'] !== null ? (int) $row['disciplina_id'] : null;
            
            $result[] = [
                'titulo' => $row['item_nome'] ?? '',
                'descricao' => !empty($row['item_descricao']) ? trim($row['item_descricao']) : null,
                'tipo' => $row['tipo'] ?? '',
                'item_id' => $itemId,
                'disciplina_id' => $disciplinaId,
                'popularidade' => $popularidade,
            ];
        }
        return $result;
    }

    /**
     * Claro uma cor (aumenta o brilho)
     */
    private function lightenColor($hex, $percent)
    {
        // Remove # se presente
        $hex = str_replace('#', '', $hex);
        
        // Converter para RGB
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        
        // Aumentar brilho
        $r = min(255, $r + (255 - $r) * $percent);
        $g = min(255, $g + (255 - $g) * $percent);
        $b = min(255, $b + (255 - $b) * $percent);
        
        // Converter de volta para hex
        return '#' . str_pad(dechex((int)$r), 2, '0', STR_PAD_LEFT) .
                   str_pad(dechex((int)$g), 2, '0', STR_PAD_LEFT) .
                   str_pad(dechex((int)$b), 2, '0', STR_PAD_LEFT);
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
