<?php
declare(strict_types=1);

final class Request
{
    public string $method;
    public string $path;
    public array $query;
    public array $body = [];
    public array $params = [];
    public ?array $user = null;
    public string $ip = '127.0.0.1';

    public function __construct(string $method, string $path, array $query)
    {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
    }

    /** Query string value (or null when absent). Arrays are joined like JS String(array). */
    public function q(string $key, $default = null)
    {
        if (!array_key_exists($key, $this->query)) {
            return $default;
        }
        $v = $this->query[$key];
        return is_array($v) ? implode(',', $v) : $v;
    }

    public function qStr(string $key, ?string $default = null): ?string
    {
        $v = $this->q($key, null);
        return $v === null ? $default : (string) $v;
    }

    public function hasBody(string $key): bool
    {
        return array_key_exists($key, $this->body);
    }

    public function input(string $key, $default = null)
    {
        return array_key_exists($key, $this->body) ? $this->body[$key] : $default;
    }
}
