<?php
declare(strict_types=1);

class Response
{
    public static function setHeader(string $name, string $value): void
    {
        if (!headers_sent()) {
            header($name . ': ' . $value, true);
        }
    }

    public static function json($data, int $status = 200): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8', true);
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function text(string $text, int $status = 200, string $contentType = 'text/plain; charset=utf-8'): void
    {
        http_response_code($status);
        if (!headers_sent()) {
            header('Content-Type: ' . $contentType, true);
        }
        echo $text;
    }

    public static function csv(string $content, string $filename): void
    {
        http_response_code(200);
        header('Content-Type: text/csv; charset=utf-8', true);
        header('Content-Disposition: attachment; filename="' . $filename . '"', true);
        echo $content;
    }
}
