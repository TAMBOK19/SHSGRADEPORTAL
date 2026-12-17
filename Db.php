<?php
declare(strict_types=1);

final class Db
{
    private static ?PDO $pdo = null;

    public static function connect(): void
    {
        if (self::$pdo !== null) {
            return;
        }
        $cfg = Config::get('db');
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $cfg['host'],
            (int) ($cfg['port'] ?? 3306),
            $cfg['name'],
            $cfg['charset'] ?? 'utf8mb4'
        );
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];
        if (defined('PDO::MYSQL_ATTR_FOUND_ROWS')) {
            $options[PDO::MYSQL_ATTR_FOUND_ROWS] = true;
        }
        self::$pdo = new PDO($dsn, $cfg['user'], $cfg['password'], $options);
        self::$pdo->exec("SET SESSION sql_mode = ''");
        self::$pdo->exec("SET SESSION time_zone = '+00:00'");
    }

    public static function pdo(): PDO
    {
        self::connect();
        return self::$pdo;
    }

    public static function exec(string $sql): void
    {
        self::pdo()->exec($sql);
    }

    /** Initialise schema/defaults on first run, then ensure initial admin exists. */
    public static function init(): void
    {
        self::connect();
        $installed = false;
        try {
            $row = self::get('SELECT version FROM schema_migrations WHERE version = 2');
            $installed = $row !== null;
        } catch (Throwable $e) {
            $installed = false;
        }
        if (!$installed) {
            self::install();
        }
        self::ensureInitialAdmin();
    }

    private static function install(): void
    {
        foreach (Schema::statements() as $sql) {
            self::pdo()->exec($sql);
        }
        self::pdo()->exec('INSERT IGNORE INTO schema_migrations (version) VALUES (1), (2)');
        self::pdo()->exec('INSERT IGNORE INTO smtp_settings (id) VALUES (1)');
        $stmt = self::pdo()->prepare('INSERT IGNORE INTO system_policies (`key`, value, category, description) VALUES (?, ?, ?, ?)');
        foreach (Schema::defaultPolicies() as $p) {
            $stmt->execute($p);
        }
        if (class_exists('Bootstrap')) {
            Bootstrap::run(Config::isDemoSeedingEnabled());
        }
    }

    public static function ensureInitialAdmin(): bool
    {
        $existing = self::get('SELECT id FROM users LIMIT 1');
        if ($existing) {
            return false;
        }
        $password = (string) Config::get('admin_initial_password', '');
        if ($password === '') {
            if (Config::isProduction()) {
                throw new RuntimeException('ADMIN_INITIAL_PASSWORD must be set to initialize the production admin account.');
            }
            return false;
        }
        if (js_strlen($password) < 12) {
            throw new RuntimeException('ADMIN_INITIAL_PASSWORD must be at least 12 characters.');
        }
        $username = trim((string) Config::get('admin_initial_username', 'admin')) ?: 'admin';
        $email = trim((string) Config::get('admin_initial_email', 'admin@zppsu.edu.ph')) ?: 'admin@zppsu.edu.ph';
        $fullName = trim((string) Config::get('admin_initial_full_name', 'System Administrator')) ?: 'System Administrator';
        $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
        try {
            self::insert(
                "INSERT INTO users (username, email, password_hash, role, full_name) VALUES (?, ?, ?, 'admin', ?)",
                [$username, $email, $hash, $fullName]
            );
            return true;
        } catch (PDOException $e) {
            if (self::isUniqueViolation($e)) {
                return false;
            }
            throw $e;
        }
    }

    private static function bind(PDOStatement $stmt, array $params): void
    {
        $i = 1;
        foreach ($params as $p) {
            if ($p === null) {
                $stmt->bindValue($i, null, PDO::PARAM_NULL);
            } elseif (is_bool($p)) {
                $stmt->bindValue($i, $p ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($p)) {
                $stmt->bindValue($i, $p, PDO::PARAM_INT);
            } elseif (is_float($p)) {
                if (is_nan($p) || is_infinite($p)) {
                    $stmt->bindValue($i, null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue($i, $p, PDO::PARAM_STR);
                }
            } else {
                $stmt->bindValue($i, (string) $p, PDO::PARAM_STR);
            }
            $i++;
        }
    }

    /** @return array{0:PDOStatement,1:array<int,string>} */
    private static function execute(string $sql, array $params): array
    {
        $stmt = self::pdo()->prepare($sql);
        self::bind($stmt, $params);
        $stmt->execute();
        $decimalCols = [];
        try {
            $count = $stmt->columnCount();
            for ($i = 0; $i < $count; $i++) {
                $meta = $stmt->getColumnMeta($i);
                if ($meta && in_array($meta['native_type'] ?? '', ['NEWDECIMAL', 'DECIMAL'], true)) {
                    $decimalCols[] = $meta['name'];
                }
            }
        } catch (Throwable $e) {
            // Metadata is best-effort; SQL casts in queries also normalise numeric output.
        }
        return [$stmt, $decimalCols];
    }

    private static function normalizeRow(array $row, array $decimalCols): array
    {
        foreach ($decimalCols as $col) {
            if (isset($row[$col]) && is_string($row[$col]) && is_numeric($row[$col])) {
                $row[$col] = (float) $row[$col];
            }
        }
        return $row;
    }

    public static function all(string $sql, array $params = []): array
    {
        [$stmt, $decimalCols] = self::execute($sql, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($decimalCols) {
            foreach ($rows as $idx => $row) {
                $rows[$idx] = self::normalizeRow($row, $decimalCols);
            }
        }
        return $rows;
    }

    public static function get(string $sql, array $params = []): ?array
    {
        [$stmt, $decimalCols] = self::execute($sql, $params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return $decimalCols ? self::normalizeRow($row, $decimalCols) : $row;
    }

    public static function value(string $sql, array $params = [])
    {
        $row = self::get($sql, $params);
        if ($row === null) {
            return null;
        }
        return reset($row);
    }

    public static function run(string $sql, array $params = []): int
    {
        [$stmt] = self::execute($sql, $params);
        return $stmt->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        [$stmt] = self::execute($sql, $params);
        return (int) self::pdo()->lastInsertId();
    }

    public static function isUniqueViolation(Throwable $e): bool
    {
        if ($e instanceof PDOException) {
            $driverCode = $e->errorInfo[1] ?? null;
            return $driverCode === 1062 || $e->getCode() === '23000' && str_contains($e->getMessage(), 'Duplicate entry');
        }
        return false;
    }

    public static function message(Throwable $e, ?string $context = null): string
    {
        if ($e instanceof PDOException) {
            $driverCode = $e->errorInfo[1] ?? null;
            $msg = $e->getMessage();
            if ($driverCode === 1062 || str_contains($msg, 'Duplicate entry')) {
                $key = 'unknown';
                if (preg_match("/Duplicate entry '.*' for key '([^']+)'/", $msg, $m)) {
                    $key = $m[1];
                }
                $keyMap = [
                    'uq_section_name_year' => 'academic_sections.name, academic_sections.academic_year',
                    'uq_subject_enrollments_subject_student' => 'subject_enrollments.subject_id, subject_enrollments.student_id',
                    'uq_announcement_submissions' => 'announcement_submissions.announcement_id, announcement_submissions.student_id',
                    'uq_scores_component_student' => 'scores.component_id, scores.student_id',
                    'uq_team_members_team_student' => 'team_members.team_id, team_members.student_id',
                    'uq_attendance_subject_student_date' => 'attendance.subject_id, attendance.student_id, attendance.date',
                    'username' => 'users.username',
                    'email' => 'users.email',
                    'code' => $context === 'locations' ? 'locations.code' : 'strands.code',
                    'room_number' => 'rooms.room_number',
                    'student_id' => 'students.student_id',
                ];
                if (isset($keyMap[$key])) {
                    $key = $keyMap[$key];
                }
                return 'UNIQUE constraint failed: ' . $key;
            }
            if ($driverCode === 1451 || $driverCode === 1452) {
                return 'FOREIGN KEY constraint failed';
            }
            if ($driverCode === 1048) {
                if (preg_match("/Column '([^']+)' cannot be null/", $msg, $m)) {
                    return 'NOT NULL constraint failed: ' . ($context ? $context . '.' : '') . $m[1];
                }
                return 'NOT NULL constraint failed';
            }
            return $msg;
        }
        return $e->getMessage();
    }
}
