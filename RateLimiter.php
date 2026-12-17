<?php
declare(strict_types=1);

final class RateLimiter
{
    private const MAX_BUCKETS = 10000;

    public static function check(Request $req, string $name, int $windowMs, int $maxRequests, ?string $message = null): bool
    {
        $message = $message ?? 'Too many requests. Please wait before trying again.';
        $nowMs = (int) floor(microtime(true) * 1000);
        $key = $name . ':' . $req->ip;

        // Opportunistic cleanup of a few expired buckets.
        if (random_int(1, 20) === 1) {
            Db::run('DELETE FROM rate_limit_buckets WHERE reset_at <= ?', [$nowMs]);
        }

        $row = Db::get('SELECT `count`, reset_at FROM rate_limit_buckets WHERE bucket_key = ?', [$key]);
        $expired = $row === null || (int) $row['reset_at'] <= $nowMs;

        if ($expired) {
            if ($row === null) {
                $bucketCount = (int) Db::value('SELECT COUNT(*) FROM rate_limit_buckets');
                if ($bucketCount >= self::MAX_BUCKETS) {
                    Db::run('DELETE FROM rate_limit_buckets WHERE reset_at <= ?', [$nowMs]);
                    $bucketCount = (int) Db::value('SELECT COUNT(*) FROM rate_limit_buckets');
                    if ($bucketCount >= self::MAX_BUCKETS) {
                        Response::json(['error' => 'Request protection is temporarily busy. Please retry shortly.'], 503);
                        return false;
                    }
                }
            }
            $count = 0;
            $resetAt = $nowMs + $windowMs;
            Db::run(
                'REPLACE INTO rate_limit_buckets (bucket_key, `count`, reset_at) VALUES (?, ?, ?)',
                [$key, 1, $resetAt]
            );
            $count = 1;
            $row = ['count' => 1, 'reset_at' => $resetAt];
        } else {
            Db::run('UPDATE rate_limit_buckets SET `count` = `count` + 1 WHERE bucket_key = ?', [$key]);
            $count = (int) $row['count'] + 1;
            $resetAt = (int) $row['reset_at'];
        }

        $remaining = max(0, $maxRequests - $count);
        $secondsUntilReset = max(1, (int) ceil(($resetAt - $nowMs) / 1000));
        header('RateLimit-Limit: ' . $maxRequests);
        header('RateLimit-Remaining: ' . $remaining);
        header('RateLimit-Reset: ' . $secondsUntilReset);

        if ($count > $maxRequests) {
            header('Retry-After: ' . $secondsUntilReset);
            Response::json(['error' => $message], 429);
            return false;
        }
        return true;
    }

    public static function pathMatches(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix . '/');
    }
}
