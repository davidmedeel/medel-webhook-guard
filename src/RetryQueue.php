<?php

declare(strict_types=1);

namespace Medel\WebhookGuard;

use PDO;

/**
 * Outbound webhook retry queue backed by SQLite WAL with exponential backoff.
 */
final class RetryQueue
{
    private PDO $pdo;

    public function __construct(string $sqlitePath = ':memory:')
    {
        if ($sqlitePath !== ':memory:') {
            $dir = dirname($sqlitePath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }

        $this->pdo = new PDO('sqlite:' . $sqlitePath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL;');
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS webhook_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                url TEXT NOT NULL,
                payload TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_attempts INTEGER NOT NULL DEFAULT 5,
                next_run_at INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT "pending",
                last_error TEXT DEFAULT NULL
            )'
        );
    }

    public function enqueue(string $url, string $payload, int $maxAttempts = 5, ?int $runAt = null): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO webhook_jobs (url, payload, max_attempts, next_run_at) VALUES (:u, :p, :m, :r)'
        );
        $stmt->execute([
            ':u' => $url,
            ':p' => $payload,
            ':m' => $maxAttempts,
            ':r' => $runAt ?? time(),
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function due(int $limit = 20, ?int $now = null): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM webhook_jobs WHERE status = "pending" AND next_run_at <= :now ORDER BY id ASC LIMIT :lim'
        );
        $stmt->bindValue(':now', $now ?? time(), PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function markSuccess(int $jobId): void
    {
        $stmt = $this->pdo->prepare('UPDATE webhook_jobs SET status = "delivered" WHERE id = :id');
        $stmt->execute([':id' => $jobId]);
    }

    public function markFailure(int $jobId, string $error, int $baseDelaySeconds = 30, ?int $now = null): string
    {
        $now = $now ?? time();
        $stmt = $this->pdo->prepare('SELECT attempts, max_attempts FROM webhook_jobs WHERE id = :id');
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return 'missing';
        }

        $attempts = ((int) $row['attempts']) + 1;
        $max = (int) $row['max_attempts'];
        $status = $attempts >= $max ? 'dead' : 'pending';
        $delay = $baseDelaySeconds * (2 ** max(0, $attempts - 1));

        $upd = $this->pdo->prepare(
            'UPDATE webhook_jobs SET attempts = :a, status = :s, next_run_at = :n, last_error = :e WHERE id = :id'
        );
        $upd->execute([
            ':a' => $attempts,
            ':s' => $status,
            ':n' => $now + $delay,
            ':e' => $error,
            ':id' => $jobId,
        ]);

        return $status;
    }
}
