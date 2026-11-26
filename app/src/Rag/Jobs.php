<?php

declare(strict_types=1);

namespace Rapord\Rag;

use Rapord\Core\Database;

/**
 * PostgreSQL-backed queue. No Redis/Beanstalk: a single worker claims jobs with
 * `FOR UPDATE SKIP LOCKED`, so scaling is just running another worker.
 */
final class Jobs
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function push(string $type, array $payload, int $delaySeconds = 0): int
    {
        $row = $this->db->insertReturning(
            'INSERT INTO jobs (type, payload, available_at)
             VALUES (:type, CAST(:payload AS jsonb), now() + make_interval(secs => :delay))
             RETURNING id',
            [
                'type' => $type,
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'delay' => $delaySeconds,
            ],
        );

        return (int) $row['id'];
    }

    /**
     * @return array{id:int, type:string, payload:array<string, mixed>, attempts:int}|null
     */
    public function reserve(): ?array
    {
        return $this->db->transaction(function (): ?array {
            $row = $this->db->first(
                "SELECT id, type, payload, attempts FROM jobs
                 WHERE status = 'pending' AND available_at <= now()
                 ORDER BY available_at ASC, id ASC
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED",
            );
            if ($row === false) {
                return null;
            }
            $this->db->execute(
                "UPDATE jobs SET status = 'reserved', reserved_at = now(), attempts = attempts + 1 WHERE id = :id",
                ['id' => $row['id']],
            );

            return [
                'id' => (int) $row['id'],
                'type' => (string) $row['type'],
                'payload' => json_decode((string) $row['payload'], true) ?: [],
                'attempts' => (int) $row['attempts'],
            ];
        });
    }

    public function complete(int $id): void
    {
        $this->db->execute(
            "UPDATE jobs SET status = 'done', finished_at = now(), error = NULL WHERE id = :id",
            ['id' => $id],
        );
    }

    public function fail(int $id, string $error, int $delaySeconds, bool $final): void
    {
        $this->db->execute(
            'UPDATE jobs
             SET status = :status, error = :error, reserved_at = NULL,
                 available_at = now() + make_interval(secs => :delay), finished_at = CASE WHEN :final_then THEN now() ELSE NULL END
             WHERE id = :id',
            [
                'id' => $id,
                'status' => $final ? 'failed' : 'pending',
                'error' => mb_substr($error, 0, 2000),
                'delay' => $delaySeconds,
                'final_then' => $final ? 1 : 0,
            ],
        );
    }

    public function releaseStale(int $seconds = 1800): int
    {
        $statement = $this->db->execute(
            "UPDATE jobs SET status = 'pending', reserved_at = NULL
             WHERE status = 'reserved' AND reserved_at < now() - make_interval(secs => :seconds)",
            ['seconds' => $seconds],
        );

        return $statement->rowCount();
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $rows = $this->db->execute('SELECT status, count(*) AS total FROM jobs GROUP BY status')->fetchAll(\PDO::FETCH_ASSOC);
        $stats = ['pending' => 0, 'reserved' => 0, 'done' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $stats[(string) $row['status']] = (int) $row['total'];
        }

        return $stats;
    }
}
