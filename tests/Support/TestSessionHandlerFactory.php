<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

/**
 * Le gestionnaire de sessions de la production, sur la base de test : le serveur et le nom de base de la connexion de Doctrine.
 */
final class TestSessionHandlerFactory
{
    public static function create(Connection $connection): PdoSessionHandler
    {
        $params = $connection->getParams();

        return new PdoSessionHandler(
            \sprintf('pgsql:host=%s;port=%d;dbname=%s', $params['host'] ?? '', $params['port'] ?? 5432, $params['dbname'] ?? ''),
            ['db_username' => $params['user'] ?? '', 'db_password' => $params['password'] ?? ''],
        );
    }
}
