<?php

namespace App\Core;

class Crypt
{
    private const CIPHER = 'aes-256-gcm';

    /**
     * Resolve raw 32-byte master key from APP_KEY. Refuses to fall back to hardcoded keys.
     */
    private static function getMasterKey(): string
    {
        $raw = getenv('APP_KEY');
        if ($raw === false || trim((string)$raw) === '') {
            $raw = $_ENV['APP_KEY'] ?? $_SERVER['APP_KEY'] ?? '';
        }

        $raw = trim((string)$raw);
        if ($raw === '') {
            throw new \RuntimeException(
                'APP_KEY is not configured. Run `php zen key:generate` to set a secure 32-byte application key.'
            );
        }

        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if ($decoded !== false && strlen($decoded) >= 16) {
                return hash('sha256', $decoded, true);
            }
        }

        return hash('sha256', $raw, true);
    }

    /**
     * Derive distinct subkey for purpose isolation (encryption vs MAC vs Pulse signing).
     */
    public static function deriveSubKey(string $context): string
    {
        return hash_hmac('sha256', $context, self::getMasterKey(), true);
    }

    /**
     * Encrypt a string using authenticated encryption (AES-256-GCM).
     */
    public static function encrypt(string $value): string
    {
        $encKey = self::deriveSubKey('zen-crypt-gcm-v2');
        $ivLen = openssl_cipher_iv_length(self::CIPHER);
        $iv = random_bytes($ivLen);
        $tag = '';

        $ciphertext = openssl_encrypt($value, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        $payload = [
            'v'     => 2,
            'iv'    => base64_encode($iv),
            'value' => base64_encode($ciphertext),
            'tag'   => base64_encode($tag),
        ];

        return base64_encode((string) json_encode($payload));
    }

    /**
     * Decrypt an authenticated payload.
     */
    public static function decrypt(string $payload): string
    {
        $json = base64_decode($payload, true);
        if ($json === false) {
            throw new \InvalidArgumentException('The payload is invalid.');
        }

        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !isset($decoded['iv'], $decoded['value'])) {
            throw new \InvalidArgumentException('The payload is invalid.');
        }

        // Modern v2 AES-256-GCM
        if (($decoded['v'] ?? 0) === 2 && isset($decoded['tag'])) {
            $encKey = self::deriveSubKey('zen-crypt-gcm-v2');
            $iv = base64_decode((string)$decoded['iv'], true);
            $ciphertext = base64_decode((string)$decoded['value'], true);
            $tag = base64_decode((string)$decoded['tag'], true);

            if ($iv === false || $ciphertext === false || $tag === false) {
                throw new \InvalidArgumentException('The payload is corrupted.');
            }

            $decrypted = openssl_decrypt($ciphertext, self::CIPHER, $encKey, OPENSSL_RAW_DATA, $iv, $tag);
            if ($decrypted === false) {
                throw new \RuntimeException('The payload authentication tag is invalid or tampered.');
            }
            return $decrypted;
        }

        // Legacy v1 CBC compatibility (only if MAC present)
        if (isset($decoded['mac'])) {
            $key = self::getMasterKey();
            $iv = base64_decode((string)$decoded['iv'], true);
            $encrypted = (string)$decoded['value'];
            $mac = (string)$decoded['mac'];

            if ($iv === false) {
                throw new \InvalidArgumentException('The payload IV is invalid.');
            }

            $calculatedMac = hash_hmac('sha256', $iv . $encrypted, $key);
            if (!hash_equals($calculatedMac, $mac)) {
                throw new \RuntimeException('The MAC is invalid / payload tampered.');
            }

            $decrypted = openssl_decrypt($encrypted, 'aes-256-cbc', $key, 0, $iv);
            if ($decrypted === false) {
                throw new \RuntimeException('Could not decrypt data.');
            }

            return $decrypted;
        }

        throw new \InvalidArgumentException('Unsupported encryption payload format.');
    }

    /**
     * Sign arbitrary data using an isolated HMAC subkey (used by Zen Pulse, signed URLs, etc.).
     */
    public static function sign(string $data, string $context = 'zen-signature'): string
    {
        return hash_hmac('sha256', $data, self::deriveSubKey($context));
    }

    /**
     * Constant-time verification of a signed string.
     */
    public static function verifySignature(string $data, string $signature, string $context = 'zen-signature'): bool
    {
        $expected = self::sign($data, $context);
        return hash_equals($expected, $signature);
    }
}
