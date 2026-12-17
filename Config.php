<?php
declare(strict_types=1);

final class Config
{
    private static ?array $data = null;

    public static function load(): void
    {
        if (self::$data !== null) {
            return;
        }
        $defaults = [
            'env' => 'production',
            'db' => [
                'host' => 'localhost',
                'port' => 3306,
                'name' => '',
                'user' => '',
                'password' => '',
                'charset' => 'utf8mb4',
            ],
            'jwt_secret' => '',
            'cors_origins' => '',
            'allow_public_registration' => false,
            'admin_initial_password' => '',
            'admin_initial_username' => 'admin',
            'admin_initial_email' => 'admin@zppsu.edu.ph',
            'admin_initial_full_name' => 'System Administrator',
            'enable_demo_seed' => false,
            'allow_demo_seed_in_production' => false,
            'demo_admin_password' => '',
            'demo_teacher_password' => '',
            'trust_proxy_hops' => 0,
            'setup_key' => '',
        ];
        $file = __DIR__ . '/../config.php';
        $loaded = is_file($file) ? require $file : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $localFile = __DIR__ . '/../config.local.php';
        if (is_file($localFile)) {
            $local = require $localFile;
            if (is_array($local)) {
                $loaded = array_replace_recursive($loaded, $local);
            }
        }
        $data = array_replace($defaults, $loaded);
        if (isset($loaded['db']) && is_array($loaded['db'])) {
            $data['db'] = array_replace($defaults['db'], $loaded['db']);
        }

        // Environment variable overrides (useful for local tests / CI).
        $env = getenv();
        $envStr = static function (string $key) use ($env): ?string {
            if (array_key_exists($key, $env) && $env[$key] !== false && $env[$key] !== '') {
                return (string) $env[$key];
            }
            return null;
        };
        $envBool = static function (string $key) use ($envStr): ?bool {
            $raw = $envStr($key);
            if ($raw === null) {
                return null;
            }
            $lower = strtolower($raw);
            if ($lower === 'true' || $lower === '1') {
                return true;
            }
            if ($lower === 'false' || $lower === '0') {
                return false;
            }
            return null;
        };

        $appEnv = $envStr('APP_ENV') ?? $envStr('NODE_ENV');
        if ($appEnv !== null) {
            $data['env'] = $appEnv;
        }
        $dbEnv = [
            'host' => $envStr('DB_HOST'),
            'name' => $envStr('DB_NAME') ?? $envStr('DB_DATABASE'),
            'user' => $envStr('DB_USER'),
            'password' => $envStr('DB_PASSWORD'),
        ];
        foreach ($dbEnv as $k => $v) {
            if ($v !== null) {
                $data['db'][$k] = $v;
            }
        }
        $portEnv = $envStr('DB_PORT');
        if ($portEnv !== null) {
            $data['db']['port'] = (int) $portEnv;
        }
        $dbPasswordEnv = getenv('DB_PASSWORD');
        if ($dbPasswordEnv !== false) {
            // An explicitly-set empty DB_PASSWORD must be honoured (local MySQL root accounts).
            $data['db']['password'] = (string) $dbPasswordEnv;
        }
        foreach (['JWT_SECRET' => 'jwt_secret', 'CORS_ORIGINS' => 'cors_origins',
                     'ADMIN_INITIAL_PASSWORD' => 'admin_initial_password',
                     'ADMIN_INITIAL_USERNAME' => 'admin_initial_username',
                     'ADMIN_INITIAL_EMAIL' => 'admin_initial_email',
                     'ADMIN_INITIAL_FULL_NAME' => 'admin_initial_full_name',
                     'DEMO_ADMIN_PASSWORD' => 'demo_admin_password',
                     'DEMO_TEACHER_PASSWORD' => 'demo_teacher_password',
                     'SETUP_KEY' => 'setup_key'] as $envKey => $cfgKey) {
            $v = $envStr($envKey);
            if ($v !== null) {
                $data[$cfgKey] = $v;
            }
        }
        foreach (['ALLOW_PUBLIC_REGISTRATION' => 'allow_public_registration',
                     'ENABLE_DEMO_SEED' => 'enable_demo_seed',
                     'ALLOW_DEMO_SEED_IN_PRODUCTION' => 'allow_demo_seed_in_production'] as $envKey => $cfgKey) {
            $b = $envBool($envKey);
            if ($b !== null) {
                $data[$cfgKey] = $b;
            }
        }
        $hops = $envStr('TRUST_PROXY_HOPS');
        if ($hops !== null) {
            $data['trust_proxy_hops'] = (int) $hops;
        }
        $typed = [
            'trust_proxy_hops', 'allow_public_registration', 'enable_demo_seed',
            'allow_demo_seed_in_production',
        ];
        foreach ($typed as $k) {
            if ($k === 'trust_proxy_hops') {
                $data[$k] = (int) $data[$k];
                if ($data[$k] < 0 || $data[$k] > 5) {
                    throw new RuntimeException('TRUST_PROXY_HOPS must be an integer from 0 to 5.');
                }
            } else {
                $data[$k] = (bool) $data[$k];
            }
        }
        self::$data = $data;
    }

    public static function get(string $key, $default = null)
    {
        self::load();
        return self::$data[$key] ?? $default;
    }

    public static function isProduction(): bool
    {
        return self::get('env', 'production') === 'production';
    }

    public static function publicRegistrationEnabled(): bool
    {
        return self::get('allow_public_registration', false) === true;
    }

    public static function isDemoSeedingEnabled(): bool
    {
        if (self::get('enable_demo_seed', false) !== true) {
            return false;
        }
        return !self::isProduction() || self::get('allow_demo_seed_in_production', false) === true;
    }

    public static function jwtSecret(): string
    {
        $configured = trim((string) self::get('jwt_secret', ''));
        if ($configured !== '') {
            return $configured;
        }
        if (self::isProduction()) {
            throw new RuntimeException('JWT_SECRET must be set in production.');
        }
        // Development fallback: persist a random secret in the temp directory
        // so tokens remain valid between PHP requests.
        $path = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'zppsu_jwt_' . md5(__DIR__) . '.key';
        if (is_file($path)) {
            $existing = trim((string) @file_get_contents($path));
            if (strlen($existing) >= 32) {
                return $existing;
            }
        }
        $secret = bin2hex(random_bytes(32));
        @file_put_contents($path, $secret, LOCK_EX);
        @chmod($path, 0600);
        return $secret;
    }
}
