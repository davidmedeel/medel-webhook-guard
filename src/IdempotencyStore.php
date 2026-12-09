<?php

declare(strict_types=1);

namespace Medel\WebhookGuard;

use PDO;

/**
 * Idempotency store backed by SQLite WAL (with in-memory fallback) to prevent duplicate webhook processing.
 */
final class IdempotencyStore
{
    private ?PDO $pdo = null;

    /** @var array<string,int> */
    private array $memory = [];

    public function __construct(?string $sqlitePath = null)
    {
        if ($sqlitePath !== null && class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            $dir = dirname($sqlitePath);
            if ($sqlitePath !== ':memory:' && !is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }

            $this->pdo = new PDO('sqlite:' . $sqlitePath);
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->exec('PRAGMA journal_mode=WAL; PRAGMA synchronous=NORMAL;');
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS webhook_idempotency (
                    event_id TEXT PRIMARY KEY,
                    expires_at INTEGER NOT NULL
                )'
            );
        }
    }

    /**
     * Atomically claims an event ID. Returns true only on the first unseen delivery within TTL.
     */
    public function claim(string $eventId, int $ttlSeconds = 86400, ?int $now = null): bool
    {
        $now = $now ?? time();
        $expiresAt = $now + $ttlSeconds;

        if ($this->pdo === null) {
            if (isset($this->memory[$eventId]) && $this->memory[$eventId] > $now) {
                return false;
            }
            $this->memory[$eventId] = $expiresAt;
            return true;
        }

        $del = $this->pdo->prepare('DELETE FROM webhook_idempotency WHERE event_id = :id AND expires_at <= :now');
        $del->execute([':id' => $eventId, ':now' => $now]);

        $ins = $this->pdo->prepare('INSERT OR IGNORE INTO webhook_idempotency (event_id, expires_at) VALUES (:id, :exp)');
        $ins->execute([':id' => $eventId, ':exp' => $expiresAt]);

        return $ins->rowCount() === 1;
    }
}
