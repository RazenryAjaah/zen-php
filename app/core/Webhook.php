<?php

namespace App\Core;

/**
 * Signed Webhook Sender & Verifier (HMAC-SHA256 + Anti-Replay Timestamp, Stripe-style `t=<ts>,v1=<sig>`).
 *
 * Outgoing:
 *   Webhook::send('https://partner.app/hook', 'order.paid', ['id' => 99], $secret);
 *
 * Incoming verification:
 *   if (!Webhook::verify($rawBody, $request->header('X-Zen-Signature'), $secret)) { abort(401); }
 */
class Webhook
{
    /**
     * Sign a raw payload string with a Unix timestamp and HMAC-SHA256 secret.
     */
    public static function sign(string $payload, string $secret, ?int $timestamp = null): string
    {
        $ts = $timestamp ?? time();
        $sig = hash_hmac('sha256', "{$ts}.{$payload}", $secret);
        return "t={$ts},v1={$sig}";
    }

    /**
     * Verify an incoming `X-Zen-Signature` header in constant time with replay-window enforcement.
     */
    public static function verify(
        string $payload,
        ?string $signatureHeader,
        string $secret,
        ?int $toleranceSeconds = null,
        ?int $now = null
    ): bool {
        if ($signatureHeader === null || trim($signatureHeader) === '' || $secret === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $signatureHeader) as $segment) {
            $kv = explode('=', trim($segment), 2);
            if (count($kv) === 2) {
                $parts[trim($kv[0])] = trim($kv[1]);
            }
        }

        if (!isset($parts['t'], $parts['v1']) || !ctype_digit($parts['t'])) {
            return false;
        }

        $timestamp = (int) $parts['t'];
        $currentTime = $now ?? time();
        $tolerance = $toleranceSeconds ?? (int) Config::get('api.webhook_tolerance', 300);

        if ($tolerance > 0 && abs($currentTime - $timestamp) > $tolerance) {
            return false;
        }

        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
        return hash_equals($expected, $parts['v1']);
    }

    /**
     * Dispatch a signed JSON webhook event to an external URL with automatic retry.
     */
    public static function send(
        string $url,
        string $event,
        array $data,
        string $secret,
        int $retries = 3,
        int $timeout = 10
    ): HttpResponse {
        $envelope = [
            'id'        => 'evt_' . bin2hex(random_bytes(8)),
            'event'     => $event,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'data'      => $data,
        ];

        $raw = (string) json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = self::sign($raw, $secret);

        return Http::timeout($timeout)
            ->retry($retries, 200)
            ->withHeaders([
                'X-Zen-Event'     => $event,
                'X-Zen-Signature' => $signature,
                'User-Agent'      => 'ZenPHP-Webhook/10.0',
            ])
            ->post($url, $envelope);
    }
}
