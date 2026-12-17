<?php
declare(strict_types=1);

final class Security
{
    public static function clientIp(int $trustProxyHops): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if ($trustProxyHops > 0) {
            $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
            if ($xff !== '') {
                $parts = array_values(array_filter(array_map('trim', explode(',', $xff)), static fn($v) => $v !== ''));
                if ($parts) {
                    $idx = count($parts) - $trustProxyHops;
                    if ($idx < 0) {
                        $idx = 0;
                    }
                    return $parts[$idx];
                }
            }
        }
        return $remote ?: '127.0.0.1';
    }

    public static function isAllowedCorsOrigin(string $origin): bool
    {
        $configuredRaw = trim((string) Config::get('cors_origins', ''));
        $configured = array_values(array_filter(array_map('trim', explode(',', $configuredRaw)), static fn($v) => $v !== ''));
        if ($configured) {
            return in_array($origin, $configured, true);
        }
        if (Config::isProduction()) {
            return false;
        }
        $dev = [
            'http://localhost:5000', 'http://127.0.0.1:5000',
            'http://localhost:3000', 'http://127.0.0.1:3000',
            'http://localhost:5173', 'http://127.0.0.1:5173',
        ];
        return in_array($origin, $dev, true);
    }

    /** RFC-4180 style CSV escaping with spreadsheet formula neutralisation. */
    public static function toCsvCell($value): string
    {
        $text = ($value === null) ? '' : (is_scalar($value) ? (string) $value : '');
        if (preg_match('/^[\x00-\x20]*[=+\-@]/', $text)) {
            $text = "'" . $text;
        }
        return '"' . str_replace('"', '""', $text) . '"';
    }

    public static function validatePassword($password, $minLength): ?string
    {
        if (!is_string($password)) {
            return 'Password must be a string.';
        }
        if (js_strlen($password) < (float) $minLength) {
            return 'Password must be at least ' . js_str($minLength) . ' characters.';
        }
        if (strlen($password) > 72) {
            return 'Password must be no more than 72 UTF-8 bytes.';
        }
        return null;
    }

    public static function isSupportedAvatarDataUrl(string $value): bool
    {
        $maxBytes = 64 * 1024;
        if (!preg_match('/^data:image\/(png|jpe?g|webp|gif);base64,([a-z0-9+\/]*={0,2})$/i', $value, $m)) {
            return false;
        }
        $declared = strtolower($m[1]);
        $encoded = $m[2];
        if (strlen($encoded) % 4 === 1) {
            return false;
        }
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) === 0 || strlen($bytes) > $maxBytes) {
            return false;
        }
        if ($declared === 'png') {
            return substr($bytes, 0, 8) === "\x89PNG\r\n\x1a\n";
        }
        if ($declared === 'jpg' || $declared === 'jpeg') {
            return strlen($bytes) >= 3 && ord($bytes[0]) === 255 && ord($bytes[1]) === 216 && ord($bytes[2]) === 255;
        }
        if ($declared === 'gif') {
            $head = substr($bytes, 0, 6);
            return $head === 'GIF87a' || $head === 'GIF89a';
        }
        return strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP';
    }

    public static function isValidDate($value): bool
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        try {
            $dt = new DateTimeImmutable($value . 'T00:00:00.000Z');
            return $dt->format('Y-m-d') === $value;
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function urlencodePath(string $path): string
    {
        return $path;
    }
}
