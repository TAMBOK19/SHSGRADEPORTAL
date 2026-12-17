<?php
declare(strict_types=1);

final class Policies
{
    public static function value(string $key, string $fallback): string
    {
        try {
            $row = Db::get('SELECT value FROM system_policies WHERE `key` = ?', [$key]);
            return $row ? (string) $row['value'] : $fallback;
        } catch (Throwable $e) {
            return $fallback;
        }
    }

    public static function bool(string $key, bool $fallback): bool
    {
        $val = self::value($key, $fallback ? 'true' : 'false');
        return $val === 'true' || $val === '1';
    }

    public static function number(string $key, $fallback)
    {
        $raw = self::value($key, js_str($fallback));
        if (is_string($raw) && js_trim($raw) !== '' && is_numeric(js_trim($raw))) {
            $n = js_num($raw);
            if (is_float($n) && (is_nan($n) || is_infinite($n))) {
                return $fallback;
            }
            return $n;
        }
        if (is_string($raw) && js_trim($raw) === '') {
            return 0; // Number('') === 0 in JavaScript
        }
        return $fallback;
    }

    public static function all(): array
    {
        return Db::all('SELECT `key`, value, category, description, updated_at FROM system_policies ORDER BY category, `key`');
    }

    public static function set(string $key, string $value, ?int $userId = null): void
    {
        Db::run('UPDATE system_policies SET value = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE `key` = ?', [$value, $userId, $key]);
    }

    public static function effectiveTeacherSubjectLimit(int $teacherId)
    {
        $teacher = Db::get('SELECT max_subjects FROM users WHERE id = ?', [$teacherId]);
        if ($teacher && $teacher['max_subjects'] !== null && $teacher['max_subjects'] > 0) {
            return $teacher['max_subjects'] + 0;
        }
        return self::number('default_teacher_subject_limit', 10);
    }
}
