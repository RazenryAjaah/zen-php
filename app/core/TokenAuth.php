<?php

namespace App\Core;

/**
 * HS256 JWT Authentication with Access/Refresh Token Pairs & Cache-Backed Revocation.
 */
class TokenAuth
{
    protected static function resolveSecret(?string $secretKey = null): string
    {
        if ($secretKey !== null && $secretKey !== '') {
            return $secretKey;
        }

        $jwtSecret = getenv('JWT_SECRET');
        if ($jwtSecret !== false && trim($jwtSecret) !== '') {
            return trim($jwtSecret);
        }

        return Crypt::deriveSubKey('zen-jwt-hs256');
    }

    /**
     * Generate HS256 JWT Bearer Token with unique `jti` claim for revocation support.
     */
    public static function generateToken(
        mixed $userId,
        ?string $secretKey = null,
        int $ttlSeconds = 604800,
        array $claims = []
    ): string {
        $secret = self::resolveSecret($secretKey);
        $now = time();

        $header = json_encode(['typ' => 'JWT', 'alg' => 'HS256']);
        $payload = json_encode(array_merge([
            'type' => 'access',
            'jti'  => bin2hex(random_bytes(12)),
        ], $claims, [
            'sub'  => $userId,
            'iat'  => $now,
            'exp'  => $now + $ttlSeconds,
        ]));

        $b64Header = self::base64UrlEncode((string)$header);
        $b64Payload = self::base64UrlEncode((string)$payload);
        $sig = self::base64UrlEncode(hash_hmac('sha256', "{$b64Header}.{$b64Payload}", $secret, true));

        return "{$b64Header}.{$b64Payload}.{$sig}";
    }

    /**
     * Issue a short-lived Access Token + long-lived Refresh Token pair.
     */
    public static function generateTokenPair(
        mixed $userId,
        array $claims = [],
        int $accessTtl = 3600,
        int $refreshTtl = 2592000
    ): array {
        return [
            'token_type'    => 'Bearer',
            'expires_in'    => $accessTtl,
            'access_token'  => self::generateToken($userId, null, $accessTtl, array_merge($claims, ['type' => 'access'])),
            'refresh_token' => self::generateToken($userId, null, $refreshTtl, array_merge($claims, ['type' => 'refresh'])),
        ];
    }

    /**
     * Exchange a valid, non-revoked refresh token for a fresh token pair (rotates & revokes old refresh token).
     */
    public static function refreshToken(string $refreshToken, int $accessTtl = 3600, int $refreshTtl = 2592000): array|false
    {
        $payload = self::verifyToken($refreshToken);
        if (!is_array($payload) || ($payload['type'] ?? '') !== 'refresh') {
            return false;
        }

        self::revokeToken($refreshToken);

        $extraClaims = array_diff_key($payload, array_flip(['sub', 'iat', 'exp', 'jti', 'type']));
        return self::generateTokenPair($payload['sub'], $extraClaims, $accessTtl, $refreshTtl);
    }

    /**
     * Revoke a token immediately (blacklists its `jti` in Cache/Redis until its natural expiration).
     */
    public static function revokeToken(string $token): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return false;
        }
        $payload = json_decode(self::base64UrlDecode($parts[1]), true);
        if (!is_array($payload)) {
            return false;
        }

        $jti = (string)($payload['jti'] ?? hash('sha256', $token));
        $ttl = max(60, ((int)($payload['exp'] ?? (time() + 3600))) - time());
        return Cache::put('jwt_revoked:' . $jti, true, $ttl);
    }

    public static function isRevoked(string $token, ?array $decodedPayload = null): bool
    {
        if ($decodedPayload === null) {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return false;
            }
            $decodedPayload = json_decode(self::base64UrlDecode($parts[1]), true);
        }
        if (!is_array($decodedPayload)) {
            return false;
        }

        $jti = (string)($decodedPayload['jti'] ?? hash('sha256', $token));
        return (bool) Cache::get('jwt_revoked:' . $jti, false);
    }

    /**
     * Verify HS256 JWT token using constant-time signature comparison, expiration, and revocation check.
     */
    public static function verifyToken(string $token, ?string $secretKey = null): array|false
    {
        $tokenParts = explode('.', $token);
        if (count($tokenParts) !== 3) {
            return false;
        }

        [$headerB64, $payloadB64, $signatureProvided] = $tokenParts;

        $headerData = json_decode(self::base64UrlDecode($headerB64), true);
        if (!is_array($headerData) || ($headerData['alg'] ?? null) !== 'HS256' || ($headerData['typ'] ?? null) !== 'JWT') {
            return false;
        }

        try {
            $secret = self::resolveSecret($secretKey);
        } catch (\Throwable $e) {
            return false;
        }

        $expectedSig = self::base64UrlEncode(
            hash_hmac('sha256', "{$headerB64}.{$payloadB64}", $secret, true)
        );

        if (!hash_equals($expectedSig, $signatureProvided)) {
            return false;
        }

        $payloadData = json_decode(self::base64UrlDecode($payloadB64), true);
        if (!is_array($payloadData)) {
            return false;
        }

        if (isset($payloadData['exp']) && (int)$payloadData['exp'] < time()) {
            return false;
        }

        if (self::isRevoked($token, $payloadData)) {
            return false;
        }

        return $payloadData;
    }

    public static function validateToken(string $token, ?string $secretKey = null): array|false
    {
        return self::verifyToken($token, $secretKey);
    }

    public static function getBearerToken(): ?string
    {
        $headers = null;

        if (isset($_SERVER['Authorization'])) {
            $headers = trim((string)$_SERVER['Authorization']);
        } elseif (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
        } elseif (function_exists('apache_request_headers')) {
            $requestHeaders = apache_request_headers();
            $headers = $requestHeaders['Authorization'] ?? $requestHeaders['authorization'] ?? null;
        }

        if (!empty($headers) && preg_match('/Bearer\s+(\S+)/i', $headers, $matches)) {
            return $matches[1];
        }

        return null;
    }

    public static function getToken(): ?string
    {
        return self::getBearerToken();
    }

    private static function base64UrlEncode(string $text): string
    {
        return rtrim(strtr(base64_encode($text), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $text): string
    {
        $remainder = strlen($text) % 4;
        if ($remainder) {
            $text .= str_repeat('=', 4 - $remainder);
        }
        return (string) base64_decode(strtr($text, '-_', '+/'));
    }
}
