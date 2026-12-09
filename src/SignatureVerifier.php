<?php

declare(strict_types=1);

namespace Medel\WebhookGuard;

/**
 * Constant-time HMAC-SHA256 signature verification with optional timestamp replay protection.
 */
final class SignatureVerifier
{
    public static function sign(string $payload, string $secret, ?int $timestamp = null): string
    {
        if ($timestamp !== null) {
            $mac = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);
            return "t=$timestamp,v1=$mac";
        }

        return 'sha256=' . hash_hmac('sha256', $payload, $secret);
    }

    public static function verifyHmac(string $payload, string $header, string $secret): bool
    {
        $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
        $normalized = str_starts_with($header, 'sha256=') ? $header : 'sha256=' . $header;

        return hash_equals($expected, $normalized);
    }

    public static function verifyTimestamped(
        string $payload,
        string $header,
        string $secret,
        int $toleranceSeconds = 300,
        ?int $now = null
    ): bool {
        $now = $now ?? time();
        $timestamp = null;
        $sig = null;

        foreach (explode(',', $header) as $part) {
            $kv = explode('=', trim($part), 2);
            if (count($kv) !== 2) {
                continue;
            }
            if ($kv[0] === 't') {
                $timestamp = ctype_digit($kv[1]) ? (int) $kv[1] : null;
            } elseif ($kv[0] === 'v1') {
                $sig = $kv[1];
            }
        }

        if ($timestamp === null || $sig === null) {
            return false;
        }

        if (abs($now - $timestamp) > $toleranceSeconds) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $payload, $secret);

        return hash_equals($expected, $sig);
    }
}
