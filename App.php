<?php
declare(strict_types=1);

final class App
{
    public static function handle(): void
    {
        ini_set('display_errors', '0');
        error_reporting(E_ALL);
        date_default_timezone_set('UTC');

        try {
            Config::load();
            Db::init();
        } catch (Throwable $e) {
            error_log('ZPPSU startup error: ' . $e->getMessage());
            self::baseHeaders();
            Response::json(['error' => 'Internal server error.'], 500);
            return;
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }
        $path = rawurldecode($path);
        if ($path !== '/' && substr($path, -1) === '/') {
            $path = rtrim($path, '/');
        }
        $req = new Request($method, $path, $_GET);
        $req->ip = Security::clientIp((int) Config::get('trust_proxy_hops', 0));

        self::baseHeaders();

        // CORS
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        $corsAllowed = false;
        if (is_string($origin) && $origin !== '') {
            $corsAllowed = Security::isAllowedCorsOrigin($origin);
            if ($corsAllowed) {
                header('Access-Control-Allow-Origin: ' . $origin);
                header('Vary: Origin');
            }
        }
        if ($method === 'OPTIONS' && $corsAllowed) {
            header('Access-Control-Allow-Methods: GET,HEAD,PUT,PATCH,POST,DELETE');
            $reqHeaders = $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '';
            if ($reqHeaders !== '') {
                header('Access-Control-Allow-Headers: ' . $reqHeaders);
                header('Vary: Access-Control-Request-Headers');
            }
            http_response_code(204);
            header('Content-Length: 0');
            return;
        }

        // Health check (GET /api/health)
        if ($path === '/api/health' && ($method === 'GET' || $method === 'HEAD')) {
            $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
            Response::json([
                'status' => 'online',
                'system' => 'ZPPSU Senior High School Information & Campus Navigation System',
                'timestamp' => $now->format('Y-m-d\TH:i:s.v\Z'),
            ]);
            return;
        }

        // Downloadable project archive endpoint (GET /ZPPSU-SHS-Portal-Ready.zip)
        if ($path === '/ZPPSU-SHS-Portal-Ready.zip' && ($method === 'GET' || $method === 'HEAD')) {
            $candidates = [
                dirname(__DIR__, 2) . '/ZPPSU-SHS-Portal-Ready.zip',
                dirname(__DIR__, 3) . '/ZPPSU-SHS-Portal-Ready.zip',
            ];
            foreach ($candidates as $zipPath) {
                if (is_file($zipPath)) {
                    header('Content-Type: application/zip');
                    header('Content-Disposition: attachment; filename="ZPPSU-SHS-Portal-Ready.zip"');
                    header('Content-Length: ' . (string) filesize($zipPath));
                    if ($method === 'GET') {
                        readfile($zipPath);
                    }
                    return;
                }
            }
            Response::text('Archive file not found.', 404, 'text/html; charset=utf-8');
            return;
        }

        if (!str_starts_with($path, '/api')) {
            Response::text('Not found.', 404, 'text/html; charset=utf-8');
            return;
        }

        try {
            // Rate limiting (runs before body parsing, like Express)
            $limiters = [
                ['/api/auth/login', 'login', 15 * 60 * 1000, 8, 'Too many sign-in attempts. Please wait before trying again.'],
                ['/api/auth/register', 'register', 60 * 60 * 1000, 8, null],
                ['/api/auth/register-teacher', 'register-teacher', 60 * 60 * 1000, 8, null],
                ['/api/auth/register-applicant', 'register-applicant', 60 * 60 * 1000, 8, null],
                ['/api/auth/reset-password', 'reset-password', 60 * 60 * 1000, 8, null],
                ['/api/auth/activate', 'activate', 60 * 60 * 1000, 8, null],
                ['/api/student/attendance/clock-in', 'clock-in', 60 * 1000, 8, 'Too many clock-in attempts. Please wait before trying again.'],
            ];
            foreach ($limiters as [$prefix, $name, $windowMs, $max, $message]) {
                if (RateLimiter::pathMatches($path, $prefix)) {
                    if (!RateLimiter::check($req, $name, $windowMs, $max, $message)) {
                        return;
                    }
                }
            }
            if (
                in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) &&
                RateLimiter::pathMatches($path, '/api/student')
            ) {
                if (!RateLimiter::check($req, 'student-mutation', 15 * 60 * 1000, 60, null)) {
                    return;
                }
            }

            // JSON body parsing (1 MB limit)
            self::parseBody($req);

            // Routers in the original backend attach auth with router.use(), so any
            // request under these prefixes must authenticate before a 404 is returned.
            $prefixGuards = [
                ['/api/student', 'requireStudent'],
                ['/api/students', 'requireAdmin'],
                ['/api/faculty', 'requireTeacherOrAdmin'],
                ['/api/admin', 'requireAdmin'],
                ['/api/audit-logs', 'requireAdmin'],
            ];
            foreach ($prefixGuards as [$prefix, $roleGuard]) {
                if (RateLimiter::pathMatches($path, $prefix)) {
                    if (!Auth::authenticate($req)) {
                        return;
                    }
                    if (!call_user_func([Auth::class, $roleGuard], $req)) {
                        return;
                    }
                }
            }

            // API router
            $router = new Router();
            foreach (self::routeFiles() as $file) {
                $register = require $file;
                $register($router);
            }
            $router->dispatch($req);
        } catch (JsonBodyException $e) {
            Response::json(['error' => $e->getMessage()], $e->status);
        } catch (Throwable $e) {
            error_log('ZPPSU API error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            if (!headers_sent()) {
                Response::json(['error' => 'Internal server error.'], 500);
            }
        }
    }

    private static function baseHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header_remove('X-Powered-By');
    }

    private static function parseBody(Request $req): void
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '');
        $isJson = is_string($contentType) && preg_match('#^application/(.+\+)?json\s*(;|$)#i', trim($contentType));
        if (!$isJson) {
            $req->body = [];
            return;
        }
        $limit = 1048576; // 1mb
        $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
        if ($declared !== null && is_numeric($declared) && (int) $declared > $limit) {
            throw new JsonBodyException('Request body exceeds the 1 MB limit.', 413);
        }
        $raw = file_get_contents('php://input');
        if ($raw === false) {
            $raw = '';
        }
        if (strlen($raw) > $limit) {
            throw new JsonBodyException('Request body exceeds the 1 MB limit.', 413);
        }
        if (trim($raw) === '') {
            $req->body = [];
            return;
        }
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            throw new JsonBodyException('Request could not be processed.', 400);
        }
        // JSON arrays decode to indexed arrays; routes expect associative access.
        $req->body = $decoded;
    }

    private static function routeFiles(): array
    {
        $base = __DIR__ . '/routes/';
        return [
            $base . 'auth.php',
            $base . 'dashboard.php',
            $base . 'strands.php',
            $base . 'students.php',
            $base . 'locations.php',
            $base . 'rooms.php',
            $base . 'audit.php',
            $base . 'faculty.php',
            $base . 'student.php',
            $base . 'adminGovernance.php',
        ];
    }
}

final class JsonBodyException extends RuntimeException
{
    public int $status;

    public function __construct(string $message, int $status)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
