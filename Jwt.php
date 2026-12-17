<?php
declare(strict_types=1);

final class Jwt
{
    public static function sign(array $payload, string $secret, int $ttlSeconds): string
    {
        $now = time();
        $claims = $payload;
        $claims['iat'] = $now;
        $claims['exp'] = $now + $ttlSeconds;
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $segments = [
            self::b64url(json_encode($header, JSON_UNESCAPED_SLASHES)),
            self::b64url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = self::b64url($signature);
        return implode('.', $segments);
    }

    /** @throws RuntimeException when invalid or expired */
    public static function verify(string $token, string $secret): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('jwt malformed');
        }
        [$h64, $p64, $s64] = $parts;
        $headerJson = self::b64urlDecode($h64);
        $payloadJson = self::b64urlDecode($p64);
        $sig = self::b64urlDecode($s64);
        if ($headerJson === null || $payloadJson === null || $sig === null) {
            throw new RuntimeException('invalid token');
        }
        $header = json_decode($headerJson, true);
        if (!is_array($header) || ($header['alg'] ?? '') !== 'HS256') {
            throw new RuntimeException('invalid algorithm');
        }
        $expected = hash_hmac('sha256', $h64 . '.' . $p64, $secret, true);
        if (!hash_equals($expected, $sig)) {
            throw new RuntimeException('invalid signature');
        }
        $payload = json_decode($payloadJson, true);
        if (!is_array($payload)) {
            throw new RuntimeException('invalid payload');
        }
        $now = time();
        if (isset($payload['exp']) && is_numeric($payload['exp']) && (float) $payload['exp'] <= $now) {
            throw new RuntimeException('jwt expired');
        }
        if (isset($payload['nbf']) && is_numeric($payload['nbf']) && (float) $payload['nbf'] > $now) {
            throw new RuntimeException('jwt not active');
        }
        return $payload;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $data): ?string
    {
        $remainder = strlen($data) % 4;
        if ($remainder) {
            $data .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? null : $decoded;
    }
}
