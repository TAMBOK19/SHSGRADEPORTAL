<?php
declare(strict_types=1);

final class Auth
{
    public static function jwtTtlSeconds(): int
    {
        $hours = Policies::number('jwt_session_hours', 24);
        $hours = max(1, min(168, (float) $hours));
        return (int) floor($hours * 3600);
    }

    public static function createToken(array $payload, ?int $ttlSeconds = null): string
    {
        return Jwt::sign($payload, Config::jwtSecret(), $ttlSeconds ?? self::jwtTtlSeconds());
    }

    public static function authenticate(Request $req): bool
    {
        if ($req->user !== null) {
            return true;
        }
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if ($header === null && function_exists('apache_request_headers')) {
            foreach (apache_request_headers() as $k => $v) {
                if (strcasecmp((string) $k, 'Authorization') === 0) {
                    $header = $v;
                    break;
                }
            }
        }
        $token = null;
        if (is_string($header) && str_starts_with($header, 'Bearer ')) {
            $parts = explode(' ', $header);
            $token = $parts[1] ?? null;
            if ($token === '') {
                $token = null;
            }
        }
        if (!$token) {
            Response::json(['error' => 'Access denied. No authorization token provided.'], 401);
            return false;
        }
        try {
            $decoded = Jwt::verify($token, Config::jwtSecret());
        } catch (Throwable $e) {
            Response::json(['error' => 'Invalid or expired authentication token.'], 403);
            return false;
        }
        $id = $decoded['id'] ?? null;
        $role = $decoded['role'] ?? null;
        if (!is_int($id) || !is_string($role)) {
            Response::json(['error' => 'Invalid or expired authentication token.'], 401);
            return false;
        }
        $user = Db::get(
            'SELECT id, username, email, role, full_name, account_status, token_version FROM users WHERE id = ?',
            [$id]
        );
        $status = $user ? ($user['account_status'] ?: 'Approved') : null;
        $tokenVersion = (int) ($user['token_version'] ?? 0);
        $decodedVersion = (int) ($decoded['token_version'] ?? 0);
        if (
            !$user ||
            $status !== 'Approved' ||
            $user['role'] !== $role ||
            $decodedVersion !== $tokenVersion
        ) {
            Response::json(['error' => 'Your session is no longer active. Please sign in again.'], 401);
            return false;
        }
        $req->user = [
            'id' => (int) $user['id'],
            'username' => $user['username'],
            'email' => $user['email'],
            'role' => $user['role'],
            'full_name' => $user['full_name'],
            'token_version' => $tokenVersion,
        ];
        return true;
    }

    public static function requireAdmin(Request $req): bool
    {
        if (!$req->user || !in_array($req->user['role'], ['admin', 'administrator'], true)) {
            Response::json(['error' => 'Forbidden. Administrator privileges required.'], 403);
            return false;
        }
        return true;
    }

    public static function requireTeacherOrAdmin(Request $req): bool
    {
        if (!$req->user || !in_array($req->user['role'], ['admin', 'administrator', 'teacher'], true)) {
            Response::json(['error' => 'Forbidden. Teacher or Administrator privileges required.'], 403);
            return false;
        }
        return true;
    }

    public static function requireStudentOrAdmin(Request $req): bool
    {
        if (!$req->user || !in_array($req->user['role'], ['student', 'admin', 'administrator'], true)) {
            Response::json(['error' => 'Forbidden. Student portal privileges required.'], 403);
            return false;
        }
        return true;
    }

    public static function requireStudent(Request $req): bool
    {
        if (!$req->user || $req->user['role'] !== 'student') {
            Response::json(['error' => 'Forbidden. Student account required.'], 403);
            return false;
        }
        return true;
    }

    public static function clientPolicySummary(): array
    {
        return [
            'allowStudentProfileEdits' => Policies::bool('allow_student_profile_edits', true),
            'allowAnonymousFreedomWall' => Policies::bool('allow_anonymous_freedom_wall', true),
            'gradeProjectionEnabled' => Policies::bool('grade_projection_enabled', true),
            'attendanceSelfClockInEnabled' => Policies::bool('attendance_self_clock_in_enabled', true),
            'minPasswordLength' => Policies::number('min_password_length', 8),
            'passingGradeThreshold' => Policies::number('passing_grade_threshold', 75),
            'atRiskAbsenceLimit' => Policies::number('at_risk_absence_limit', 7),
        ];
    }

    public static function resolveStudentProfile(?array $userRow): ?array
    {
        if (!$userRow || ($userRow['role'] ?? null) !== 'student') {
            return null;
        }
        $student = null;
        if (!empty($userRow['student_record_id'])) {
            $student = Db::get(
                'SELECT st.*, s.code AS strand_code, s.name AS strand_name, s.track AS strand_track, s.color AS strand_color
                 FROM students st JOIN strands s ON st.strand_id = s.id WHERE st.id = ?',
                [$userRow['student_record_id']]
            );
        }
        if (!$student && !empty($userRow['email'])) {
            $student = Db::get(
                'SELECT st.*, s.code AS strand_code, s.name AS strand_name, s.track AS strand_track, s.color AS strand_color
                 FROM students st JOIN strands s ON st.strand_id = s.id WHERE st.email = ?',
                [$userRow['email']]
            );
            if ($student) {
                Db::run('UPDATE users SET student_record_id = ? WHERE id = ?', [$student['id'], $userRow['id']]);
            }
        }
        return $student;
    }

    public static function buildUserPayload(array $userRow): array
    {
        $studentProfile = self::resolveStudentProfile($userRow);
        if ($studentProfile !== null) {
            $studentRecordId = $studentProfile['id'];
        } elseif (array_key_exists('student_record_id', $userRow) && $userRow['student_record_id'] !== null) {
            $studentRecordId = $userRow['student_record_id'];
        } else {
            $studentRecordId = null;
        }
        return [
            'id' => $userRow['id'],
            'username' => $userRow['username'],
            'email' => $userRow['email'],
            'role' => $userRow['role'],
            'full_name' => $userRow['full_name'],
            'account_status' => js_truthy($userRow['account_status'] ?? null) ? $userRow['account_status'] : 'Approved',
            'employee_id' => js_truthy($userRow['employee_id'] ?? null) ? $userRow['employee_id'] : null,
            'department' => js_truthy($userRow['department'] ?? null) ? $userRow['department'] : null,
            'specialization' => js_truthy($userRow['specialization'] ?? null) ? $userRow['specialization'] : null,
            'student_record_id' => $studentRecordId,
            'avatar_url' => js_truthy($userRow['avatar_url'] ?? null) ? $userRow['avatar_url'] : null,
            'created_at' => $userRow['created_at'],
            'studentProfile' => $studentProfile,
            'policies' => self::clientPolicySummary(),
        ];
    }
}
