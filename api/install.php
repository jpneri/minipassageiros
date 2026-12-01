<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden';
    exit;
}

/**
 * Script de instalação da API Mini Passageiros
 * Execute este arquivo uma vez para configurar o ambiente
 */

require_once __DIR__ . '/vendor/autoload.php';

use MiniPassageiros\Api\Config\App as AppConfig;
use MiniPassageiros\Api\Config\Database;

echo "=== Instalação da API Mini Passageiros ===\n\n";

// Carrega as configurações
AppConfig::loadEnvironment();
AppConfig::setTimezone();

try {
    // Testa a conexão com o banco de dados
    echo "1. Testando conexão com o banco de dados...\n";
    $connection = Database::getConnection();
    echo "✓ Conexão com o banco de dados estabelecida com sucesso!\n\n";

    // Verifica se as tabelas existem
    echo "2. Verificando estrutura do banco de dados...\n";
    $tables = $connection->fetchAllAssociative("SHOW TABLES");
    
    if (empty($tables)) {
        echo "⚠️  Nenhuma tabela encontrada. Certifique-se de executar o script SQL primeiro.\n";
        echo "   Execute: mysql -u root -p < ../mini_passageiros.sql\n\n";
    } else {
        echo "✓ Encontradas " . count($tables) . " tabelas no banco de dados.\n\n";
    }

    // Verifica se o arquivo .env existe
    echo "3. Verificando configurações...\n";
    if (!file_exists(__DIR__ . '/.env')) {
        echo "⚠️  Arquivo .env não encontrado. Crie api/.env com as variáveis de ambiente.\n";
    } else {
        echo "✓ Arquivo .env encontrado.\n";
    }

    // Verifica permissões de diretórios
    echo "\n4. Verificando permissões de diretórios...\n";
    $directories = [
        __DIR__ . '/storage',
        __DIR__ . '/storage/logs',
        __DIR__ . '/storage/uploads'
    ];

    foreach ($directories as $dir) {
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
            echo "✓ Diretório criado: $dir\n";
        } else {
            echo "✓ Diretório existe: $dir\n";
        }
    }

    // Verifica se o JWT_SECRET está configurado
    echo "\n5. Verificando configuração JWT...\n";
    $jwtSecret = $_ENV['JWT_SECRET'] ?? '';
    if (empty($jwtSecret) || $jwtSecret === 'your-super-secret-jwt-key-change-this-in-production') {
        echo "⚠️  JWT_SECRET não configurado ou usando valor padrão.\n";
        echo "   Configure uma chave secreta segura no arquivo .env\n";
    } else {
        echo "✓ JWT_SECRET configurado.\n";
    }

    // Testa uma rota básica
    echo "\n6. Testando API...\n";
    $baseUrl = $_ENV['APP_URL'] ?? '';
    echo "   URL base: $baseUrl\n";
    echo "   Teste manual: curl $baseUrl/health\n";

    echo "\n=== Instalação concluída! ===\n\n";
    echo "Próximos passos:\n";
    echo "1. Configure as variáveis no arquivo .env\n";
    echo "2. Execute o servidor: composer start\n";
    echo "3. Teste a API: curl $baseUrl/health\n";
    echo "4. Registre um usuário: curl -X POST $baseUrl/api/v1/auth/register -H 'Content-Type: application/json' -d '{\"nome_completo\":\"Teste\",\"email\":\"teste@teste.com\",\"senha\":\"SUA_SENHA_FORTE\",\"tipo_usuario\":\"professor\",\"codigo_unico\":\"TEST001\"}'\n\n";

} catch (Exception $e) {
    echo "✗ Erro durante a instalação: " . $e->getMessage() . "\n";
    echo "Verifique:\n";
    echo "- Se o banco de dados está rodando\n";
    echo "- Se as credenciais no .env estão corretas\n";
    echo "- Se o script SQL foi executado\n\n";
    exit(1);
}
