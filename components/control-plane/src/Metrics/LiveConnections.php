<?php

declare(strict_types=1);

namespace App\Metrics;

use App\Api\ProblemException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Ulid;

/** Open live streams per user (at most 3, `429 metrics.live_limit`), kept in the database because every stream is a PHP worker of its own. */
final readonly class LiveConnections
{
    public const LIMIT = 3;
    /** A stream that did not touch its row for this long is dead (crashed worker, closed browser) */
    private const STALE = 60;

    public function __construct(private Connection $db)
    {
    }

    /** @throws ProblemException 429 metrics.live_limit */
    public function acquire(string $userId): string
    {
        $this->db->executeStatement('DELETE FROM metric_live_connections WHERE touched_at < ?', [time() - self::STALE], [ParameterType::INTEGER]);
        $id = (string) new Ulid();
        // one statement: the row is only inserted while the user has fewer than LIMIT streams
        $inserted = $this->db->executeStatement(
            'INSERT INTO metric_live_connections (id, user_id, touched_at) SELECT ?, ?, ? WHERE (SELECT COUNT(*) FROM metric_live_connections WHERE user_id = ?) < ?',
            [$id, $userId, time(), $userId, self::LIMIT],
            [2 => ParameterType::INTEGER, 4 => ParameterType::INTEGER], // a bound string would compare greater than any number in SQLite
        );
        $inserted === 1 || throw new ProblemException(429, 'metrics.live_limit', ['limit' => self::LIMIT, 'retryAfter' => 5]);

        return $id;
    }

    public function touch(string $id): void
    {
        $this->db->executeStatement('UPDATE metric_live_connections SET touched_at = ? WHERE id = ?', [time(), $id], [ParameterType::INTEGER]);
    }

    public function release(string $id): void
    {
        $this->db->executeStatement('DELETE FROM metric_live_connections WHERE id = ?', [$id]);
    }
}
