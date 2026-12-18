<?php

declare(strict_types=1);

namespace App\Factory;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

/**
 * Фабрика DBAL-подключений для DBAL v4.
 * Парсит DATABASE_URL через DsnParser → передаёт в DriverManager.
 */
final class DbalConnectionFactory
{
    public static function create(string $url): Connection
    {
        $parser = new DsnParser([
            'mysql'      => 'pdo_mysql',
            'mysql2'     => 'pdo_mysql',
            'mariadb'    => 'pdo_mysql',
            'pgsql'      => 'pdo_pgsql',
            'postgresql' => 'pdo_pgsql',
            'postgres'   => 'pdo_pgsql',
            'sqlite'     => 'pdo_sqlite',
        ]);

        $params = $parser->parse($url);

        return DriverManager::getConnection($params);
    }
}
