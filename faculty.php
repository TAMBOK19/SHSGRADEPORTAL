<?php
declare(strict_types=1);

return function (Router $router): void {
    $auth = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireTeacherOrAdmin($r)];

    $isAdmin = static function (Request $req): bool {
        return in_array($req->user['role'], ['admin', 'administrator'], true);
    };
    $canAccessSubject = static function (Request $req, $subjectId) use ($isAdmin): bool {
        if (!is_positive_integer_value($subjectId)) {
            if (is_int($subjectId)) {
                return false;
            }
            if (!is_float($subjectId)) {
                return false;
            }
            return false;
        }
        if ($isAdmin($req)) {
            return Db::get('SELECT id FROM subjects WHERE id = ?', [$subjectId]) !== null;
        }
        return Db::get('SELECT id FROM subjects WHERE id = ? AND teacher_id = ?', [$subjectId, $req->user['id']]) !== null;
    };
    $numParam = static function ($value) {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && floor($value) == $value) {
            return (int) $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value)) {
            return (int) $value;
        }
        return $value;
    };
    $validStatus = static function ($value): bool {
        return in_array(js_str($value), ['Present', 'Absent', 'Tardy', 'Late', 'Excused'], true);
    };
    $isUnique = static function (Throwable $e): bool {
        if ($e instanceof PDOException) {
            $code = $e->errorInfo[1] ?? null;
            return $code === 1062 || str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry');
        }
        return false;
    };

    $router->group('/api/faculty', $auth, function (Router $r) use ($isAdmin, $canAccessSubject, $numParam, $validStatus, $isUnique): void {
        // Faculty dashboard
        $r->get('/dashboard', function (Request $req): void {
            try {
                $teacherId = $req->user['id'];
                $active = (int) Db::value("SELECT COUNT(*) FROM subjects WHERE teacher_id = ? AND status = 'Active'", [$teacherId]);
                $total = (int) Db::value(
                    'SELECT COUNT(DISTINCT a.student_id) FROM attendance a JOIN subjects s ON a.subject_id = s.id WHERE s.teacher_id = ?',
                    [$teacherId]
                );
                Response::json([
                    'activeSubjects' => $active,
                    'totalStudents' => $total,
                    'presentToday' => 0,
                    'attendanceRate' => 0,
                    'averageRating' => 0,
                    'atRiskAlerts' => 0,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Enrollment
        $r->get('/enrollment', function (Request $req): void {
            try {
                $academicYear = $req->qStr('academic_year');
                $subjectId = $req->qStr('subject_id');
                $yearLevel = $req->qStr('year_level');
                $section = $req->qStr('section');
                $teacherId = $req->user['id'];
                $query = "SELECT s.*, st.first_name, st.last_name, st.student_id AS student_code,
                    st.gender, sub.name AS subject_name, sub.code AS subject_code
                    FROM subject_enrollments se
                    JOIN students st ON se.student_id = st.id
                    JOIN subjects sub ON se.subject_id = sub.id
                    LEFT JOIN strands s ON st.strand_id = s.id
                    WHERE sub.teacher_id = ? AND se.status = 'Enrolled'";
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND sub.id = ?'; $params[] = $subjectId; }
                if (js_truthy($yearLevel)) { $query .= ' AND sub.year_level = ?'; $params[] = $yearLevel; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                if (js_truthy($academicYear)) { $query .= ' AND sub.academic_year = ?'; $params[] = $academicYear; }
                $query .= ' GROUP BY st.id, sub.id';
                Response::json(['students' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Subjects
        $r->get('/subjects', function (Request $req): void {
            try {
                $teacherId = $req->user['id'];
                $status = $req->qStr('status');
                $query = 'SELECT * FROM subjects WHERE teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($status) && $status !== 'All') {
                    $query .= ' AND status = ?';
                    $params[] = $status;
                }
                $query .= ' ORDER BY created_at DESC';
                $subjects = Db::all($query, $params);
                $quota = (int) Db::value("SELECT COUNT(*) FROM subjects WHERE teacher_id = ? AND status = 'Active'", [$teacherId]);
                $maxQuota = Policies::effectiveTeacherSubjectLimit($teacherId);
                Response::json(['subjects' => $subjects, 'quota' => $quota, 'maxQuota' => $maxQuota]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/subjects', function (Request $req): void {
            try {
                $code = $req->input('code');
                $name = $req->input('name');
                $term = $req->input('term');
                $yearLevel = $req->input('year_level');
                $section = $req->input('section');
                $status = $req->input('status');
                $academicYear = $req->input('academic_year');
                $semester = $req->input('semester');
                $maxStudents = $req->input('max_students');
                $teacherId = $req->user['id'];

                $strict = Policies::bool('strict_capacity_enforcement', true);
                $maxQuota = Policies::effectiveTeacherSubjectLimit($teacherId);
                $currentCount = (int) Db::value("SELECT COUNT(*) FROM subjects WHERE teacher_id = ? AND status = 'Active'", [$teacherId]);
                if ($strict && ($status ?? 'Active') === 'Active' && $currentCount >= $maxQuota) {
                    Response::json([
                        'error' => "Subject limit reached ({$currentCount}/{$maxQuota}). Contact your administrator to raise your quota.",
                    ], 409);
                    return;
                }
                $defaultCap = Policies::number('default_subject_max_students', 45);
                $allowOverride = Policies::bool('allow_teacher_capacity_override', false);
                $requestedCap = js_truthy($maxStudents) ? js_num($maxStudents) : $defaultCap;
                if (is_float($requestedCap) && is_nan($requestedCap)) {
                    $requestedCap = NAN;
                }
                $finalCap = $allowOverride ? js_max(1, $requestedCap) : js_min($defaultCap, js_max(1, $requestedCap));
                $newId = Db::insert(
                    'INSERT INTO subjects (code, name, term, year_level, section, status, teacher_id, academic_year, semester, max_students) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $code,
                        $name,
                        $term,
                        js_num($yearLevel),
                        $section,
                        $status ?? 'Active',
                        $teacherId,
                        $academicYear ?? '2026-2027',
                        $semester ?? '1st Semester',
                        $finalCap,
                    ]
                );
                Audit::log('CREATE_SUBJECT', 'subjects', (string) $newId, "Teacher {$req->user['username']} created subject {$code}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Subject created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->put('/subjects/{id}', function (Request $req) use ($isAdmin): void {
            try {
                $teacherId = $req->user['id'];
                $defaultCap = Policies::number('default_subject_max_students', 45);
                $allowOverride = Policies::bool('allow_teacher_capacity_override', false);
                $maxStudents = $req->input('max_students');
                $requestedCap = js_truthy($maxStudents) ? js_num($maxStudents) : $defaultCap;
                $finalCap = $allowOverride ? js_max(1, $requestedCap) : js_min($defaultCap, js_max(1, $requestedCap));
                $code = $req->input('code');
                $changes = Db::run(
                    'UPDATE subjects SET code=?, name=?, term=?, year_level=?, section=?, status=?, academic_year=?, semester=?, max_students=? WHERE id=? AND (teacher_id=? OR ?=1)',
                    [
                        $code,
                        $req->input('name'),
                        $req->input('term'),
                        js_num($req->input('year_level')),
                        $req->input('section'),
                        $req->input('status'),
                        $req->input('academic_year'),
                        $req->input('semester'),
                        $finalCap,
                        $req->params['id'],
                        $teacherId,
                        $isAdmin($req) ? 1 : 0,
                    ]
                );
                if ($changes === 0) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                Audit::log('UPDATE_SUBJECT', 'subjects', (string) $req->params['id'], "Updated subject {$code}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Subject updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->delete('/subjects/{id}', function (Request $req) use ($isAdmin): void {
            try {
                $teacherId = $req->user['id'];
                $deleted = Db::run(
                    'DELETE FROM subjects WHERE id=? AND (teacher_id=? OR ?=1)',
                    [$req->params['id'], $teacherId, $isAdmin($req) ? 1 : 0]
                );
                if ($deleted === 0) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                Audit::log('DELETE_SUBJECT', 'subjects', (string) $req->params['id'], "Deleted subject #{$req->params['id']}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Subject deleted.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Schedules
        $r->get('/schedules', function (Request $req): void {
            try {
                $teacherId = $req->user['id'];
                $status = $req->qStr('status');
                $day = $req->qStr('day');
                $subjectId = $req->qStr('subject_id');
                $section = $req->qStr('section');
                $query = 'SELECT sc.*, sub.name AS subject_name, sub.code AS subject_code FROM schedules sc JOIN subjects sub ON sc.subject_id = sub.id WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($status) && $status !== 'All') { $query .= ' AND sc.status = ?'; $params[] = $status; }
                if (js_truthy($day) && $day !== 'All') { $query .= ' AND sc.day = ?'; $params[] = $day; }
                if (js_truthy($subjectId)) { $query .= ' AND sc.subject_id = ?'; $params[] = $subjectId; }
                if (js_truthy($section)) { $query .= ' AND sc.section = ?'; $params[] = $section; }
                $query .= ' ORDER BY sc.created_at DESC';
                Response::json(['schedules' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/schedules', function (Request $req) use ($canAccessSubject): void {
            try {
                $subjectIdRaw = $req->input('subject_id');
                $day = $req->input('day');
                $timeStart = $req->input('time_start');
                $timeEnd = $req->input('time_end');
                $teacherId = $req->user['id'];
                if (js_falsy($subjectIdRaw) || js_falsy($day) || js_falsy($timeStart) || js_falsy($timeEnd)) {
                    Response::json(['error' => 'Subject, day, start time, and end time are required.'], 400);
                    return;
                }
                $subjectId = js_num($subjectIdRaw);
                if (!$canAccessSubject($req, $subjectId)) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                $subject = Db::get('SELECT teacher_id FROM subjects WHERE id = ?', [$subjectId]);
                $newId = Db::insert(
                    'INSERT INTO schedules (subject_id, day, time_start, time_end, room, section, notify_students, teacher_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $subjectId,
                        $day,
                        $timeStart,
                        $timeEnd,
                        $req->input('room'),
                        $req->input('section'),
                        js_truthy($req->input('notify_students')) ? 1 : 0,
                        $subject['teacher_id'] ?? $teacherId,
                    ]
                );
                Audit::log('CREATE_SCHEDULE', 'schedules', (string) $newId, "Created schedule for subject #{$subjectId}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Schedule created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->delete('/schedules/{id}', function (Request $req) use ($isAdmin): void {
            try {
                $schedule = Db::get(
                    'SELECT sc.id FROM schedules sc JOIN subjects sub ON sub.id = sc.subject_id WHERE sc.id = ? AND (sub.teacher_id = ? OR ? = 1)',
                    [$req->params['id'], $req->user['id'], $isAdmin($req) ? 1 : 0]
                );
                if (!$schedule) {
                    Response::json(['error' => 'Schedule not found in your account.'], 404);
                    return;
                }
                Db::run('DELETE FROM schedules WHERE id=?', [$req->params['id']]);
                Audit::log('DELETE_SCHEDULE', 'schedules', (string) $req->params['id'], "Deleted schedule #{$req->params['id']}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Schedule deleted.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Attendance
        $r->get('/attendance', function (Request $req): void {
            try {
                $subjectId = $req->qStr('subject_id');
                $yearLevel = $req->qStr('year_level');
                $section = $req->qStr('section');
                $date = $req->qStr('date');
                $teacherId = $req->user['id'];
                $query = 'SELECT a.*, st.first_name, st.last_name, st.student_id AS student_code, sub.name AS subject_name
                    FROM attendance a
                    JOIN students st ON a.student_id = st.id
                    JOIN subjects sub ON a.subject_id = sub.id WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND a.subject_id = ?'; $params[] = $subjectId; }
                if (js_truthy($yearLevel)) { $query .= ' AND sub.year_level = ?'; $params[] = $yearLevel; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                if (js_truthy($date)) { $query .= ' AND a.date = ?'; $params[] = $date; }
                $query .= ' ORDER BY a.date DESC, st.last_name ASC';
                Response::json(['records' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/attendance', function (Request $req) use ($canAccessSubject, $validStatus, $isUnique): void {
            try {
                $subjectIdRaw = $req->input('subject_id');
                $studentIdRaw = $req->input('student_id');
                $date = $req->input('date');
                $status = $req->input('status');
                $remarks = $req->input('remarks');
                if (js_falsy($subjectIdRaw) || js_falsy($studentIdRaw) || !Security::isValidDate($date) || !$validStatus($status ?? 'Present')) {
                    Response::json(['error' => 'Valid subject, student, date, and attendance status are required.'], 400);
                    return;
                }
                $subjectId = js_num($subjectIdRaw);
                $studentId = js_num($studentIdRaw);
                if (!$canAccessSubject($req, $subjectId)) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                $enrolled = Db::get("SELECT id FROM subject_enrollments WHERE subject_id = ? AND student_id = ? AND status = 'Enrolled'", [$subjectId, $studentId]);
                if (!$enrolled) {
                    Response::json(['error' => 'Student is not enrolled in this subject.'], 403);
                    return;
                }
                $existing = Db::get('SELECT id FROM attendance WHERE subject_id = ? AND student_id = ? AND date = ?', [$subjectId, $studentId, $date]);
                if ($existing) {
                    Response::json(['error' => 'Attendance already exists for this student, subject, and date.'], 409);
                    return;
                }
                $statusVal = $status ?? 'Present';
                $newId = Db::insert(
                    'INSERT INTO attendance (subject_id, student_id, date, status, remarks, teacher_id) VALUES (?, ?, ?, ?, ?, ?)',
                    [$subjectId, $studentId, $date, $statusVal, $remarks ?? null, $req->user['id']]
                );
                Audit::log('RECORD_ATTENDANCE', 'attendance', (string) $newId, "Recorded {$statusVal} for student #{$studentId} in subject #{$subjectId} on {$date}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Attendance recorded.'], 201);
            } catch (Throwable $e) {
                if ($isUnique($e)) {
                    Response::json(['error' => 'Attendance already exists for this student, subject, and date.'], 409);
                    return;
                }
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->get('/attendance-summary', function (Request $req): void {
            try {
                $subjectId = $req->qStr('subject_id');
                $section = $req->qStr('section');
                $dateFrom = $req->qStr('date_from');
                $dateTo = $req->qStr('date_to');
                $teacherId = $req->user['id'];
                $query = "SELECT st.id, st.first_name, st.last_name, st.student_id AS student_code,
                    COUNT(CASE WHEN a.status='Present' THEN 1 END) AS present_count,
                    COUNT(CASE WHEN a.status='Absent' THEN 1 END) AS absent_count,
                    COUNT(CASE WHEN a.status='Tardy' THEN 1 END) AS tardy_count,
                    COUNT(a.id) AS total_days FROM attendance a
                    JOIN students st ON a.student_id = st.id
                    JOIN subjects sub ON a.subject_id = sub.id WHERE sub.teacher_id = ?";
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND a.subject_id = ?'; $params[] = $subjectId; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                if (js_truthy($dateFrom)) { $query .= ' AND a.date >= ?'; $params[] = $dateFrom; }
                if (js_truthy($dateTo)) { $query .= ' AND a.date <= ?'; $params[] = $dateTo; }
                $query .= ' GROUP BY st.id ORDER BY st.last_name ASC';
                Response::json(['summary' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Grade periods
        $r->get('/grade-periods', function (Request $req): void {
            try {
                $subjectId = $req->qStr('subject_id');
                $teacherId = $req->user['id'];
                $query = 'SELECT gp.*, sub.name AS subject_name, sub.code AS subject_code, COUNT(gc.id) AS component_count
                    FROM grade_periods gp
                    JOIN subjects sub ON gp.subject_id = sub.id
                    LEFT JOIN grade_components gc ON gc.period_id = gp.id
                    WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND gp.subject_id = ?'; $params[] = $subjectId; }
                $query .= ' GROUP BY gp.id ORDER BY sub.name, gp.name';
                Response::json(['periods' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/grade-periods', function (Request $req) use ($canAccessSubject): void {
            try {
                $subjectId = js_num($req->input('subject_id'));
                $name = $req->input('name');
                if (js_falsy($name) || !$canAccessSubject($req, $subjectId)) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                $weight = $req->input('weight');
                $newId = Db::insert(
                    'INSERT INTO grade_periods (subject_id, name, weight) VALUES (?, ?, ?)',
                    [$subjectId, $name, $weight ?? 50.0]
                );
                Audit::log('CREATE_GRADE_PERIOD', 'grade_periods', (string) $newId, "Created grade period {$name} for subject #{$subjectId}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Grade period created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Components
        $r->get('/components', function (Request $req) use ($isAdmin): void {
            try {
                $periodId = $req->qStr('period_id');
                $query = 'SELECT gc.*, gp.name AS period_name FROM grade_components gc
                    JOIN grade_periods gp ON gc.period_id = gp.id
                    JOIN subjects sub ON gp.subject_id = sub.id
                    WHERE (sub.teacher_id = ? OR ? = 1)';
                $params = [$req->user['id'], $isAdmin($req) ? 1 : 0];
                if (js_truthy($periodId)) { $query .= ' AND gc.period_id = ?'; $params[] = $periodId; }
                $query .= ' ORDER BY gp.name, gc.name';
                Response::json(['components' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/components', function (Request $req) use ($canAccessSubject, $numParam): void {
            try {
                $period = Db::get('SELECT gp.id, gp.subject_id FROM grade_periods gp WHERE gp.id = ?', [$req->input('period_id')]);
                if (!$period || !$canAccessSubject($req, $numParam($period['subject_id']))) {
                    Response::json(['error' => 'Grade period not found in your account.'], 404);
                    return;
                }
                $name = $req->input('name');
                $weight = $req->input('weight');
                $maxScore = $req->input('max_score');
                $weightNum = js_num($weight ?? 25);
                $maxScoreNum = js_num($maxScore ?? 100);
                if (js_falsy($name) || !is_finite((float) $maxScoreNum) || $maxScoreNum <= 0 || !is_finite((float) $weightNum)) {
                    Response::json(['error' => 'A component name, positive maximum score, and valid weight are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO grade_components (period_id, name, weight, max_score) VALUES (?, ?, ?, ?)',
                    [$period['id'], $name, $weight ?? 25.0, $maxScore ?? 100.0]
                );
                Audit::log('CREATE_GRADE_COMPONENT', 'grade_components', (string) $newId, "Created grade component {$name} for period #{$period['id']}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Component created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Scores
        $r->get('/scores', function (Request $req): void {
            try {
                $componentId = $req->qStr('component_id');
                $subjectId = $req->qStr('subject_id');
                $section = $req->qStr('section');
                $teacherId = $req->user['id'];
                $query = 'SELECT sc.*, st.first_name, st.last_name, st.student_id AS student_code,
                    gc.name AS component_name, gc.max_score, gp.name AS period_name
                    FROM scores sc
                    JOIN students st ON sc.student_id = st.id
                    JOIN grade_components gc ON sc.component_id = gc.id
                    JOIN grade_periods gp ON gc.period_id = gp.id
                    JOIN subjects sub ON gp.subject_id = sub.id
                    WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($componentId)) { $query .= ' AND sc.component_id = ?'; $params[] = $componentId; }
                if (js_truthy($subjectId)) { $query .= ' AND sub.id = ?'; $params[] = $subjectId; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                $query .= ' ORDER BY st.last_name ASC';
                Response::json(['scores' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/scores', function (Request $req) use ($canAccessSubject, $numParam): void {
            try {
                $component = Db::get(
                    'SELECT gc.id, gc.max_score, gp.subject_id, sub.code FROM grade_components gc
                     JOIN grade_periods gp ON gc.period_id = gp.id
                     JOIN subjects sub ON gp.subject_id = sub.id
                     WHERE gc.id = ?',
                    [$req->input('component_id')]
                );
                if (!$component || !$canAccessSubject($req, $numParam($component['subject_id']))) {
                    Response::json(['error' => 'Grade component not found in your account.'], 404);
                    return;
                }
                $studentId = js_num($req->input('student_id'));
                $enrolled = Db::get("SELECT id FROM subject_enrollments WHERE subject_id = ? AND student_id = ? AND status = 'Enrolled'", [$component['subject_id'], $studentId]);
                if (!$enrolled) {
                    Response::json(['error' => 'Student is not enrolled in this subject.'], 403);
                    return;
                }
                $scoreValue = array_key_exists('score', $req->body) ? js_num($req->body['score']) : NAN;
                if (!is_finite((float) $scoreValue) || $scoreValue < 0 || $scoreValue > (float) $component['max_score']) {
                    Response::json(['error' => 'Score must be between 0 and ' . js_str($component['max_score']) . '.'], 400);
                    return;
                }
                $existing = Db::get('SELECT id FROM scores WHERE component_id=? AND student_id=?', [$component['id'], $studentId]);
                $remarks = $req->input('remarks');
                if ($existing) {
                    Db::run(
                        'UPDATE scores SET score=?, remarks=?, updated_at=CURRENT_TIMESTAMP WHERE component_id=? AND student_id=?',
                        [$scoreValue, $remarks ?? null, $component['id'], $studentId]
                    );
                    Audit::log('UPDATE_SCORE', 'scores', (string) $existing['id'], "Updated score for student #{$studentId} in {$component['code']} to " . js_str($scoreValue) . '/' . js_str($component['max_score']), $req->user['full_name'], (int) $req->user['id']);
                    Response::json(['message' => 'Score updated.']);
                } else {
                    $newId = Db::insert(
                        'INSERT INTO scores (component_id, student_id, score, remarks) VALUES (?, ?, ?, ?)',
                        [$component['id'], $studentId, $scoreValue, $remarks ?? null]
                    );
                    Audit::log('CREATE_SCORE', 'scores', (string) $newId, "Recorded score for student #{$studentId} in {$component['code']}: " . js_str($scoreValue) . '/' . js_str($component['max_score']), $req->user['full_name'], (int) $req->user['id']);
                    Response::json(['id' => $newId, 'message' => 'Score recorded.'], 201);
                }
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->get('/grade-report', function (Request $req): void {
            try {
                $subjectId = $req->qStr('subject_id');
                $yearLevel = $req->qStr('year_level');
                $section = $req->qStr('section');
                $teacherId = $req->user['id'];
                $query = 'SELECT st.id, st.first_name, st.last_name, st.student_id AS student_code,
                    sub.name AS subject_name, AVG(sc.score) AS average_score
                    FROM scores sc
                    JOIN students st ON sc.student_id = st.id
                    JOIN grade_components gc ON sc.component_id = gc.id
                    JOIN grade_periods gp ON gc.period_id = gp.id
                    JOIN subjects sub ON gp.subject_id = sub.id
                    WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND sub.id = ?'; $params[] = $subjectId; }
                if (js_truthy($yearLevel)) { $query .= ' AND sub.year_level = ?'; $params[] = $yearLevel; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                $query .= ' GROUP BY st.id, sub.id ORDER BY st.last_name ASC';
                Response::json(['report' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Absence requests
        $r->get('/absence-requests', function (Request $req): void {
            try {
                $status = $req->qStr('status');
                $subjectId = $req->qStr('subject_id');
                $dateFrom = $req->qStr('date_from');
                $dateTo = $req->qStr('date_to');
                $teacherId = $req->user['id'];
                $query = 'SELECT ar.*, st.first_name, st.last_name, sub.name AS subject_name
                    FROM absence_requests ar
                    JOIN students st ON ar.student_id = st.id
                    JOIN subjects sub ON ar.subject_id = sub.id
                    WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($status) && $status !== 'All') { $query .= ' AND ar.status = ?'; $params[] = $status; }
                if (js_truthy($subjectId)) { $query .= ' AND ar.subject_id = ?'; $params[] = $subjectId; }
                if (js_truthy($dateFrom)) { $query .= ' AND ar.date_from >= ?'; $params[] = $dateFrom; }
                if (js_truthy($dateTo)) { $query .= ' AND ar.date_to <= ?'; $params[] = $dateTo; }
                $query .= ' ORDER BY ar.created_at DESC';
                Response::json(['requests' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->put('/absence-requests/{id}', function (Request $req) use ($isAdmin): void {
            try {
                $status = $req->input('status');
                if (!is_string($status) || !in_array($status, ['Approved', 'Rejected', 'Pending'], true)) {
                    Response::json(['error' => 'Invalid absence request status.'], 400);
                    return;
                }
                $request = Db::get(
                    'SELECT ar.id, sub.teacher_id FROM absence_requests ar JOIN subjects sub ON sub.id = ar.subject_id WHERE ar.id = ?',
                    [$req->params['id']]
                );
                if (!$request || (!$isAdmin($req) && (int) $request['teacher_id'] !== (int) $req->user['id'])) {
                    Response::json(['error' => 'Absence request not found in your account.'], 404);
                    return;
                }
                Db::run('UPDATE absence_requests SET status=?, reviewed_at=CURRENT_TIMESTAMP, teacher_id=? WHERE id=?', [$status, $req->user['id'], $req->params['id']]);
                Audit::log('REVIEW_ABSENCE_REQUEST', 'absence_requests', (string) $req->params['id'], "Updated absence request status to {$status}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Request updated.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Teams
        $r->get('/teams', function (Request $req): void {
            try {
                $status = $req->qStr('status');
                $teacherId = $req->user['id'];
                $query = 'SELECT tg.*, sub.name AS subject_name, COUNT(tm.id) AS member_count
                    FROM team_groups tg
                    JOIN subjects sub ON tg.subject_id = sub.id
                    LEFT JOIN team_members tm ON tm.team_id = tg.id
                    WHERE tg.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($status) && $status !== 'All') { $query .= ' AND tg.status = ?'; $params[] = $status; }
                $query .= ' GROUP BY tg.id ORDER BY tg.created_at DESC';
                Response::json(['teams' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/teams', function (Request $req) use ($canAccessSubject): void {
            try {
                $name = $req->input('name');
                $subjectId = js_num($req->input('subject_id'));
                $teacherId = $req->user['id'];
                if (js_falsy($name) || !$canAccessSubject($req, $subjectId)) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                $subject = Db::get('SELECT teacher_id FROM subjects WHERE id = ?', [$subjectId]);
                $description = $req->input('description');
                $newId = Db::insert(
                    'INSERT INTO team_groups (name, subject_id, description, teacher_id) VALUES (?, ?, ?, ?)',
                    [$name, $subjectId, $description ?? null, $subject['teacher_id'] ?? $teacherId]
                );
                Audit::log('CREATE_TEAM_GROUP', 'team_groups', (string) $newId, "Created team group {$name} for subject #{$subjectId}", $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Team created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Acknowledgments
        $r->get('/acknowledgments', function (Request $req): void {
            try {
                $yearLevel = $req->qStr('year_level');
                $section = $req->qStr('section');
                $dateFrom = $req->qStr('date_from');
                $dateTo = $req->qStr('date_to');
                $type = $req->qStr('type');
                $teacherId = $req->user['id'];
                $query = 'SELECT a.*, st.first_name, st.last_name, st.student_id AS student_code,
                    sub.name AS subject_name, sub.section, sub.year_level
                    FROM acknowledgments a
                    JOIN students st ON a.student_id = st.id
                    JOIN subjects sub ON a.subject_id = sub.id
                    WHERE a.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($yearLevel)) { $query .= ' AND sub.year_level = ?'; $params[] = $yearLevel; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                if (js_truthy($dateFrom)) { $query .= ' AND a.confirmed_at >= ?'; $params[] = $dateFrom; }
                if (js_truthy($dateTo)) { $query .= ' AND a.confirmed_at <= ?'; $params[] = $dateTo; }
                if (js_truthy($type)) { $query .= ' AND a.type = ?'; $params[] = $type; }
                $query .= ' ORDER BY a.created_at DESC';
                Response::json(['acknowledgments' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Academic ranking
        $r->get('/academic-ranking', function (Request $req) use ($isAdmin): void {
            try {
                $hasInstructor = array_key_exists('instructor_id', $req->query);
                $instructorRaw = $req->q('instructor_id');
                $requestedTeacherId = $hasInstructor ? js_num($instructorRaw) : null;
                if ($hasInstructor) {
                    $validInt = is_int($requestedTeacherId) || (is_float($requestedTeacherId) && floor($requestedTeacherId) == $requestedTeacherId);
                    if (!$validInt || $requestedTeacherId < 1) {
                        Response::json(['error' => 'Instructor ID must be a positive integer.'], 400);
                        return;
                    }
                    $requestedTeacherId = (int) $requestedTeacherId;
                }
                if (!$isAdmin($req) && $requestedTeacherId !== null && $requestedTeacherId !== (int) $req->user['id']) {
                    Response::json(['error' => 'Teachers can only view their own academic rankings.'], 403);
                    return;
                }
                $teacherId = ($isAdmin($req) && $requestedTeacherId !== null) ? $requestedTeacherId : $req->user['id'];
                $subjectId = $req->qStr('subject_id');
                $yearLevel = $req->qStr('year_level');
                $section = $req->qStr('section');
                $academicYear = $req->qStr('academic_year');
                $query = 'SELECT st.id, st.first_name, st.last_name, st.student_id AS student_code,
                    sub.name AS subject_name, AVG(sc.score) AS average_score,
                    RANK() OVER (PARTITION BY sub.id ORDER BY AVG(sc.score) DESC) AS `rank`
                    FROM scores sc
                    JOIN students st ON sc.student_id = st.id
                    JOIN grade_components gc ON sc.component_id = gc.id
                    JOIN grade_periods gp ON gc.period_id = gp.id
                    JOIN subjects sub ON gp.subject_id = sub.id
                    WHERE sub.teacher_id = ?';
                $params = [$teacherId];
                if (js_truthy($subjectId)) { $query .= ' AND sub.id = ?'; $params[] = $subjectId; }
                if (js_truthy($yearLevel)) { $query .= ' AND sub.year_level = ?'; $params[] = $yearLevel; }
                if (js_truthy($section)) { $query .= ' AND sub.section = ?'; $params[] = $section; }
                if (js_truthy($academicYear)) { $query .= ' AND sub.academic_year = ?'; $params[] = $academicYear; }
                $query .= ' GROUP BY st.id, sub.id ORDER BY sub.name, `rank` ASC';
                Response::json(['rankings' => Db::all($query, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        // Freedom wall
        $r->get('/freedom-wall', function (Request $req): void {
            try {
                $posts = Db::all("
                    SELECT fw.id, fw.content, fw.is_anonymous, fw.created_at,
                        CASE WHEN fw.is_anonymous = 1 THEN 'Anonymous' ELSE u.full_name END AS poster_name,
                        sub.name AS subject_name
                    FROM freedom_wall fw
                    LEFT JOIN users u ON fw.poster_id = u.id
                    LEFT JOIN subjects sub ON fw.subject_id = sub.id
                    ORDER BY fw.created_at DESC LIMIT 100
                ");
                Response::json(['posts' => $posts]);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });

        $r->post('/freedom-wall', function (Request $req) use ($canAccessSubject): void {
            try {
                $content = $req->input('content');
                $isAnonymous = $req->input('is_anonymous');
                $subjectId = $req->input('subject_id');
                if (!is_string($content) || js_trim($content) === '') {
                    Response::json(['error' => 'Post content is required.'], 400);
                    return;
                }
                if (js_truthy($subjectId) && !$canAccessSubject($req, js_num($subjectId))) {
                    Response::json(['error' => 'Subject not found in your account.'], 404);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO freedom_wall (poster_id, content, is_anonymous, subject_id) VALUES (?, ?, ?, ?)',
                    [$req->user['id'], js_trim($content), js_truthy($isAnonymous) ? 1 : 0, $subjectId ?? null]
                );
                Audit::log('CREATE_FREEDOM_WALL_POST', 'freedom_wall', (string) $newId, 'Created faculty post' . (js_truthy($isAnonymous) ? ' anonymously' : ''), $req->user['full_name'], (int) $req->user['id']);
                Response::json(['id' => $newId, 'message' => 'Post created.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e)], 500);
            }
        });
    });
};
