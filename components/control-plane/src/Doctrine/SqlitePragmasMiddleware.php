<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * SQLite (dev stack and tests) is shared by the PHP server, the Messenger worker and the timers. Without a busy timeout a
 * write that meets another process's lock fails at once with "database is locked" (found on the real host: the AI
 * assistant answered, then saving the usage failed and the panel showed "Interner Fehler"). WAL lets readers run during
 * a write. PostgreSQL (production) is not touched.
 */
#[AsMiddleware]
final class SqlitePragmasMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                if (str_contains((string) ($params['driver'] ?? ''), 'sqlite') || isset($params['path'])) {
                    $connection->exec('PRAGMA busy_timeout = 15000');
                    if (($params['memory'] ?? false) !== true && ($params['path'] ?? '') !== ':memory:') {
                        $connection->exec('PRAGMA journal_mode = WAL');
                    }
                }

                return $connection;
            }
        };
    }
}
