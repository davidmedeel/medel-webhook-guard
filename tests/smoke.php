<?php

declare(strict_types=1);

require __DIR__ . '/../src/SignatureVerifier.php';
require __DIR__ . '/../src/IdempotencyStore.php';
require __DIR__ . '/../src/RetryQueue.php';

use Medel\WebhookGuard\IdempotencyStore;
use Medel\WebhookGuard\RetryQueue;
use Medel\WebhookGuard\SignatureVerifier;

$pass = 0;
$fail = 0;

$check = static function (string $name, bool $cond) use (&$pass, &$fail): void {
    if ($cond) {
        $pass++;
        echo "  [ok] $name\n";
    } else {
        $fail++;
        echo "  [FAIL] $name\n";
    }
};

$payload = '{"event":"invoice.paid","id":"evt_123"}';
$secret = 'whsec_test_secret';

$sig = SignatureVerifier::sign($payload, $secret);
$check('HMAC signature valid', SignatureVerifier::verifyHmac($payload, $sig, $secret));
$check('HMAC signature rejects tampered payload', !SignatureVerifier::verifyHmac($payload . ' ', $sig, $secret));

$tsSig = SignatureVerifier::sign($payload, $secret, 1000);
$check('timestamped signature valid within tolerance', SignatureVerifier::verifyTimestamped($payload, $tsSig, $secret, 300, 1100));
$check('timestamped signature rejects replay outside window', !SignatureVerifier::verifyTimestamped($payload, $tsSig, $secret, 300, 1500));

$idem = new IdempotencyStore(':memory:');
$check('idempotency accepts first delivery', $idem->claim('evt_123', 60, 1000) === true);
$check('idempotency rejects duplicate delivery', $idem->claim('evt_123', 60, 1010) === false);
$check('idempotency allows after TTL expiry', $idem->claim('evt_123', 60, 1070) === true);

$queue = new RetryQueue(':memory:');
$jobId = $queue->enqueue('https://example.com/hook', $payload, 2, 1000);
$check('retry queue returns due job', count($queue->due(10, 1000)) === 1);
$status1 = $queue->markFailure($jobId, '502 Bad Gateway', 30, 1000);
$check('first failure schedules backoff retry', $status1 === 'pending' && count($queue->due(10, 1010)) === 0 && count($queue->due(10, 1030)) === 1);
$status2 = $queue->markFailure($jobId, '502 Bad Gateway', 30, 1030);
$check('exceeding max attempts marks dead', $status2 === 'dead');

echo "\nPassed: $pass, Failed: $fail\n";
exit($fail > 0 ? 1 : 0);
