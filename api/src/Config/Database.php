<?php

declare(strict_types=1);

namespace MiniPassageiros\Api\Config;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use MiniPassageiros\Api\Config\Production;

class Database
{
    private static ?Connection $connection = null;

    /**
     * Obtém a conexão com o banco de dados
     */
    public static function getConnection(): Connection
    {
        if (self::$connection === null) {
            self::$connection = self::createConnection();
        }

        return self::$connection;
    }

    /**
     * Cria uma nova conexão com o banco de dados
     */
    private static function createConnection(): Connection
    {
        // Usa configurações fixas do servidor de produção
        $config = Production::getDatabaseConfig();

        try {
            $conn = DriverManager::getConnection($config);
            self::applyMysqlSessionTimezone($conn);

            return $conn;
        } catch (Exception $e) {
            throw new \RuntimeException('Erro ao conectar com o banco de dados: ' . $e->getMessage());
        }
    }

    /**
     * Offset atual (ex.: -03:00) para SET SESSION time_zone — funciona sem tabelas mysql.time_zone_name.
     */
    private static function timezoneOffsetForMysql(): string
    {
        $cfg = Production::getAppConfig();
        $id = isset($cfg['app']['timezone']) ? trim((string) $cfg['app']['timezone']) : '';
        if ($id === '') {
            return '+00:00';
        }
        try {
            $z = new \DateTimeZone($id);

            return (new \DateTimeImmutable('now', $z))->format('P');
        } catch (\Throwable $e) {
            return '+00:00';
        }
    }

    private static function applyMysqlSessionTimezone(Connection $conn): void
    {
        $off = self::timezoneOffsetForMysql();
        if (!preg_match('#^[+-]\d{2}:\d{2}$#', $off)) {
            return;
        }
        try {
            $conn->executeStatement('SET time_zone = ?', [$off]);
        } catch (\Throwable $e) {
            // Sem privilégio ou servidor restrito: manter time_zone da sessão MySQL.
        }
    }

    /**
     * Fecha a conexão com o banco de dados
     */
    public static function closeConnection(): void
    {
        if (self::$connection !== null) {
            self::$connection->close();
            self::$connection = null;
        }
    }
}
