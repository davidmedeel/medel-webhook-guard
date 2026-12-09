<div align="center">

# 🔐 medel/webhook-guard

**Zero-dependency PHP 8.1+ Webhook Security & Reliability SDK.**

HMAC-SHA256 verification, replay protection, SQLite WAL idempotency deduplication, and exponential backoff retry queues.

[![CI](https://github.com/davidmedeel/medel-webhook-guard/actions/workflows/ci.yml/badge.svg)](https://github.com/davidmedeel/medel-webhook-guard/actions/workflows/ci.yml)
[![License: MIT](https://img.shields.io/badge/License-MIT-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-8.1%2B-777BB4.svg)](https://www.php.net/)
[![Zero Dependencies](https://img.shields.io/badge/Dependencies-0-10b981.svg)](#)

</div>

---

## ✨ Why medel/webhook-guard

Webhooks fail silently, arrive twice, or get replayed by attackers. `medel/webhook-guard` handles the three pillars of webhook engineering with **zero external dependencies**:

- **Constant-Time Signature Verification:** Supports standard `sha256=...` headers (GitHub, Shopify) and timestamped `t=...,v1=...` replay-protected signatures (Stripe-style).
- **Atomic Idempotency Store:** Backed by SQLite WAL (with in-memory fallback) so duplicate deliveries are safely ignored.
- **Exponential Backoff Retry Queue:** Persistent SQLite WAL job queue for outbound webhooks in SaaS, n8n, and Make automation pipelines.

---

## 📦 Installation

```bash
composer require medel/webhook-guard
```

---

## 🚀 Quick Start

### 1. Verify incoming webhook + prevent duplicates

```php
use Medel\WebhookGuard\IdempotencyStore;
use Medel\WebhookGuard\SignatureVerifier;

$payload = file_get_contents('php://input');
$header = $_SERVER['HTTP_X_SIGNATURE'] ?? '';

if (!SignatureVerifier::verifyTimestamped($payload, $header, $secret, toleranceSeconds: 300)) {
    http_response_code(401);
    exit('Invalid signature');
}

$store = new IdempotencyStore(__DIR__ . '/storage/webhooks.sqlite');
if (!$store->claim($eventId, ttlSeconds: 86400)) {
    http_response_code(200);
    exit('Already processed');
}
```

### 2. Outbound retry queue with exponential backoff

```php
use Medel\WebhookGuard\RetryQueue;

$queue = new RetryQueue(__DIR__ . '/storage/queue.sqlite');
$jobId = $queue->enqueue('https://client.app/webhook', json_encode(['ok' => true]), maxAttempts: 5);

foreach ($queue->due(20) as $job) {
    // Dispatch HTTP request...
    $queue->markSuccess((int) $job['id']);
}
```

---

## 🧪 Running Tests

```bash
php tests/smoke.php
```

---

## 📄 License

MIT License — Built by [David Medel](https://davidmedel.es) ([Medel Platforms](https://medel.es)).
