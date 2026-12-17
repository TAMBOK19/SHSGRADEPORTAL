<?php
declare(strict_types=1);

return function (Router $router): void {
    $auth = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];

    $recordEmailDispatch = static function (string $recipient, string $subject, string $eventType, string $status, string $message): void {
        Db::run(
            'INSERT INTO email_dispatch_logs (recipient, subject, event_type, status, message) VALUES (?, ?, ?, ?, ?)',
            [$recipient, $subject, $eventType, $status, $message]
        );
    };

    $testTcpConnectivity = static function (string $host, int $port, int $timeoutMs = 2500): array {
        $errno = 0;
        $errstr = '';
        $start = microtime(true);
        $fp = @fsockopen($host, $port, $errno, $errstr, $timeoutMs / 1000);
        if ($fp !== false) {
            fclose($fp);
            return ['ok' => true, 'message' => "TCP handshake succeeded to {$host}:{$port}"];
        }
        $elapsed = (microtime(true) - $start) * 1000;
        $lower = strtolower($errstr);
        if ($errno === 110 || str_contains($lower, 'timed out') || str_contains($lower, 'timeout') || ($elapsed >= $timeoutMs - 100 && $errno === 0)) {
            return ['ok' => false, 'message' => "Connection timed out after {$timeoutMs}ms to {$host}:{$port}"];
        }
        $message = $errstr !== '' ? $errstr : 'Connection failed';
        return ['ok' => false, 'message' => 'Connection error: ' . $message];
    };

    $numParam = static function ($value) {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) == $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', $value)) {
            return (int) $value;
        }
        return $value;
    };

    $router->group('/api/admin', $auth, function (Router $r) use ($recordEmailDispatch, $testTcpConnectivity, $numParam): void {
        // ═══ 1. TEACHER ACCOUNT APPROVAL ═══

        $r->get('/teachers', function (Request $req): void {
            try {
                $statusFilter = js_truthy($req->qStr('status')) ? (string) $req->qStr('status') : '';
                $search = js_truthy($req->qStr('search')) ? mb_strtolower(js_trim((string) $req->qStr('search')), 'UTF-8') : '';
                $defaultLimit = Policies::number('default_teacher_subject_limit', 10);
                $allTeachers = Db::all("
                    SELECT u.id, u.username, u.email, u.full_name, u.account_status, u.employee_id,
                        u.department, u.specialization, u.max_subjects, u.reviewed_at, u.rejection_reason, u.created_at,
                        COUNT(DISTINCT sub.id) AS subject_count,
                        CAST(SUM(CASE WHEN sub.status = 'Active' THEN 1 ELSE 0 END) AS SIGNED) AS active_subject_count
                    FROM users u
                    LEFT JOIN subjects sub ON sub.teacher_id = u.id
                    WHERE u.role = 'teacher'
                    GROUP BY u.id
                    ORDER BY CASE u.account_status WHEN 'Pending' THEN 0 WHEN 'Approved' THEN 1 WHEN 'Suspended' THEN 2 ELSE 3 END, u.id DESC
                ");
                $enriched = [];
                foreach ($allTeachers as $t) {
                    $t['effective_max_subjects'] = $t['max_subjects'] ?? $defaultLimit;
                    $enriched[] = $t;
                }
                $filtered = $enriched;
                if ($statusFilter !== '' && $statusFilter !== 'All') {
                    $filtered = array_values(array_filter($filtered, static fn($t) => $t['account_status'] === $statusFilter));
                }
                if ($search !== '') {
                    $filtered = array_values(array_filter($filtered, static function ($t) use ($search): bool {
                        $hay = ($t['full_name'] ?? '') . ' ' . ($t['username'] ?? '') . ' ' . ($t['email'] ?? '') . ' ' . ($t['employee_id'] ?? '') . ' ' . ($t['department'] ?? '') . ' ' . ($t['specialization'] ?? '');
                        return str_contains(mb_strtolower($hay, 'UTF-8'), $search);
                    }));
                }
                $countBy = static function (string $status) use ($enriched): int {
                    $n = 0;
                    foreach ($enriched as $t) {
                        if ($t['account_status'] === $status) {
                            $n++;
                        }
                    }
                    return $n;
                };
                Response::json([
                    'kpis' => [
                        'total' => count($enriched),
                        'pending' => $countBy('Pending'),
                        'approved' => $countBy('Approved'),
                        'rejected' => $countBy('Rejected'),
                        'suspended' => $countBy('Suspended'),
                    ],
                    'defaultSubjectLimit' => $defaultLimit,
                    'teachers' => $filtered,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load teacher accounts.'], 500);
            }
        });

        $r->post('/teachers', function (Request $req): void {
            try {
                $fullName = $req->input('full_name');
                $username = $req->input('username');
                $email = $req->input('email');
                $password = $req->input('password');
                $employeeId = $req->input('employee_id');
                $department = $req->input('department', 'STEM');
                $specialization = $req->input('specialization');
                $maxSubjects = $req->input('max_subjects');
                $accountStatus = $req->input('account_status', 'Approved');
                $fn = is_string($fullName) ? js_trim($fullName) : '';
                $un = is_string($username) ? js_trim($username) : '';
                $em = is_string($email) ? js_trim($email) : '';
                if ($fn === '' || $un === '' || $em === '' || js_falsy($password)) {
                    Response::json(['error' => 'Full Name, Username, Email, and Password are required.'], 400);
                    return;
                }
                $dup = Db::get('SELECT id FROM users WHERE username = ? OR email = ?', [$un, $em]);
                if ($dup) {
                    Response::json(['error' => 'Username or email is already in use.'], 400);
                    return;
                }
                $minLen = Policies::number('min_password_length', 8);
                if (js_strlen(js_str($password)) < $minLen) {
                    Response::json(['error' => 'Password must be at least ' . js_str($minLen) . ' characters.'], 400);
                    return;
                }
                $hash = password_hash((string) $password, PASSWORD_BCRYPT, ['cost' => 10]);
                $newId = Db::insert(
                    "INSERT INTO users (username, email, password_hash, role, full_name, account_status, employee_id, department, specialization, max_subjects, reviewed_by, reviewed_at)
                     VALUES (?, ?, ?, 'teacher', ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)",
                    [
                        $un,
                        $em,
                        $hash,
                        $fn,
                        $accountStatus,
                        (is_string($employeeId) && js_trim($employeeId) !== '') ? js_trim($employeeId) : null,
                        $department,
                        (is_string($specialization) && js_trim($specialization) !== '') ? js_trim($specialization) : null,
                        js_truthy($maxSubjects) ? js_num($maxSubjects) : null,
                        $req->user['id'],
                    ]
                );
                Audit::log('CREATE_TEACHER', 'users', (string) $newId, "Created teacher account {$fn} ({$accountStatus})", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Teacher account created successfully.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'users') ?: 'Failed to create teacher account.'], 500);
            }
        });

        $r->put('/teachers/{id}/status', function (Request $req) use ($recordEmailDispatch): void {
            try {
                $accountStatus = $req->input('account_status');
                $rejectionReason = $req->input('rejection_reason');
                $allowed = ['Pending', 'Approved', 'Rejected', 'Suspended'];
                if (!is_string($accountStatus) || !in_array($accountStatus, $allowed, true)) {
                    Response::json(['error' => 'Invalid status. Must be Pending, Approved, Rejected, or Suspended.'], 400);
                    return;
                }
                $teacher = Db::get("SELECT * FROM users WHERE id = ? AND role = 'teacher'", [$req->params['id']]);
                if (!$teacher) {
                    Response::json(['error' => 'Teacher account not found.'], 404);
                    return;
                }
                $reasonTrim = is_string($rejectionReason) ? js_trim($rejectionReason) : '';
                Db::run(
                    'UPDATE users
                     SET token_version = token_version + CASE WHEN account_status <> ? THEN 1 ELSE 0 END,
                         account_status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, rejection_reason = ?
                     WHERE id = ?',
                    [$accountStatus, $accountStatus, $req->user['id'], $reasonTrim !== '' ? $reasonTrim : null, $teacher['id']]
                );
                $actionMap = [
                    'Approved' => 'APPROVE_TEACHER',
                    'Rejected' => 'REJECT_TEACHER',
                    'Suspended' => 'SUSPEND_TEACHER',
                    'Pending' => 'RESET_TEACHER_PENDING',
                ];
                Audit::log(
                    $actionMap[$accountStatus],
                    'users',
                    (string) $teacher['id'],
                    'Set teacher ' . $teacher['full_name'] . ' (@' . $teacher['username'] . ') status to ' . $accountStatus . (js_truthy($rejectionReason) ? ' — Reason: ' . $rejectionReason : ''),
                    $req->user['full_name'],
                    (int) $req->user['id']
                );
                $smtp = Db::get('SELECT enabled, notify_teacher_approval FROM smtp_settings WHERE id = 1');
                if ($smtp && js_truthy($smtp['notify_teacher_approval'])) {
                    $recordEmailDispatch(
                        (string) $teacher['email'],
                        "ZPPSU SHS Faculty Account {$accountStatus}",
                        'TEACHER_APPROVAL',
                        js_truthy($smtp['enabled']) ? 'Sent' : 'Simulated',
                        "Notification logged for {$teacher['full_name']} ({$accountStatus})"
                    );
                }
                Db::run(
                    'INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)',
                    [
                        $teacher['id'],
                        "Account Status: {$accountStatus}",
                        $accountStatus === 'Approved'
                            ? 'Your ZPPSU SHS Faculty account has been approved by an administrator.'
                            : "Your faculty account status was updated to {$accountStatus}.",
                        $accountStatus === 'Approved' ? 'success' : 'warning',
                    ]
                );
                Response::json(['message' => "Teacher account marked as {$accountStatus}."]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update teacher approval status.'], 500);
            }
        });

        $r->put('/teachers/{id}/quota', function (Request $req): void {
            try {
                $maxSubjects = $req->input('max_subjects');
                $teacher = Db::get("SELECT id, full_name, username FROM users WHERE id = ? AND role = 'teacher'", [$req->params['id']]);
                if (!$teacher) {
                    Response::json(['error' => 'Teacher not found.'], 404);
                    return;
                }
                if ($maxSubjects === null || $maxSubjects === '') {
                    $nextQuota = null;
                } else {
                    $nextQuota = js_min(50, js_max(1, js_num($maxSubjects)));
                }
                Db::run('UPDATE users SET max_subjects = ? WHERE id = ?', [$nextQuota, $teacher['id']]);
                Audit::log('UPDATE_TEACHER_QUOTA', 'users', (string) $teacher['id'], 'Set subject limit for ' . $teacher['full_name'] . ' to ' . ($nextQuota === null ? 'Default' : js_str($nextQuota)), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Teacher subject quota updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update teacher quota.'], 500);
            }
        });

        // ═══ 2. ACADEMIC STRUCTURE MANAGEMENT ═══

        $r->get('/academic-terms', function (Request $req): void {
            try {
                $terms = Db::all('SELECT * FROM academic_terms ORDER BY is_current DESC, id DESC');
                Response::json(['terms' => $terms]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load academic terms.'], 500);
            }
        });

        $r->post('/academic-terms', function (Request $req): void {
            try {
                $academicYear = $req->input('academic_year');
                $semester = $req->input('semester');
                $name = $req->input('name');
                $startDate = $req->input('start_date');
                $endDate = $req->input('end_date');
                $gradingPeriods = $req->input('grading_periods');
                $status = $req->input('status', 'Active');
                $isCurrent = $req->input('is_current', false);
                $ay = is_string($academicYear) ? js_trim($academicYear) : '';
                $sem = is_string($semester) ? js_trim($semester) : '';
                if ($ay === '' || $sem === '') {
                    Response::json(['error' => 'Academic year and semester are required.'], 400);
                    return;
                }
                $nameStr = is_string($name) ? js_trim($name) : '';
                $displayName = $nameStr !== '' ? $nameStr : "A.Y. {$ay} • {$sem}";
                if (is_array($gradingPeriods)) {
                    $periodsJson = json_encode($gradingPeriods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } else {
                    $periodsJson = js_or($gradingPeriods, '["1st Quarter","2nd Quarter"]');
                }
                if (js_truthy($isCurrent)) {
                    Db::run('UPDATE academic_terms SET is_current = 0');
                }
                $newId = Db::insert(
                    'INSERT INTO academic_terms (academic_year, semester, name, start_date, end_date, grading_periods, status, is_current) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$ay, $sem, $displayName, js_or($startDate, null), js_or($endDate, null), $periodsJson, $status, js_truthy($isCurrent) ? 1 : 0]
                );
                Audit::log('CREATE_ACADEMIC_TERM', 'academic_terms', (string) $newId, "Created term {$displayName}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Academic term created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'academic_terms') ?: 'Failed to create academic term.'], 500);
            }
        });

        $r->put('/academic-terms/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM academic_terms WHERE id = ?', [$req->params['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Academic term not found.'], 404);
                    return;
                }
                $academicYear = $req->input('academic_year');
                $semester = $req->input('semester');
                $name = $req->input('name');
                $startDate = $req->input('start_date');
                $endDate = $req->input('end_date');
                $gradingPeriods = $req->input('grading_periods');
                $status = $req->input('status');
                $isCurrent = $req->input('is_current');
                if (js_truthy($isCurrent)) {
                    Db::run('UPDATE academic_terms SET is_current = 0');
                }
                if (js_truthy($gradingPeriods)) {
                    $periodsJson = is_array($gradingPeriods)
                        ? json_encode($gradingPeriods, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                        : $gradingPeriods;
                } else {
                    $periodsJson = $existing['grading_periods'];
                }
                Db::run(
                    'UPDATE academic_terms SET academic_year = ?, semester = ?, name = ?, start_date = ?, end_date = ?, grading_periods = ?, status = ?, is_current = ? WHERE id = ?',
                    [
                        $academicYear ?? $existing['academic_year'],
                        $semester ?? $existing['semester'],
                        $name ?? $existing['name'],
                        $startDate ?? $existing['start_date'],
                        $endDate ?? $existing['end_date'],
                        $periodsJson,
                        $status ?? $existing['status'],
                        array_key_exists('is_current', $req->body) ? (js_truthy($isCurrent) ? 1 : 0) : $existing['is_current'],
                        $req->params['id'],
                    ]
                );
                Audit::log('UPDATE_ACADEMIC_TERM', 'academic_terms', (string) $req->params['id'], 'Updated term ' . js_or($name, $existing['name']) . (js_truthy($isCurrent) ? ' (Set Current)' : ''), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Academic term updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update academic term.'], 500);
            }
        });

        $r->delete('/academic-terms/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM academic_terms WHERE id = ?', [$req->params['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Academic term not found.'], 404);
                    return;
                }
                if (js_truthy($existing['is_current'])) {
                    Response::json(['error' => 'Cannot delete the active current academic term.'], 400);
                    return;
                }
                Db::run('DELETE FROM academic_terms WHERE id = ?', [$req->params['id']]);
                Audit::log('DELETE_ACADEMIC_TERM', 'academic_terms', (string) $req->params['id'], 'Deleted term ' . $existing['name'], $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Academic term deleted.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to delete academic term.'], 500);
            }
        });

        $r->get('/sections', function (Request $req): void {
            try {
                $strandRaw = $req->qStr('strand_id');
                $gradeRaw = $req->qStr('grade_level');
                $strandId = js_truthy($strandRaw) ? js_num($strandRaw) : null;
                $gradeLevel = js_truthy($gradeRaw) ? js_num($gradeRaw) : null;
                $sql = 'SELECT sec.*, s.code AS strand_code, s.name AS strand_name, s.color AS strand_color,
                        u.full_name AS adviser_name, r.room_number, r.name AS room_name,
                        (SELECT COUNT(*) FROM students st WHERE st.section = sec.name AND st.status = \'Enrolled\') AS enrolled_count
                    FROM academic_sections sec
                    JOIN strands s ON sec.strand_id = s.id
                    LEFT JOIN users u ON sec.adviser_id = u.id
                    LEFT JOIN rooms r ON sec.room_id = r.id
                    WHERE 1=1';
                $params = [];
                if (js_truthy($strandId)) { $sql .= ' AND sec.strand_id = ?'; $params[] = $strandId; }
                if (js_truthy($gradeLevel)) { $sql .= ' AND sec.grade_level = ?'; $params[] = $gradeLevel; }
                $sql .= ' ORDER BY sec.grade_level ASC, s.code ASC, sec.name ASC';
                Response::json(['sections' => Db::all($sql, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load academic sections.'], 500);
            }
        });

        $r->post('/sections', function (Request $req): void {
            try {
                $name = $req->input('name');
                $gradeLevel = $req->input('grade_level');
                $strandId = $req->input('strand_id');
                $academicYear = $req->input('academic_year', '2026-2027');
                $adviserId = $req->input('adviser_id');
                $roomId = $req->input('room_id');
                $maxCapacity = $req->input('max_capacity', 45);
                $status = $req->input('status', 'Active');
                $nm = is_string($name) ? js_trim($name) : '';
                if ($nm === '' || js_falsy($gradeLevel) || js_falsy($strandId)) {
                    Response::json(['error' => 'Section name, grade level, and strand are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO academic_sections (name, grade_level, strand_id, academic_year, adviser_id, room_id, max_capacity, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $nm,
                        js_num($gradeLevel),
                        js_num($strandId),
                        $academicYear,
                        js_or($adviserId, null),
                        js_or($roomId, null),
                        js_num_or($maxCapacity, 45),
                        $status,
                    ]
                );
                Audit::log('CREATE_SECTION', 'academic_sections', (string) $newId, "Created section {$nm} (Grade {$gradeLevel})", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Section created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'academic_sections') ?: 'Failed to create section.'], 500);
            }
        });

        $r->put('/sections/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM academic_sections WHERE id = ?', [$req->params['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Section not found.'], 404);
                    return;
                }
                $name = $req->input('name');
                $gradeLevel = $req->input('grade_level');
                $strandId = $req->input('strand_id');
                $academicYear = $req->input('academic_year');
                $adviserId = $req->input('adviser_id');
                $roomId = $req->input('room_id');
                $maxCapacity = $req->input('max_capacity');
                $status = $req->input('status');
                Db::run(
                    'UPDATE academic_sections SET name = ?, grade_level = ?, strand_id = ?, academic_year = ?, adviser_id = ?, room_id = ?, max_capacity = ?, status = ? WHERE id = ?',
                    [
                        $name ?? $existing['name'],
                        array_key_exists('grade_level', $req->body) ? js_num($gradeLevel) : $existing['grade_level'],
                        array_key_exists('strand_id', $req->body) ? js_num($strandId) : $existing['strand_id'],
                        $academicYear ?? $existing['academic_year'],
                        array_key_exists('adviser_id', $req->body) ? js_or($adviserId, null) : $existing['adviser_id'],
                        array_key_exists('room_id', $req->body) ? js_or($roomId, null) : $existing['room_id'],
                        array_key_exists('max_capacity', $req->body) ? js_num($maxCapacity) : $existing['max_capacity'],
                        $status ?? $existing['status'],
                        $req->params['id'],
                    ]
                );
                Audit::log('UPDATE_SECTION', 'academic_sections', (string) $req->params['id'], 'Updated section ' . js_or($name, $existing['name']), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Section updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update section.'], 500);
            }
        });

        $r->delete('/sections/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM academic_sections WHERE id = ?', [$req->params['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Section not found.'], 404);
                    return;
                }
                Db::run('DELETE FROM academic_sections WHERE id = ?', [$req->params['id']]);
                Audit::log('DELETE_SECTION', 'academic_sections', (string) $req->params['id'], 'Deleted section ' . $existing['name'], $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Section deleted.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to delete section.'], 500);
            }
        });

        // ═══ 3. SMTP & POLICY GOVERNANCE ═══

        $r->get('/governance', function (Request $req): void {
            try {
                $raw = Db::get('SELECT * FROM smtp_settings WHERE id = 1');
                $smtp = $raw ? [
                    'enabled' => js_truthy($raw['enabled']),
                    'host' => $raw['host'],
                    'port' => $raw['port'],
                    'security' => $raw['security'],
                    'username' => $raw['username'],
                    'hasPassword' => js_truthy($raw['password_encrypted']),
                    'sender_name' => $raw['sender_name'],
                    'sender_email' => $raw['sender_email'],
                    'notify_teacher_approval' => js_truthy($raw['notify_teacher_approval']),
                    'notify_schedule_override' => js_truthy($raw['notify_schedule_override']),
                    'notify_absence_review' => js_truthy($raw['notify_absence_review']),
                    'notify_at_risk_alert' => js_truthy($raw['notify_at_risk_alert']),
                    'last_test_status' => $raw['last_test_status'],
                    'last_test_message' => $raw['last_test_message'],
                    'last_tested_at' => $raw['last_tested_at'],
                    'updated_at' => $raw['updated_at'],
                ] : null;
                $policies = Policies::all();
                $emailLogs = Db::all('SELECT * FROM email_dispatch_logs ORDER BY id DESC LIMIT 20');
                Response::json(['smtp' => $smtp, 'policies' => $policies, 'emailLogs' => $emailLogs]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load governance settings.'], 500);
            }
        });

        $r->put('/governance/smtp', function (Request $req): void {
            try {
                $current = Db::get('SELECT * FROM smtp_settings WHERE id = 1');
                $has = static fn(string $k): bool => array_key_exists($k, $req->body);
                $enabled = $req->input('enabled');
                $host = $req->input('host');
                $port = $req->input('port');
                $security = $req->input('security');
                $username = $req->input('username');
                $password = $req->input('password');
                $senderName = $req->input('sender_name');
                $senderEmail = $req->input('sender_email');
                $notifyTeacher = $req->input('notify_teacher_approval');
                $notifySchedule = $req->input('notify_schedule_override');
                $notifyAbsence = $req->input('notify_absence_review');
                $notifyAtRisk = $req->input('notify_at_risk_alert');

                $parsedPort = $has('port') ? js_min(65535, js_max(1, js_num($port))) : $current['port'];
                $nextPassword = (js_truthy($password) && js_trim(js_str($password)) !== '') ? js_str($password) : $current['password_encrypted'];
                Db::run(
                    'UPDATE smtp_settings
                     SET enabled = ?, host = ?, port = ?, security = ?, username = ?, password_encrypted = ?,
                         sender_name = ?, sender_email = ?, notify_teacher_approval = ?, notify_schedule_override = ?,
                         notify_absence_review = ?, notify_at_risk_alert = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = 1',
                    [
                        $has('enabled') ? (js_truthy($enabled) ? 1 : 0) : $current['enabled'],
                        $has('host') ? js_trim(js_str($host)) : $current['host'],
                        $parsedPort,
                        js_or($security, $current['security']),
                        $has('username') ? js_trim(js_str($username)) : $current['username'],
                        $nextPassword,
                        $has('sender_name') ? js_trim(js_str($senderName)) : $current['sender_name'],
                        $has('sender_email') ? js_trim(js_str($senderEmail)) : $current['sender_email'],
                        $has('notify_teacher_approval') ? (js_truthy($notifyTeacher) ? 1 : 0) : $current['notify_teacher_approval'],
                        $has('notify_schedule_override') ? (js_truthy($notifySchedule) ? 1 : 0) : $current['notify_schedule_override'],
                        $has('notify_absence_review') ? (js_truthy($notifyAbsence) ? 1 : 0) : $current['notify_absence_review'],
                        $has('notify_at_risk_alert') ? (js_truthy($notifyAtRisk) ? 1 : 0) : $current['notify_at_risk_alert'],
                    ]
                );
                Audit::log(
                    'UPDATE_SMTP_SETTINGS',
                    'smtp_settings',
                    '1',
                    'Updated SMTP governance configuration (Host: ' . js_or($host, $current['host']) . ':' . js_str($parsedPort) . ', Enabled: ' . (js_truthy($enabled) ? 'true' : 'false') . ')',
                    $req->user['full_name'],
                    (int) $req->user['id']
                );
                Response::json(['message' => 'SMTP governance settings saved.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to save SMTP settings.'], 500);
            }
        });

        $r->post('/governance/smtp/test', function (Request $req) use ($recordEmailDispatch, $testTcpConnectivity): void {
            try {
                $smtp = Db::get('SELECT * FROM smtp_settings WHERE id = 1');
                $recipientRaw = $req->input('recipient');
                $recipient = (is_string($recipientRaw) && js_trim($recipientRaw) !== '') ? js_trim($recipientRaw) : $req->user['email'];
                $status = 'Simulated';
                $message = 'SMTP relay is currently disabled; logged governance simulation test.';
                if ($smtp && js_truthy($smtp['enabled'])) {
                    $port = (int) $smtp['port'] ?: 587;
                    $check = $testTcpConnectivity((string) $smtp['host'], $port);
                    if ($check['ok']) {
                        $status = 'Sent';
                        $message = "SMTP server reachable ({$check['message']}). Dispatch queued for {$recipient}.";
                    } else {
                        $status = 'Failed';
                        $message = $check['message'];
                    }
                }
                Db::run(
                    'UPDATE smtp_settings SET last_test_status = ?, last_test_message = ?, last_tested_at = CURRENT_TIMESTAMP WHERE id = 1',
                    [$status, $message]
                );
                $recordEmailDispatch((string) $recipient, 'ZPPSU SHS SMTP Governance Diagnostics', 'SMTP_TEST', $status, $message);
                Audit::log('TEST_SMTP_CONNECTION', 'smtp_settings', '1', "SMTP test ({$status}): {$message}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['status' => $status, 'message' => $message]);
            } catch (Throwable $e) {
                Response::json(['error' => 'SMTP test failed.'], 500);
            }
        });

        $r->put('/governance/policies', function (Request $req): void {
            try {
                $updates = $req->input('policies');
                if (!is_array($updates)) {
                    Response::json(['error' => 'Policies object is required.'], 400);
                    return;
                }
                $numericBounds = [
                    'passing_grade_threshold' => [50, 95],
                    'at_risk_absence_limit' => [1, 30],
                    'attendance_grace_minutes' => [0, 60],
                    'min_password_length' => [6, 32],
                    'jwt_session_hours' => [1, 168],
                    'audit_retention_days' => [30, 3650],
                    'default_teacher_subject_limit' => [1, 50],
                    'default_subject_max_students' => [5, 200],
                    'max_student_enrolled_subjects' => [1, 20],
                ];
                $changedKeys = [];
                foreach ($updates as $key => $val) {
                    $key = (string) $key;
                    if (isset($numericBounds[$key])) {
                        [$min, $max] = $numericBounds[$key];
                        $num = js_num($val);
                        if (!is_finite((float) $num) || $num < $min || $num > $max) {
                            Response::json(['error' => "Policy \"{$key}\" must be between {$min} and {$max}."], 400);
                            return;
                        }
                        Policies::set($key, js_str($num), (int) $req->user['id']);
                    } else {
                        if (is_bool($val)) {
                            $strVal = $val ? 'true' : 'false';
                        } elseif ($val === null) {
                            $strVal = 'null';
                        } else {
                            $strVal = js_str($val);
                        }
                        Policies::set($key, $strVal, (int) $req->user['id']);
                    }
                    $changedKeys[] = $key;
                }
                Audit::log('UPDATE_GOVERNANCE_POLICIES', 'system_policies', null, 'Updated policies: ' . implode(', ', $changedKeys), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'System governance policies updated.', 'policies' => Policies::all()]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update governance policies.'], 500);
            }
        });

        // ═══ 4. SUBJECT LIMITS & CAPACITY CONTROL ═══

        $r->get('/subject-limits', function (Request $req) use ($numParam): void {
            try {
                $defaultTeacherLimit = Policies::number('default_teacher_subject_limit', 10);
                $limits = [
                    'default_teacher_subject_limit' => $defaultTeacherLimit,
                    'default_subject_max_students' => Policies::number('default_subject_max_students', 45),
                    'max_student_enrolled_subjects' => Policies::number('max_student_enrolled_subjects', 10),
                    'strict_capacity_enforcement' => Policies::bool('strict_capacity_enforcement', true),
                    'allow_teacher_capacity_override' => Policies::bool('allow_teacher_capacity_override', false),
                ];
                $teachers = Db::all("
                    SELECT u.id, u.full_name, u.username, u.department, u.employee_id, u.max_subjects,
                        COUNT(DISTINCT sub.id) AS total_subjects,
                        CAST(SUM(CASE WHEN sub.status = 'Active' THEN 1 ELSE 0 END) AS SIGNED) AS active_subjects
                    FROM users u
                    LEFT JOIN subjects sub ON sub.teacher_id = u.id
                    WHERE u.role = 'teacher' AND u.account_status = 'Approved'
                    GROUP BY u.id
                    ORDER BY u.full_name ASC
                ");
                $teacherSummaries = [];
                foreach ($teachers as $t) {
                    $t['effective_limit'] = $t['max_subjects'] ?? $defaultTeacherLimit;
                    $teacherSummaries[] = $t;
                }
                $subjects = Db::all("
                    SELECT sub.*, u.full_name AS teacher_name, s.code AS strand_code, s.name AS strand_name,
                        COUNT(CASE WHEN se.status = 'Enrolled' THEN 1 END) AS enrolled_count,
                        COUNT(CASE WHEN se.status = 'Waitlisted' THEN 1 END) AS waitlisted_count
                    FROM subjects sub
                    LEFT JOIN users u ON sub.teacher_id = u.id
                    LEFT JOIN strands s ON sub.strand_id = s.id
                    LEFT JOIN subject_enrollments se ON se.subject_id = sub.id
                    GROUP BY sub.id
                    ORDER BY sub.code ASC, sub.section ASC
                ");
                $subjectSummaries = [];
                foreach ($subjects as $sub) {
                    $cap = js_max(1, js_num_or($sub['max_students'], $limits['default_subject_max_students']));
                    $enrolled = (int) ($sub['enrolled_count'] ?? 0);
                    $sub['enrolled_count'] = $enrolled;
                    $sub['waitlisted_count'] = (int) ($sub['waitlisted_count'] ?? 0);
                    $sub['utilization_pct'] = (int) floor(($enrolled / $cap) * 100 + 0.5);
                    $subjectSummaries[] = $sub;
                }
                Response::json(['limits' => $limits, 'teachers' => $teacherSummaries, 'subjects' => $subjectSummaries]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load subject limits & capacity data.'], 500);
            }
        });

        $r->put('/subject-limits/global', function (Request $req): void {
            try {
                $has = static fn(string $k): bool => array_key_exists($k, $req->body);
                if ($has('default_teacher_subject_limit')) {
                    $v = js_min(50, js_max(1, js_num($req->body['default_teacher_subject_limit'])));
                    Policies::set('default_teacher_subject_limit', js_str($v), (int) $req->user['id']);
                }
                if ($has('default_subject_max_students')) {
                    $v = js_min(200, js_max(5, js_num($req->body['default_subject_max_students'])));
                    Policies::set('default_subject_max_students', js_str($v), (int) $req->user['id']);
                }
                if ($has('max_student_enrolled_subjects')) {
                    $v = js_min(20, js_max(1, js_num($req->body['max_student_enrolled_subjects'])));
                    Policies::set('max_student_enrolled_subjects', js_str($v), (int) $req->user['id']);
                }
                if ($has('strict_capacity_enforcement')) {
                    Policies::set('strict_capacity_enforcement', js_truthy($req->body['strict_capacity_enforcement']) ? 'true' : 'false', (int) $req->user['id']);
                }
                if ($has('allow_teacher_capacity_override')) {
                    Policies::set('allow_teacher_capacity_override', js_truthy($req->body['allow_teacher_capacity_override']) ? 'true' : 'false', (int) $req->user['id']);
                }
                Audit::log('UPDATE_SUBJECT_LIMITS', 'system_policies', null, 'Updated global subject limits and capacity control rules', $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Global subject limit & capacity controls updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update global subject limits.'], 500);
            }
        });

        $r->post('/subject-limits/subjects', function (Request $req): void {
            try {
                $code = $req->input('code');
                $name = $req->input('name');
                $term = $req->input('term', '1st Semester');
                $yearLevel = $req->input('year_level', 11);
                $section = $req->input('section');
                $teacherId = $req->input('teacher_id');
                $strandId = $req->input('strand_id');
                $academicYear = $req->input('academic_year', '2026-2027');
                $semester = $req->input('semester', '1st Semester');
                $maxStudents = $req->input('max_students');
                $subjectType = $req->input('subject_type', 'Core');
                $units = $req->input('units', 1.0);
                $cd = is_string($code) ? js_trim($code) : '';
                $nm = is_string($name) ? js_trim($name) : '';
                $sec = is_string($section) ? js_trim($section) : '';
                if ($cd === '' || $nm === '' || $sec === '') {
                    Response::json(['error' => 'Subject code, name, and section are required.'], 400);
                    return;
                }
                $strict = Policies::bool('strict_capacity_enforcement', true);
                if (js_truthy($teacherId) && $strict) {
                    $limit = Policies::effectiveTeacherSubjectLimit(js_int($teacherId));
                    $count = (int) Db::value("SELECT COUNT(*) FROM subjects WHERE teacher_id = ? AND status = 'Active'", [$teacherId]);
                    if ($count >= $limit) {
                        Response::json(['error' => "Assigned teacher has reached their active subject quota ({$count}/{$limit})."], 409);
                        return;
                    }
                }
                $defaultCap = Policies::number('default_subject_max_students', 45);
                $cap = js_truthy($maxStudents) ? js_max(1, js_num($maxStudents)) : $defaultCap;
                $unitsNum = js_num($units);
                $unitsVal = js_truthy($unitsNum) ? $unitsNum : 1.0;
                $newId = Db::insert(
                    "INSERT INTO subjects (code, name, term, year_level, section, status, teacher_id, academic_year, semester, max_students, strand_id, units, subject_type)
                     VALUES (?, ?, ?, ?, ?, 'Active', ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $cd,
                        $nm,
                        $term,
                        js_num($yearLevel),
                        $sec,
                        js_or($teacherId, null),
                        $academicYear,
                        $semester,
                        $cap,
                        js_or($strandId, null),
                        $unitsVal,
                        $subjectType,
                    ]
                );
                Audit::log('CREATE_SUBJECT_ADMIN', 'subjects', (string) $newId, "Created subject {$cd} ({$sec}) with capacity " . js_str($cap), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Subject offering created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'subjects') ?: 'Failed to create subject.'], 500);
            }
        });

        $r->put('/subject-limits/subjects/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM subjects WHERE id = ?', [$req->params['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Subject not found.'], 404);
                    return;
                }
                $maxStudents = $req->input('max_students');
                $status = $req->input('status');
                $teacherId = $req->input('teacher_id');
                $section = $req->input('section');
                $strict = Policies::bool('strict_capacity_enforcement', true);
                if (js_truthy($teacherId) && js_num($teacherId) != $existing['teacher_id'] && $strict) {
                    $limit = Policies::effectiveTeacherSubjectLimit(js_int($teacherId));
                    $count = (int) Db::value("SELECT COUNT(*) FROM subjects WHERE teacher_id = ? AND status = 'Active' AND id != ?", [$teacherId, $existing['id']]);
                    if ($count >= $limit) {
                        Response::json(['error' => "Target teacher has reached their active subject quota ({$count}/{$limit})."], 409);
                        return;
                    }
                }
                $nextCap = array_key_exists('max_students', $req->body) ? js_max(1, js_num($maxStudents)) : $existing['max_students'];
                Db::run(
                    'UPDATE subjects SET max_students = ?, status = ?, teacher_id = ?, section = ? WHERE id = ?',
                    [
                        $nextCap,
                        $status ?? $existing['status'],
                        array_key_exists('teacher_id', $req->body) ? js_or($teacherId, null) : $existing['teacher_id'],
                        $section ?? $existing['section'],
                        $existing['id'],
                    ]
                );
                Audit::log('UPDATE_SUBJECT_CAPACITY', 'subjects', (string) $existing['id'], "Updated {$existing['code']} ({$existing['section']}) capacity=" . js_str($nextCap) . ', status=' . ($status ?? $existing['status']), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Subject capacity & assignment updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update subject capacity.'], 500);
            }
        });

        $r->get('/subject-limits/subjects/{id}/roster', function (Request $req): void {
            try {
                $subject = Db::get('SELECT * FROM subjects WHERE id = ?', [$req->params['id']]);
                if (!$subject) {
                    Response::json(['error' => 'Subject not found.'], 404);
                    return;
                }
                $roster = Db::all("
                    SELECT se.id AS enrollment_id, se.status AS enrollment_status, se.enrolled_at,
                        st.id AS student_id, st.student_id AS student_code, st.first_name, st.last_name, st.section, st.grade_level
                    FROM subject_enrollments se
                    JOIN students st ON se.student_id = st.id
                    WHERE se.subject_id = ?
                    ORDER BY CASE se.status WHEN 'Enrolled' THEN 0 ELSE 1 END, st.last_name ASC
                ", [$subject['id']]);
                $availableStudents = Db::all("
                    SELECT st.id, st.student_id AS student_code, st.first_name, st.last_name, st.section, st.grade_level
                    FROM students st
                    WHERE st.status = 'Enrolled'
                        AND NOT EXISTS (SELECT 1 FROM subject_enrollments se WHERE se.subject_id = ? AND se.student_id = st.id)
                    ORDER BY st.last_name ASC
                    LIMIT 100
                ", [$subject['id']]);
                Response::json(['subject' => $subject, 'roster' => $roster, 'availableStudents' => $availableStudents]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load subject roster.'], 500);
            }
        });

        $r->post('/subject-limits/subjects/{id}/enroll', function (Request $req): void {
            try {
                $subject = Db::get('SELECT * FROM subjects WHERE id = ?', [$req->params['id']]);
                if (!$subject) {
                    Response::json(['error' => 'Subject not found.'], 404);
                    return;
                }
                $studentId = $req->input('student_id');
                $allowWaitlist = $req->input('allow_waitlist', false);
                if (js_falsy($studentId)) {
                    Response::json(['error' => 'Student ID is required.'], 400);
                    return;
                }
                $strict = Policies::bool('strict_capacity_enforcement', true);
                $enrolledCount = (int) Db::value("SELECT COUNT(*) FROM subject_enrollments WHERE subject_id = ? AND status = 'Enrolled'", [$subject['id']]);
                $maxCap = js_num_or($subject['max_students'], Policies::number('default_subject_max_students', 45));
                $studentLoad = (int) Db::value("SELECT COUNT(*) FROM subject_enrollments WHERE student_id = ? AND status = 'Enrolled'", [$studentId]);
                $maxStudentLoad = Policies::number('max_student_enrolled_subjects', 10);
                if ($strict && $studentLoad >= $maxStudentLoad) {
                    Response::json(['error' => "Student has reached the maximum subject load ({$studentLoad}/" . js_str($maxStudentLoad) . ').'], 409);
                    return;
                }
                $enrollStatus = 'Enrolled';
                if ($enrolledCount >= $maxCap) {
                    if (js_truthy($allowWaitlist)) {
                        $enrollStatus = 'Waitlisted';
                    } elseif ($strict) {
                        Response::json(['error' => "Subject {$subject['code']} is at full capacity ({$enrolledCount}/" . js_str($maxCap) . ').'], 409);
                        return;
                    }
                }
                Db::run(
                    'REPLACE INTO subject_enrollments (subject_id, student_id, status, enrolled_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)',
                    [$subject['id'], $studentId, $enrollStatus]
                );
                Audit::log('ENROLL_SUBJECT_STUDENT', 'subject_enrollments', (string) $subject['id'], "Enrolled student #{$studentId} into {$subject['code']} as {$enrollStatus}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['status' => $enrollStatus, 'message' => "Student added to {$subject['code']} ({$enrollStatus})."], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to enroll student.'], 500);
            }
        });

        $r->delete('/subject-limits/subjects/{id}/enroll/{studentId}', function (Request $req): void {
            try {
                Db::run('DELETE FROM subject_enrollments WHERE subject_id = ? AND student_id = ?', [$req->params['id'], $req->params['studentId']]);
                Audit::log('DROP_SUBJECT_STUDENT', 'subject_enrollments', (string) $req->params['id'], "Removed student #{$req->params['studentId']} from subject #{$req->params['id']}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Student removed from subject roster.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to remove student.'], 500);
            }
        });
    });
};
