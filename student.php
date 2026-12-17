<?php
declare(strict_types=1);

return function (Router $router): void {
    $auth = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireStudent($r)];

    $toRating = static function ($percentage, $passingThreshold = 75) {
        if ($percentage >= 97) return 1.0;
        if ($percentage >= 94) return 1.25;
        if ($percentage >= 91) return 1.5;
        if ($percentage >= 88) return 1.75;
        if ($percentage >= 85) return 2.0;
        if ($percentage >= 82) return 2.25;
        if ($percentage >= 79) return 2.5;
        if ($percentage >= 76) return 2.75;
        if ($percentage >= $passingThreshold) return 3.0;
        return 5.0;
    };

    $getCtx = static function (Request $req): ?array {
        $userRow = Db::get('SELECT * FROM users WHERE id = ?', [$req->user['id']]);
        if (!$userRow) {
            return null;
        }
        $student = Auth::resolveStudentProfile($userRow);
        return ['userRow' => $userRow, 'student' => $student];
    };

    $getEnrolledSubjects = static function ($studentId, ?array $filters = null): array {
        $sql = "SELECT sub.*, u.full_name AS teacher_name, s.code AS strand_code, s.name AS strand_name
            FROM subject_enrollments se
            JOIN subjects sub ON se.subject_id = sub.id
            LEFT JOIN users u ON sub.teacher_id = u.id
            LEFT JOIN strands s ON sub.strand_id = s.id
            WHERE se.student_id = ? AND se.status = 'Enrolled'";
        $params = [$studentId];
        if ($filters !== null) {
            if (js_truthy($filters['subjectId'] ?? null)) {
                $sql .= ' AND sub.id = ?';
                $params[] = $filters['subjectId'];
            }
            $ay = $filters['academicYear'] ?? null;
            if (js_truthy($ay) && $ay !== 'All Years') {
                $sql .= ' AND sub.academic_year = ?';
                $params[] = $ay;
            }
            $sec = $filters['section'] ?? null;
            if (js_truthy($sec) && $sec !== 'All Sections') {
                $sql .= ' AND sub.section = ?';
                $params[] = $sec;
            }
        }
        $sql .= ' ORDER BY sub.code ASC';
        return Db::all($sql, $params);
    };

    $computeSummary = static function ($subjectId, $studentId, $passingThreshold) use ($toRating): array {
        $periods = Db::all('SELECT * FROM grade_periods WHERE subject_id = ? ORDER BY id ASC', [$subjectId]);
        $periodBreakdowns = [];
        $totalPeriodWeight = 0;
        $totalAllWeighted = 0;
        $totalGradedPeriodWeight = 0;
        $totalExpectedWeighted = 0;
        $recordedItems = 0;
        $totalItems = 0;

        foreach ($periods as $p) {
            $components = Db::all('SELECT * FROM grade_components WHERE period_id = ? ORDER BY id ASC', [$p['id']]);
            $compTotalWeight = 0;
            $compGradedWeight = 0;
            $compExpectedScore = 0;
            $compActualScore = 0;
            $compRows = [];
            foreach ($components as $c) {
                $totalItems++;
                $scoreRow = Db::get('SELECT score, remarks, updated_at FROM scores WHERE component_id = ? AND student_id = ?', [$c['id'], $studentId]);
                $maxScore = js_num_or($c['max_score'], 100);
                $weight = js_num_or($c['weight'], 0);
                $compTotalWeight += $weight;
                $hasRaw = $scoreRow !== null && $scoreRow['score'] !== null;
                $rawScore = $hasRaw ? js_num($scoreRow['score']) : null;
                $pct = null;
                if ($rawScore !== null) {
                    $pct = min(100, max(0, ($rawScore / $maxScore) * 100));
                }
                if ($pct !== null) {
                    $recordedItems++;
                    $compGradedWeight += $weight;
                    $compExpectedScore += $pct * $weight;
                    $compActualScore += $pct * $weight;
                }
                $compRows[] = [
                    'id' => $c['id'],
                    'name' => $c['name'],
                    'weight' => $weight,
                    'max_score' => $maxScore,
                    'raw_score' => $rawScore,
                    'percentage' => $pct !== null ? js_round($pct * 100) / 100 : null,
                    'remarks' => js_or($scoreRow['remarks'] ?? null, null),
                    'updated_at' => js_or($scoreRow['updated_at'] ?? null, null),
                ];
            }
            $periodExpectedPct = $compGradedWeight > 0 ? $compExpectedScore / $compGradedWeight : null;
            $periodActualPct = $compTotalWeight > 0 ? $compActualScore / $compTotalWeight : 0;
            $periodWeight = js_num_or($p['weight'], 0);
            $totalPeriodWeight += $periodWeight;
            $totalAllWeighted += $periodActualPct * $periodWeight;
            if ($periodExpectedPct !== null) {
                $totalGradedPeriodWeight += $periodWeight;
                $totalExpectedWeighted += $periodExpectedPct * $periodWeight;
            }
            $periodBreakdowns[] = [
                'id' => $p['id'],
                'name' => $p['name'],
                'weight' => $periodWeight,
                'expectedPct' => $periodExpectedPct !== null ? js_round($periodExpectedPct * 100) / 100 : null,
                'actualPct' => js_round($periodActualPct * 100) / 100,
                'components' => $compRows,
            ];
        }
        $hasScores = $recordedItems > 0;
        $expectedPct = $totalGradedPeriodWeight > 0 ? js_round(($totalExpectedWeighted / $totalGradedPeriodWeight) * 100) / 100 : 0;
        $actualPct = $totalPeriodWeight > 0 ? js_round(($totalAllWeighted / $totalPeriodWeight) * 100) / 100 : 0;
        $gradedCoveragePct = $totalItems > 0 ? js_round(($recordedItems / $totalItems) * 1000) / 10 : 0;
        return [
            'hasScores' => $hasScores,
            'expectedPct' => $expectedPct,
            'expectedRating' => $hasScores ? $toRating($expectedPct, $passingThreshold) : 5.0,
            'actualPct' => $actualPct,
            'actualRating' => $hasScores ? $toRating($actualPct, $passingThreshold) : 5.0,
            'gradedCoveragePct' => $gradedCoveragePct,
            'recordedItems' => $recordedItems,
            'totalItems' => $totalItems,
            'periods' => $periodBreakdowns,
        ];
    };

    $todayName = static fn(): string => gmdate('l');

    $router->group('/api/student', $auth, function (Router $r) use ($toRating, $getCtx, $getEnrolledSubjects, $computeSummary, $todayName): void {
        // ── GET /api/student/dashboard
        $r->get('/dashboard', function (Request $req) use ($getCtx, $getEnrolledSubjects, $computeSummary, $todayName, $toRating): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student profile record not found.'], 404);
                    return;
                }
                ['userRow' => $userRow, 'student' => $student] = $ctx;
                $passingThreshold = Policies::number('passing_grade_threshold', 75);
                $atRiskAbsenceLimit = Policies::number('at_risk_absence_limit', 7);

                $subjectIdRaw = $req->qStr('subject_id');
                $subjectIdParam = js_truthy($subjectIdRaw) ? js_num($subjectIdRaw) : null;
                $ayRaw = $req->qStr('academic_year');
                $academicYearParam = js_truthy($ayRaw) ? $ayRaw : null;
                $secRaw = $req->qStr('section');
                $sectionParam = js_truthy($secRaw) ? $secRaw : null;

                $allEnrolled = $getEnrolledSubjects($student['id']);
                $filteredSubjects = $getEnrolledSubjects($student['id'], [
                    'subjectId' => $subjectIdParam,
                    'academicYear' => $academicYearParam,
                    'section' => $sectionParam,
                ]);
                $todayNameStr = $todayName();
                $subjectIds = array_map(static fn($s) => $s['id'], $filteredSubjects);
                $todayClassesCount = 0;
                if (count($subjectIds) > 0) {
                    $ph = implode(',', array_fill(0, count($subjectIds), '?'));
                    $todayClassesCount = (int) Db::value(
                        "SELECT COUNT(*) FROM schedules WHERE subject_id IN ({$ph}) AND day = ? AND status = 'Active' AND COALESCE(schedule_type, 'Regular') != 'Cancelled'",
                        [...$subjectIds, $todayNameStr]
                    );
                }

                $subjectPerformance = [];
                foreach ($filteredSubjects as $sub) {
                    $grade = $computeSummary($sub['id'], $student['id'], $passingThreshold);
                    $isAtRisk = $grade['hasScores'] && $grade['expectedPct'] < $passingThreshold;
                    $subjectPerformance[] = [
                        'id' => $sub['id'],
                        'code' => $sub['code'],
                        'name' => $sub['name'],
                        'section' => $sub['section'],
                        'academic_year' => $sub['academic_year'],
                        'teacher_name' => js_or($sub['teacher_name'], 'Faculty Instructor'),
                        'hasScores' => $grade['hasScores'],
                        'expectedPct' => $grade['expectedPct'],
                        'expectedRating' => $grade['expectedRating'],
                        'actualPct' => $grade['actualPct'],
                        'actualRating' => $grade['actualRating'],
                        'gradedCoveragePct' => $grade['gradedCoveragePct'],
                        'isAtRisk' => $isAtRisk,
                        'statusLabel' => !$grade['hasScores'] ? 'Pending' : ($isAtRisk ? 'At Risk' : 'Passing'),
                    ];
                }
                $gradedSubs = array_values(array_filter($subjectPerformance, static fn($s) => $s['hasScores']));
                $overallPct = 0;
                if (count($gradedSubs) > 0) {
                    $sum = 0.0;
                    foreach ($gradedSubs as $s) {
                        $sum += $s['expectedPct'];
                    }
                    $overallPct = js_round(($sum / count($gradedSubs)) * 100) / 100;
                }
                $overallRating = count($gradedSubs) > 0 ? $toRating($overallPct, $passingThreshold) : 5.0;

                $sorted = $gradedSubs;
                usort($sorted, static fn($a, $b) => $b['expectedPct'] <=> $a['expectedPct']);
                $bestSubject = count($sorted) > 0
                    ? ['code' => $sorted[0]['code'], 'name' => $sorted[0]['name'], 'score' => $sorted[0]['expectedPct']]
                    : null;
                $weakestSubject = count($sorted) > 0
                    ? ['code' => $sorted[count($sorted) - 1]['code'], 'name' => $sorted[count($sorted) - 1]['name'], 'score' => $sorted[count($sorted) - 1]['expectedPct']]
                    : null;

                $attendanceSql = 'SELECT status FROM attendance WHERE student_id = ?';
                $attParams = [$student['id']];
                if (count($subjectIds) > 0 && (js_truthy($subjectIdParam) || js_truthy($academicYearParam) || js_truthy($sectionParam))) {
                    $ph = implode(',', array_fill(0, count($subjectIds), '?'));
                    $attendanceSql .= " AND subject_id IN ({$ph})";
                    array_push($attParams, ...$subjectIds);
                }
                $attRows = Db::all($attendanceSql, $attParams);
                $totalAtt = count($attRows);
                $presentOrTardy = 0;
                $absences = 0;
                foreach ($attRows as $a) {
                    if ($a['status'] === 'Present' || $a['status'] === 'Tardy' || $a['status'] === 'Excused') {
                        $presentOrTardy++;
                    }
                    if ($a['status'] === 'Absent') {
                        $absences++;
                    }
                }
                $attendanceRate = $totalAtt > 0 ? js_round(($presentOrTardy / $totalAtt) * 1000) / 10 : 100;

                $riskLevel = 'Low Risk';
                $riskNote = 'Standing meets academic benchmarks.';
                if ((count($gradedSubs) > 0 && $overallPct < $passingThreshold) || $absences > $atRiskAbsenceLimit) {
                    $riskLevel = 'High Risk';
                    $riskNote = $absences > $atRiskAbsenceLimit ? "Exceeded {$atRiskAbsenceLimit} absences threshold." : 'Critically low grades.';
                } elseif ((count($gradedSubs) > 0 && $overallPct < $passingThreshold + 5) || $absences >= max(3, (int) floor($atRiskAbsenceLimit / 2))) {
                    $riskLevel = 'Moderate Risk';
                    $riskNote = 'Monitor upcoming assessments closely.';
                }

                $personalPending = (int) Db::value('SELECT COUNT(*) FROM student_tasks WHERE user_id = ? AND completed = 0', [$userRow['id']]);
                $courseworkPending = 0;
                if (count($allEnrolled) > 0) {
                    $ids = array_map(static fn($s) => $s['id'], $allEnrolled);
                    $ph = implode(',', array_fill(0, count($ids), '?'));
                    $courseworkPending = (int) Db::value(
                        "SELECT COUNT(*) FROM announcements a
                         WHERE a.category = 'Tasks & Requirements' AND a.status = 'Active'
                           AND (a.subject_id IS NULL OR a.subject_id IN ({$ph}))
                           AND NOT EXISTS (SELECT 1 FROM announcement_submissions sub WHERE sub.announcement_id = a.id AND sub.student_id = ?)",
                        [...$ids, $student['id']]
                    );
                }

                $classAverage = $overallPct;
                if (count($subjectIds) > 0) {
                    $ph = implode(',', array_fill(0, count($subjectIds), '?'));
                    $clsRow = Db::get(
                        "SELECT AVG((sc.score / gc.max_score) * 100) AS avg_pct
                         FROM scores sc
                         JOIN grade_components gc ON sc.component_id = gc.id
                         JOIN grade_periods gp ON gc.period_id = gp.id
                         WHERE gp.subject_id IN ({$ph})",
                        $subjectIds
                    );
                    if ($clsRow !== null && $clsRow['avg_pct'] !== null) {
                        $classAverage = js_round($clsRow['avg_pct'] * 100) / 100;
                    }
                }

                $skillCategories = ['Attendance', 'Midterm Exam', 'Performance Task', 'Project', 'Quiz', 'Written Work'];
                $rawSkillRows = [];
                if (count($subjectIds) > 0) {
                    $ph = implode(',', array_fill(0, count($subjectIds), '?'));
                    $rawSkillRows = Db::all(
                        "SELECT gc.name AS cat, AVG((sc.score / gc.max_score) * 100) AS avg_pct
                         FROM scores sc
                         JOIN grade_components gc ON sc.component_id = gc.id
                         JOIN grade_periods gp ON gc.period_id = gp.id
                         WHERE sc.student_id = ? AND gp.subject_id IN ({$ph})
                         GROUP BY gc.name",
                        [$student['id'], ...$subjectIds]
                    );
                }
                $skillMap = [];
                foreach ($rawSkillRows as $row) {
                    $skillMap[mb_strtolower((string) $row['cat'], 'UTF-8')] = js_round((float) $row['avg_pct'] * 10) / 10;
                }
                $skillsOverview = [];
                foreach ($skillCategories as $cat) {
                    $key = mb_strtolower($cat, 'UTF-8');
                    $val = $skillMap[$key] ?? null;
                    if ($val === null && $cat === 'Attendance') {
                        $val = $totalAtt > 0 ? $attendanceRate : 0;
                    }
                    $skillsOverview[] = ['category' => $cat, 'score' => $val ?? 0];
                }
                $nonZero = array_values(array_filter($skillsOverview, static fn($s) => $s['score'] > 0));
                usort($nonZero, static fn($a, $b) => $b['score'] <=> $a['score']);
                $strongestSkill = count($nonZero) > 0 ? (js_or($nonZero[0]['category'], 'N/A')) : 'N/A';
                $sortedSkills = $skillsOverview;
                usort($sortedSkills, static fn($a, $b) => $a['score'] <=> $b['score']);
                $focusSkill = count($sortedSkills) > 0 ? (js_or($sortedSkills[0]['category'], 'Written Work')) : 'Written Work';

                $activeTerm = Db::get('SELECT * FROM academic_terms WHERE is_current = 1 LIMIT 1');

                $academicYears = [];
                $sections = [];
                foreach ($allEnrolled as $s) {
                    if (!in_array($s['academic_year'], $academicYears, true)) {
                        $academicYears[] = $s['academic_year'];
                    }
                    if (!in_array($s['section'], $sections, true)) {
                        $sections[] = $s['section'];
                    }
                }

                Response::json([
                    'student' => $student,
                    'activeTerm' => $activeTerm,
                    'filters' => [
                        'subjects' => array_map(static fn($s) => [
                            'id' => $s['id'], 'code' => $s['code'], 'name' => $s['name'],
                            'section' => $s['section'], 'academic_year' => $s['academic_year'],
                        ], $allEnrolled),
                        'academicYears' => $academicYears,
                        'sections' => $sections,
                    ],
                    'todayClassesCount' => $todayClassesCount,
                    'kpis' => [
                        'overallRating' => $overallRating,
                        'overallPercentage' => $overallPct,
                        'bestSubject' => $bestSubject,
                        'weakestSubject' => $weakestSubject,
                        'attendanceRate' => $attendanceRate,
                        'absences' => $absences,
                        'riskLevel' => $riskLevel,
                        'riskNote' => $riskNote,
                    ],
                    'pendingTasksCount' => $personalPending + $courseworkPending,
                    'subjectPerformance' => $subjectPerformance,
                    'classComparison' => [
                        'classAverage' => $classAverage,
                        'studentAverage' => $overallPct,
                        'delta' => js_round(($overallPct - $classAverage) * 100) / 100,
                    ],
                    'skillsOverview' => [
                        'items' => $skillsOverview,
                        'strongest' => $strongestSkill,
                        'focusArea' => $focusSkill,
                    ],
                ]);
            } catch (Throwable $e) {
                error_log('Student dashboard error: ' . $e->getMessage());
                Response::json(['error' => 'Failed to load student dashboard.'], 500);
            }
        });

        // ── GET /api/student/schedule
        $r->get('/schedule', function (Request $req) use ($getCtx, $getEnrolledSubjects, $todayName): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $mode = $req->qStr('mode') === 'week' ? 'week' : 'today';
                $searchRaw = $req->qStr('search');
                $search = js_truthy($searchRaw) ? mb_strtolower(js_trim($searchRaw), 'UTF-8') : '';
                $todayNameStr = $todayName();
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                if (count($enrolled) === 0) {
                    Response::json([
                        'todayName' => $todayNameStr,
                        'mode' => $mode,
                        'kpis' => ['totalSessions' => 0, 'regularCount' => 0, 'rescheduledCount' => 0, 'cancelledCount' => 0],
                        'sessions' => [],
                    ]);
                    return;
                }
                $subIds = array_map(static fn($s) => $s['id'], $enrolled);
                $ph = implode(',', array_fill(0, count($subIds), '?'));
                $sql = "SELECT sc.*, sub.code AS subject_code, sub.name AS subject_name, u.full_name AS teacher_name
                    FROM schedules sc
                    JOIN subjects sub ON sc.subject_id = sub.id
                    LEFT JOIN users u ON COALESCE(sc.teacher_id, sub.teacher_id) = u.id
                    WHERE sc.subject_id IN ({$ph}) AND sc.status = 'Active'";
                $params = [...$subIds];
                if ($mode === 'today') {
                    $sql .= ' AND sc.day = ?';
                    $params[] = $todayNameStr;
                }
                $sql .= " ORDER BY CASE sc.day
                    WHEN 'Monday' THEN 1 WHEN 'Tuesday' THEN 2 WHEN 'Wednesday' THEN 3
                    WHEN 'Thursday' THEN 4 WHEN 'Friday' THEN 5 WHEN 'Saturday' THEN 6 ELSE 7
                    END, sc.time_start ASC";
                $sessions = Db::all($sql, $params);
                if ($search !== '') {
                    $sessions = array_values(array_filter($sessions, static function ($s) use ($search): bool {
                        $hay = mb_strtolower(($s['subject_code'] ?? '') . ' ' . ($s['subject_name'] ?? '') . ' ' . ($s['room'] ?? '') . ' ' . ($s['teacher_name'] ?? '') . ' ' . ($s['day'] ?? ''), 'UTF-8');
                        return str_contains($hay, $search);
                    }));
                }
                $totalSessions = count($sessions);
                $cancelledCount = 0;
                $rescheduledCount = 0;
                foreach ($sessions as $s) {
                    if ($s['schedule_type'] === 'Cancelled') {
                        $cancelledCount++;
                    }
                    if ($s['schedule_type'] === 'Rescheduled') {
                        $rescheduledCount++;
                    }
                }
                Response::json([
                    'todayName' => $todayNameStr,
                    'mode' => $mode,
                    'kpis' => [
                        'totalSessions' => $totalSessions,
                        'regularCount' => $totalSessions - $cancelledCount - $rescheduledCount,
                        'rescheduledCount' => $rescheduledCount,
                        'cancelledCount' => $cancelledCount,
                    ],
                    'sessions' => $sessions,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load class schedule.'], 500);
            }
        });

        // ── Tasks & Coursework
        $r->get('/tasks', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $personalTasks = Db::all('SELECT * FROM student_tasks WHERE user_id = ? ORDER BY completed ASC, created_at DESC', [$ctx['userRow']['id']]);
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subIds = array_map(static fn($s) => $s['id'], $enrolled);
                $coursework = [];
                if (count($subIds) > 0) {
                    $ph = implode(',', array_fill(0, count($subIds), '?'));
                    $coursework = Db::all(
                        "SELECT a.*, sub.code AS subject_code, sub.name AS subject_name, u.full_name AS author_name,
                            asub.id AS submission_id, asub.submitted_at, asub.notes AS submission_notes
                         FROM announcements a
                         LEFT JOIN subjects sub ON a.subject_id = sub.id
                         LEFT JOIN users u ON a.author_id = u.id
                         LEFT JOIN announcement_submissions asub ON asub.announcement_id = a.id AND asub.student_id = ?
                         WHERE a.category = 'Tasks & Requirements' AND a.status = 'Active'
                           AND (a.subject_id IS NULL OR a.subject_id IN ({$ph}))
                         ORDER BY a.created_at DESC",
                        [$ctx['student']['id'], ...$subIds]
                    );
                }
                Response::json(['personalTasks' => $personalTasks, 'coursework' => $coursework]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load task planner.'], 500);
            }
        });

        $r->post('/tasks', function (Request $req): void {
            try {
                $title = $req->input('title');
                if (js_falsy($title) || js_trim(js_str($title)) === '') {
                    Response::json(['error' => 'Task title is required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO student_tasks (user_id, title, due_date, priority) VALUES (?, ?, ?, ?)',
                    [$req->user['id'], js_trim(js_str($title)), js_or($req->input('due_date'), null), js_or($req->input('priority'), 'Normal')]
                );
                $task = Db::get('SELECT * FROM student_tasks WHERE id = ?', [$newId]);
                Response::json(['task' => $task, 'message' => 'Task added.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to create task.'], 500);
            }
        });

        $r->patch('/tasks/{id}', function (Request $req): void {
            try {
                $existing = Db::get('SELECT * FROM student_tasks WHERE id = ? AND user_id = ?', [$req->params['id'], $req->user['id']]);
                if (!$existing) {
                    Response::json(['error' => 'Task not found.'], 404);
                    return;
                }
                $hasCompleted = array_key_exists('completed', $req->body);
                $completed = $hasCompleted ? (js_truthy($req->body['completed']) ? 1 : 0) : $existing['completed'];
                $title = array_key_exists('title', $req->body) ? js_trim(js_str($req->body['title'])) : $existing['title'];
                $dueDate = array_key_exists('due_date', $req->body) ? $req->body['due_date'] : $existing['due_date'];
                Db::run(
                    'UPDATE student_tasks SET completed = ?, title = ?, due_date = ?, completed_at = CASE WHEN ? = 1 THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id = ? AND user_id = ?',
                    [$completed, $title, $dueDate, $completed, $req->params['id'], $req->user['id']]
                );
                $task = Db::get('SELECT * FROM student_tasks WHERE id = ?', [$req->params['id']]);
                Response::json(['task' => $task]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update task.'], 500);
            }
        });

        $r->delete('/tasks/{id}', function (Request $req): void {
            try {
                Db::run('DELETE FROM student_tasks WHERE id = ? AND user_id = ?', [$req->params['id'], $req->user['id']]);
                Response::json(['message' => 'Task removed.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to delete task.'], 500);
            }
        });

        $r->post('/coursework/{announcementId}/submit', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $notes = $req->input('notes');
                Db::run(
                    "REPLACE INTO announcement_submissions (announcement_id, student_id, notes, status, submitted_at) VALUES (?, ?, ?, 'Submitted', CURRENT_TIMESTAMP)",
                    [$req->params['announcementId'], $ctx['student']['id'], js_or($notes, 'Completed via MyStudent portal')]
                );
                Response::json(['message' => 'Coursework marked as submitted.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to submit coursework.'], 500);
            }
        });

        // ── GET /api/student/announcements
        $r->get('/announcements', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $subjectIdRaw = $req->qStr('subject_id');
                $subjectId = js_truthy($subjectIdRaw) ? js_num($subjectIdRaw) : null;
                $catRaw = $req->qStr('category');
                $category = (js_truthy($catRaw) && $catRaw !== 'All') ? $catRaw : null;
                $searchRaw = $req->qStr('search');
                $search = js_truthy($searchRaw) ? mb_strtolower(js_trim($searchRaw), 'UTF-8') : '';
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subIds = array_map(static fn($s) => $s['id'], $enrolled);
                $inClause = count($subIds) > 0 ? 'OR a.subject_id IN (' . implode(',', array_fill(0, count($subIds), '?')) . ')' : '';
                $sql = "SELECT a.*, sub.code AS subject_code, sub.name AS subject_name, u.full_name AS author_name,
                        asub.id AS submission_id, asub.submitted_at
                    FROM announcements a
                    LEFT JOIN subjects sub ON a.subject_id = sub.id
                    LEFT JOIN users u ON a.author_id = u.id
                    LEFT JOIN announcement_submissions asub ON asub.announcement_id = a.id AND asub.student_id = ?
                    WHERE a.status = 'Active' AND (a.subject_id IS NULL {$inClause})";
                $params = [$ctx['student']['id'], ...$subIds];
                if (js_truthy($subjectId)) {
                    $sql .= ' AND a.subject_id = ?';
                    $params[] = $subjectId;
                }
                if (js_truthy($category)) {
                    $sql .= ' AND a.category = ?';
                    $params[] = $category;
                }
                $sql .= ' ORDER BY a.created_at DESC';
                $items = Db::all($sql, $params);
                if ($search !== '') {
                    $items = array_values(array_filter($items, static function ($i) use ($search): bool {
                        $hay = mb_strtolower(($i['title'] ?? '') . ' ' . ($i['content'] ?? '') . ' ' . ($i['subject_code'] ?? '') . ' ' . ($i['subject_name'] ?? ''), 'UTF-8');
                        return str_contains($hay, $search);
                    }));
                }
                $activeFeed = count($items);
                $tasksRequirements = 0;
                $submittedWork = 0;
                $noticesUpdates = 0;
                foreach ($items as $i) {
                    if ($i['category'] === 'Tasks & Requirements') {
                        $tasksRequirements++;
                        if (js_truthy($i['submission_id'])) {
                            $submittedWork++;
                        }
                    } else {
                        $noticesUpdates++;
                    }
                }
                Response::json([
                    'subjects' => array_map(static fn($s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']], $enrolled),
                    'kpis' => [
                        'activeFeed' => $activeFeed,
                        'tasksRequirements' => $tasksRequirements,
                        'submittedWork' => $submittedWork,
                        'noticesUpdates' => $noticesUpdates,
                    ],
                    'announcements' => $items,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load announcements.'], 500);
            }
        });

        // ── GET /api/student/grades
        $r->get('/grades', function (Request $req) use ($getCtx, $getEnrolledSubjects, $computeSummary, $toRating): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $passingThreshold = Policies::number('passing_grade_threshold', 75);
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subjects = [];
                foreach ($enrolled as $sub) {
                    $summary = $computeSummary($sub['id'], $ctx['student']['id'], $passingThreshold);
                    $subjects[] = [
                        'id' => $sub['id'],
                        'code' => $sub['code'],
                        'name' => $sub['name'],
                        'section' => $sub['section'],
                        'teacher_name' => js_or($sub['teacher_name'], 'Faculty Instructor'),
                        ...$summary,
                        'status' => !$summary['hasScores'] ? 'Pending' : ($summary['expectedRating'] <= 3.0 ? 'Passing' : 'Failure'),
                    ];
                }
                $scored = array_values(array_filter($subjects, static fn($s) => $s['hasScores']));
                $expectedPctAvg = 0;
                if (count($scored) > 0) {
                    $sum = 0.0;
                    foreach ($scored as $s) {
                        $sum += $s['expectedPct'];
                    }
                    $expectedPctAvg = js_round(($sum / count($scored)) * 100) / 100;
                }
                $expectedGpa = count($scored) > 0 ? $toRating($expectedPctAvg, $passingThreshold) : 5.0;
                $passingCount = 0;
                $atRiskCount = 0;
                foreach ($scored as $s) {
                    if ($s['expectedRating'] <= 3.0) {
                        $passingCount++;
                    } else {
                        $atRiskCount++;
                    }
                }
                Response::json([
                    'kpis' => [
                        'expectedGpa' => $expectedGpa,
                        'expectedPctAvg' => $expectedPctAvg,
                        'subjectsCount' => count($subjects),
                        'subjectsWithScores' => count($scored),
                        'passingCount' => $passingCount,
                        'atRiskCount' => $atRiskCount,
                    ],
                    'subjects' => $subjects,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to compute grade summary.'], 500);
            }
        });

        // ── GET /api/student/scores
        $r->get('/scores', function (Request $req) use ($getCtx, $getEnrolledSubjects, $toRating): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $passingThreshold = Policies::number('passing_grade_threshold', 75);
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subjectRaw = $req->qStr('subject_id');
                $subjectId = js_truthy($subjectRaw) ? js_num($subjectRaw) : null;
                $periodRaw = $req->qStr('period_id');
                $periodId = js_truthy($periodRaw) ? js_num($periodRaw) : null;
                $componentRaw = $req->qStr('component_id');
                $componentId = js_truthy($componentRaw) ? js_num($componentRaw) : null;

                $periods = js_truthy($subjectId)
                    ? Db::all('SELECT id, name, weight FROM grade_periods WHERE subject_id = ? ORDER BY id ASC', [$subjectId])
                    : [];
                $components = js_truthy($periodId)
                    ? Db::all('SELECT id, name, weight, max_score FROM grade_components WHERE period_id = ? ORDER BY id ASC', [$periodId])
                    : [];
                $subjectsFilter = array_map(static fn($s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']], $enrolled);
                if (!js_truthy($subjectId)) {
                    Response::json([
                        'filters' => ['subjects' => $subjectsFilter, 'periods' => $periods, 'components' => $components],
                        'kpis' => ['averageRating' => null, 'averagePct' => 0, 'evaluatedItems' => 0, 'totalItems' => 0, 'passedAssessments' => 0, 'successRate' => 0],
                        'items' => [],
                    ]);
                    return;
                }
                $sql = 'SELECT gc.id AS component_id, gc.name AS component_name, gc.weight AS component_weight, gc.max_score,
                        gp.id AS period_id, gp.name AS period_name,
                        sub.id AS subject_id, sub.code AS subject_code, sub.name AS subject_name,
                        sc.score, sc.remarks, sc.updated_at
                    FROM grade_components gc
                    JOIN grade_periods gp ON gc.period_id = gp.id
                    JOIN subjects sub ON gp.subject_id = sub.id
                    LEFT JOIN scores sc ON sc.component_id = gc.id AND sc.student_id = ?
                    WHERE gp.subject_id = ?';
                $params = [$ctx['student']['id'], $subjectId];
                if (js_truthy($periodId)) {
                    $sql .= ' AND gp.id = ?';
                    $params[] = $periodId;
                }
                if (js_truthy($componentId)) {
                    $sql .= ' AND gc.id = ?';
                    $params[] = $componentId;
                }
                $sql .= ' ORDER BY gp.id ASC, gc.id ASC';
                $rows = Db::all($sql, $params);
                $items = [];
                foreach ($rows as $row) {
                    $hasScore = $row['score'] !== null;
                    $pct = $hasScore ? js_round((js_num($row['score']) / js_num_or($row['max_score'], 100)) * 10000) / 100 : null;
                    $row['percentage'] = $pct;
                    $row['passed'] = $pct !== null ? ($pct >= $passingThreshold) : null;
                    $items[] = $row;
                }
                $evaluated = array_values(array_filter($items, static fn($i) => $i['percentage'] !== null));
                $passed = array_values(array_filter($evaluated, static fn($i) => $i['passed'] === true));
                $avgPct = 0;
                if (count($evaluated) > 0) {
                    $sum = 0.0;
                    foreach ($evaluated as $i) {
                        $sum += $i['percentage'];
                    }
                    $avgPct = js_round(($sum / count($evaluated)) * 100) / 100;
                }
                Response::json([
                    'filters' => ['subjects' => $subjectsFilter, 'periods' => $periods, 'components' => $components],
                    'kpis' => [
                        'averageRating' => count($evaluated) > 0 ? $toRating($avgPct, $passingThreshold) : null,
                        'averagePct' => $avgPct,
                        'evaluatedItems' => count($evaluated),
                        'totalItems' => count($items),
                        'passedAssessments' => count($passed),
                        'successRate' => count($evaluated) > 0 ? js_round((count($passed) / count($evaluated)) * 100) : 0,
                    ],
                    'items' => $items,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load score summary.'], 500);
            }
        });

        // ── GET /api/student/grade-projector
        $r->get('/grade-projector', function (Request $req) use ($getCtx, $getEnrolledSubjects, $computeSummary): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $enabled = Policies::bool('grade_projection_enabled', true);
                $passingThreshold = Policies::number('passing_grade_threshold', 75);
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subjectRaw = $req->qStr('subject_id');
                $subjectId = js_truthy($subjectRaw) ? js_num($subjectRaw) : null;
                $subjectsList = array_map(static fn($s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']], $enrolled);
                if (!js_truthy($subjectId)) {
                    Response::json([
                        'enabled' => $enabled,
                        'passingThreshold' => $passingThreshold,
                        'subjects' => $subjectsList,
                        'subjectData' => null,
                    ]);
                    return;
                }
                $sub = null;
                foreach ($enrolled as $s) {
                    if (js_num($s['id']) === $subjectId) {
                        $sub = $s;
                        break;
                    }
                }
                if (!$sub) {
                    Response::json(['error' => 'Subject not found in your enrollments.'], 404);
                    return;
                }
                $summary = $computeSummary($sub['id'], $ctx['student']['id'], $passingThreshold);
                Response::json([
                    'enabled' => $enabled,
                    'passingThreshold' => $passingThreshold,
                    'subjects' => $subjectsList,
                    'subjectData' => [
                        'id' => $sub['id'],
                        'code' => $sub['code'],
                        'name' => $sub['name'],
                        ...$summary,
                    ],
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load grade projector.'], 500);
            }
        });

        // ── Attendance Clock In & History
        $r->get('/attendance/clock-in', function (Request $req) use ($getCtx, $getEnrolledSubjects, $todayName): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $clockInEnabled = Policies::bool('attendance_self_clock_in_enabled', true);
                $todayIso = gmdate('Y-m-d');
                $todayNameStr = $todayName();
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subIds = array_map(static fn($s) => $s['id'], $enrolled);
                $schedules = [];
                if (count($subIds) > 0) {
                    $ph = implode(',', array_fill(0, count($subIds), '?'));
                    $schedules = Db::all(
                        "SELECT sc.*, sub.code AS subject_code, sub.name AS subject_name, u.full_name AS teacher_name
                         FROM schedules sc
                         JOIN subjects sub ON sc.subject_id = sub.id
                         LEFT JOIN users u ON COALESCE(sc.teacher_id, sub.teacher_id) = u.id
                         WHERE sc.subject_id IN ({$ph}) AND sc.day = ? AND sc.status = 'Active'
                         ORDER BY sc.time_start ASC",
                        [...$subIds, $todayNameStr]
                    );
                }
                $todayLogs = Db::all('SELECT * FROM attendance WHERE student_id = ? AND date = ?', [$ctx['student']['id'], $todayIso]);
                $logBySubject = [];
                foreach ($todayLogs as $log) {
                    $logBySubject[$log['subject_id']] = $log;
                }
                $sessions = [];
                $recordedCount = 0;
                $openCount = 0;
                foreach ($schedules as $sc) {
                    $existing = $logBySubject[$sc['subject_id']] ?? null;
                    $isCancelled = $sc['schedule_type'] === 'Cancelled';
                    $canClockIn = $clockInEnabled && !$isCancelled && !$existing;
                    if ($existing) {
                        $recordedCount++;
                    }
                    if ($canClockIn) {
                        $openCount++;
                    }
                    $sc['isCancelled'] = $isCancelled;
                    $sc['attendanceRecord'] = $existing;
                    $sc['canClockIn'] = $canClockIn;
                    $sessions[] = $sc;
                }
                Response::json([
                    'clockInEnabled' => $clockInEnabled,
                    'todayDate' => $todayIso,
                    'todayName' => $todayNameStr,
                    'kpis' => [
                        'todaysClasses' => count($sessions),
                        'recordedCount' => $recordedCount,
                        'openForFilingCount' => $openCount,
                        'expiredCount' => 0,
                    ],
                    'sessions' => $sessions,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load clock-in sessions.'], 500);
            }
        });

        $r->post('/attendance/clock-in', function (Request $req) use ($getCtx, $todayName): void {
            try {
                if ($req->user['role'] !== 'student') {
                    Response::json(['error' => 'Only enrolled student accounts can clock in.'], 403);
                    return;
                }
                if (!Policies::bool('attendance_self_clock_in_enabled', true)) {
                    Response::json(['error' => 'Self clock-in is currently disabled by administrator policy.'], 403);
                    return;
                }
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $subjectIdRaw = $req->input('subject_id');
                $scheduleIdRaw = $req->input('schedule_id');
                if (js_falsy($subjectIdRaw) || js_falsy($scheduleIdRaw)) {
                    Response::json(['error' => 'Subject and scheduled class session are required.'], 400);
                    return;
                }
                $subjectId = js_num($subjectIdRaw);
                $scheduleId = js_num($scheduleIdRaw);
                $isInt = static fn($v): bool => is_int($v) || (is_float($v) && is_finite($v) && floor($v) == $v);
                if (!$isInt($subjectId) || !$isInt($scheduleId)) {
                    Response::json(['error' => 'A valid subject and scheduled class session are required.'], 400);
                    return;
                }
                $enrolled = Db::get("SELECT id FROM subject_enrollments WHERE subject_id = ? AND student_id = ? AND status = 'Enrolled'", [$subjectId, $ctx['student']['id']]);
                if (!$enrolled) {
                    Response::json(['error' => 'You are not enrolled in this subject.'], 403);
                    return;
                }
                $todayIso = gmdate('Y-m-d');
                $existing = Db::get('SELECT id FROM attendance WHERE subject_id = ? AND student_id = ? AND date = ?', [$subjectId, $ctx['student']['id'], $todayIso]);
                if ($existing) {
                    Response::json(['error' => 'Attendance already filed for this subject today.'], 409);
                    return;
                }
                $todayNameStr = $todayName();
                $schedule = Db::get(
                    "SELECT sc.*, COALESCE(sc.teacher_id, sub.teacher_id) AS assigned_teacher_id
                     FROM schedules sc
                     JOIN subjects sub ON sub.id = sc.subject_id
                     WHERE sc.id = ? AND sc.subject_id = ? AND sc.status = 'Active'
                       AND (sc.day = ? OR sc.override_date = ?)",
                    [$scheduleId, $subjectId, $todayNameStr, $todayIso]
                );
                if (!$schedule) {
                    Response::json(['error' => 'This class session is not scheduled for today or is no longer active.'], 403);
                    return;
                }
                if ($schedule['schedule_type'] === 'Cancelled') {
                    Response::json(['error' => 'Cannot clock in to a cancelled class session.'], 400);
                    return;
                }
                $graceMin = Policies::number('attendance_grace_minutes', 15);
                $status = 'Present';
                if (js_truthy($schedule['time_start'])) {
                    $parts = explode(':', (string) $schedule['time_start']);
                    $h = js_num($parts[0] ?? null);
                    $m = js_num($parts[1] ?? null);
                    if (!(is_float($h) && is_nan($h)) && !(is_float($m) && is_nan($m))) {
                        $schedMinutes = $h * 60 + $m;
                        $nowMinutes = ((int) gmdate('G')) * 60 + (int) gmdate('i');
                        if ($nowMinutes > $schedMinutes + $graceMin) {
                            $status = 'Tardy';
                        }
                    }
                }
                $clockStr = gmdate('h:i A');
                $newId = Db::insert(
                    "INSERT INTO attendance (subject_id, student_id, date, status, remarks, teacher_id, clock_in_time, source) VALUES (?, ?, ?, ?, ?, ?, ?, 'Student')",
                    [
                        $subjectId,
                        $ctx['student']['id'],
                        $todayIso,
                        $status,
                        $status === 'Tardy' ? "Filed via MyStudent ({$graceMin}m grace window exceeded)" : 'Verified check-in via MyStudent',
                        $schedule['assigned_teacher_id'] ?? null,
                        $clockStr,
                    ]
                );
                Audit::log('STUDENT_CLOCK_IN', 'attendance', (string) $newId, "Student {$ctx['student']['student_id']} clocked in for subject #{$subjectId} as {$status}", $req->user['full_name'], (int) $req->user['id']);
                Response::json([
                    'id' => $newId,
                    'status' => $status,
                    'clock_in_time' => $clockStr,
                    'message' => "Clock-in recorded as {$status} at {$clockStr}.",
                ], 201);
            } catch (Throwable $e) {
                if ($e instanceof PDOException) {
                    $code = $e->errorInfo[1] ?? null;
                    if ($code === 1062 || str_contains($e->getMessage(), 'UNIQUE constraint failed') || str_contains($e->getMessage(), 'Duplicate entry')) {
                        Response::json(['error' => 'Attendance already filed for this subject today.'], 409);
                        return;
                    }
                }
                Response::json(['error' => 'Failed to file attendance.'], 500);
            }
        });

        $r->get('/attendance/history', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $searchRaw = $req->qStr('search');
                $search = js_truthy($searchRaw) ? mb_strtolower(js_trim($searchRaw), 'UTF-8') : '';
                $records = Db::all(
                    'SELECT a.*, sub.code AS subject_code, sub.name AS subject_name
                     FROM attendance a JOIN subjects sub ON a.subject_id = sub.id
                     WHERE a.student_id = ? ORDER BY a.date DESC, a.id DESC',
                    [$ctx['student']['id']]
                );
                if ($search !== '') {
                    $records = array_values(array_filter($records, static function ($r) use ($search): bool {
                        $hay = mb_strtolower(($r['subject_code'] ?? '') . ' ' . ($r['subject_name'] ?? '') . ' ' . ($r['status'] ?? '') . ' ' . ($r['date'] ?? ''), 'UTF-8');
                        return str_contains($hay, $search);
                    }));
                }
                $totalLogs = count($records);
                $presentCount = 0;
                $tardyCount = 0;
                $absentCount = 0;
                foreach ($records as $rec) {
                    if ($rec['status'] === 'Present' || $rec['status'] === 'Excused') {
                        $presentCount++;
                    } elseif ($rec['status'] === 'Tardy') {
                        $tardyCount++;
                    } elseif ($rec['status'] === 'Absent') {
                        $absentCount++;
                    }
                }
                $attendanceRate = $totalLogs > 0 ? js_round((($presentCount + $tardyCount) / $totalLogs) * 1000) / 10 : 100;
                Response::json([
                    'kpis' => [
                        'totalLogs' => $totalLogs,
                        'presentCount' => $presentCount,
                        'tardyCount' => $tardyCount,
                        'absentCount' => $absentCount,
                        'attendanceRate' => $attendanceRate,
                    ],
                    'records' => $records,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load attendance history.'], 500);
            }
        });

        // ── Absence Requests
        $r->get('/absence-requests', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $statusRaw = $req->qStr('status');
                $statusFilter = js_truthy($statusRaw) ? (string) $statusRaw : '';
                $searchRaw = $req->qStr('search');
                $search = js_truthy($searchRaw) ? mb_strtolower(js_trim($searchRaw), 'UTF-8') : '';
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $allRequests = Db::all(
                    'SELECT ar.*, sub.code AS subject_code, sub.name AS subject_name
                     FROM absence_requests ar JOIN subjects sub ON ar.subject_id = sub.id
                     WHERE ar.student_id = ? ORDER BY ar.created_at DESC',
                    [$ctx['student']['id']]
                );
                $filtered = $allRequests;
                if ($statusFilter !== '' && $statusFilter !== 'All Statuses') {
                    $filtered = array_values(array_filter($filtered, static fn($r) => $r['status'] === $statusFilter));
                }
                if ($search !== '') {
                    $filtered = array_values(array_filter($filtered, static function ($r) use ($search): bool {
                        $hay = mb_strtolower(($r['subject_code'] ?? '') . ' ' . ($r['subject_name'] ?? '') . ' ' . ($r['reason'] ?? '') . ' ' . ($r['status'] ?? ''), 'UTF-8');
                        return str_contains($hay, $search);
                    }));
                }
                $pending = 0;
                $approved = 0;
                $denied = 0;
                foreach ($allRequests as $ar) {
                    if ($ar['status'] === 'Pending') {
                        $pending++;
                    } elseif ($ar['status'] === 'Approved') {
                        $approved++;
                    } elseif ($ar['status'] === 'Denied') {
                        $denied++;
                    }
                }
                Response::json([
                    'subjects' => array_map(static fn($s) => ['id' => $s['id'], 'code' => $s['code'], 'name' => $s['name']], $enrolled),
                    'kpis' => [
                        'totalRequests' => count($allRequests),
                        'pendingCount' => $pending,
                        'approvedCount' => $approved,
                        'deniedCount' => $denied,
                    ],
                    'requests' => $filtered,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load absence requests.'], 500);
            }
        });

        $r->post('/absence-requests', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $subjectId = $req->input('subject_id');
                $dateFrom = $req->input('date_from');
                $dateTo = $req->input('date_to');
                $reason = $req->input('reason');
                if (js_falsy($subjectId) || js_falsy($dateFrom) || js_falsy($dateTo) || !is_string($reason) || js_trim($reason) === '') {
                    Response::json(['error' => 'Subject, start date, end date, and reason are required.'], 400);
                    return;
                }
                $sub = Db::get('SELECT id, teacher_id, code FROM subjects WHERE id = ?', [$subjectId]);
                if (!$sub) {
                    Response::json(['error' => 'Subject not found.'], 404);
                    return;
                }
                $newId = Db::insert(
                    "INSERT INTO absence_requests (student_id, subject_id, date_from, date_to, reason, status, teacher_id) VALUES (?, ?, ?, ?, ?, 'Pending', ?)",
                    [$ctx['student']['id'], $subjectId, $dateFrom, $dateTo, js_trim($reason), $sub['teacher_id'] ?? null]
                );
                Audit::log(
                    'STUDENT_ABSENCE_REQUEST',
                    'absence_requests',
                    (string) $newId,
                    "Student {$ctx['student']['student_id']} filed an absence request for subject #{$subjectId}",
                    $req->user['full_name'],
                    (int) $req->user['id']
                );
                if (js_truthy($sub['teacher_id'])) {
                    Db::run(
                        "INSERT INTO notifications (user_id, title, message, type, link_tab) VALUES (?, ?, ?, 'info', 'faculty-absence-requests')",
                        [
                            $sub['teacher_id'],
                            'New Absence Request',
                            $ctx['student']['first_name'] . ' ' . $ctx['student']['last_name'] . ' filed an absence request for ' . $sub['code'] . '.',
                        ]
                    );
                }
                Response::json(['id' => $newId, 'message' => 'Absence request filed successfully.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to submit absence request.'], 500);
            }
        });

        // ── Peer Reviewers, Course Feedback, Freedom Wall, Teams, Ranking
        $r->get('/peer-reviewers', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subjectRaw = $req->qStr('subject_id');
                $subjectId = js_truthy($subjectRaw) ? js_num($subjectRaw) : null;
                $sql = 'SELECT pr.*, sub.code AS subject_code, sub.name AS subject_name, u.full_name AS author_name
                    FROM peer_reviewers pr
                    LEFT JOIN subjects sub ON pr.subject_id = sub.id
                    LEFT JOIN users u ON pr.author_user_id = u.id';
                $params = [];
                if (js_truthy($subjectId)) {
                    $sql .= ' WHERE pr.subject_id = ?';
                    $params[] = $subjectId;
                }
                $sql .= ' ORDER BY pr.helpful_count DESC, pr.created_at DESC';
                Response::json(['subjects' => $enrolled, 'reviewers' => Db::all($sql, $params)]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load peer reviewers.'], 500);
            }
        });

        $r->post('/peer-reviewers', function (Request $req): void {
            try {
                $subjectId = $req->input('subject_id');
                $title = $req->input('title');
                $topic = $req->input('topic');
                $summary = $req->input('summary');
                $resourceLink = $req->input('resource_link');
                if (!is_string($title) || js_trim($title) === '' || !is_string($summary) || js_trim($summary) === '') {
                    Response::json(['error' => 'Title and study summary are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO peer_reviewers (subject_id, author_user_id, title, topic, summary, resource_link) VALUES (?, ?, ?, ?, ?, ?)',
                    [
                        js_or($subjectId, null),
                        $req->user['id'],
                        js_trim($title),
                        (is_string($topic) && js_trim($topic) !== '') ? js_trim($topic) : null,
                        js_trim($summary),
                        (is_string($resourceLink) && js_trim($resourceLink) !== '') ? js_trim($resourceLink) : null,
                    ]
                );
                Response::json(['id' => $newId, 'message' => 'Peer reviewer shared.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to publish peer reviewer.'], 500);
            }
        });

        $r->post('/peer-reviewers/{id}/helpful', function (Request $req): void {
            try {
                Db::run('UPDATE peer_reviewers SET helpful_count = helpful_count + 1 WHERE id = ?', [$req->params['id']]);
                Response::json(['message' => 'Upvoted reviewer.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to upvote reviewer.'], 500);
            }
        });

        $r->get('/feedback', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $items = Db::all(
                    'SELECT cf.*, sub.code AS subject_code, sub.name AS subject_name
                     FROM course_feedback cf JOIN subjects sub ON cf.subject_id = sub.id
                     WHERE cf.student_id = ? ORDER BY cf.created_at DESC',
                    [$ctx['student']['id']]
                );
                Response::json(['subjects' => $enrolled, 'feedback' => $items]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load course feedback.'], 500);
            }
        });

        $r->post('/feedback', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $subjectId = $req->input('subject_id');
                $rating = $req->input('rating');
                $comment = $req->input('comment');
                $isAnonymous = $req->input('is_anonymous');
                if (js_falsy($subjectId) || js_falsy($rating) || !is_string($comment) || js_trim($comment) === '') {
                    Response::json(['error' => 'Subject, rating, and feedback comment are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO course_feedback (student_id, subject_id, rating, comment, is_anonymous) VALUES (?, ?, ?, ?, ?)',
                    [
                        $ctx['student']['id'],
                        $subjectId,
                        js_min(5, js_max(1, js_num($rating))),
                        js_trim($comment),
                        js_truthy($isAnonymous) ? 1 : 0,
                    ]
                );
                Response::json(['id' => $newId, 'message' => 'Feedback submitted. Thank you!'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to submit course feedback.'], 500);
            }
        });

        $r->get('/freedom-wall', function (Request $req): void {
            try {
                $posts = Db::all("
                    SELECT fw.id, fw.content, fw.is_anonymous, fw.created_at,
                        CASE WHEN fw.is_anonymous = 1 THEN 'Anonymous' ELSE COALESCE(u.full_name, 'ZPPSU Member') END AS poster_name,
                        sub.code AS subject_code, sub.name AS subject_name
                    FROM freedom_wall fw
                    LEFT JOIN users u ON fw.poster_id = u.id
                    LEFT JOIN subjects sub ON fw.subject_id = sub.id
                    ORDER BY fw.created_at DESC LIMIT 100
                ");
                Response::json([
                    'allowAnonymous' => Policies::bool('allow_anonymous_freedom_wall', true),
                    'posts' => $posts,
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load freedom wall.'], 500);
            }
        });

        $r->post('/freedom-wall', function (Request $req): void {
            try {
                $content = $req->input('content');
                $isAnonymous = $req->input('is_anonymous');
                $subjectId = $req->input('subject_id');
                if (!is_string($content) || js_trim($content) === '') {
                    Response::json(['error' => 'Post content is required.'], 400);
                    return;
                }
                $allowAnon = Policies::bool('allow_anonymous_freedom_wall', true);
                $anonFlag = $allowAnon && js_truthy($isAnonymous) ? 1 : 0;
                $newId = Db::insert(
                    'INSERT INTO freedom_wall (poster_id, content, is_anonymous, subject_id) VALUES (?, ?, ?, ?)',
                    [$req->user['id'], js_trim($content), $anonFlag, $subjectId ?? null]
                );
                Response::json(['id' => $newId, 'message' => 'Post published.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to publish post.'], 500);
            }
        });

        $r->get('/teams', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $teams = Db::all(
                    'SELECT tg.*, sub.code AS subject_code, sub.name AS subject_name, tm_me.role AS my_role
                     FROM team_members tm_me
                     JOIN team_groups tg ON tm_me.team_id = tg.id
                     JOIN subjects sub ON tg.subject_id = sub.id
                     WHERE tm_me.student_id = ?
                     ORDER BY tg.created_at DESC',
                    [$ctx['student']['id']]
                );
                $enriched = [];
                foreach ($teams as $t) {
                    $members = Db::all(
                        'SELECT st.id, st.student_id AS student_code, st.first_name, st.last_name, tm.role
                         FROM team_members tm JOIN students st ON tm.student_id = st.id
                         WHERE tm.team_id = ?',
                        [$t['id']]
                    );
                    $t['members'] = $members;
                    $enriched[] = $t;
                }
                Response::json(['teams' => $enriched]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load team contributions.'], 500);
            }
        });

        $r->get('/ranking', function (Request $req) use ($getCtx, $getEnrolledSubjects): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $enrolled = $getEnrolledSubjects($ctx['student']['id']);
                $subjectRaw = $req->qStr('subject_id');
                $subjectId = js_truthy($subjectRaw) ? js_num($subjectRaw) : ($enrolled[0]['id'] ?? null);
                if (!js_truthy($subjectId)) {
                    Response::json(['subjects' => $enrolled, 'rankings' => [], 'myStudentId' => $ctx['student']['id']]);
                    return;
                }
                $rankings = Db::all(
                    "SELECT st.id, st.student_id AS student_code, st.first_name, st.last_name,
                        ROUND(AVG((sc.score / gc.max_score) * 100), 2) AS average_pct,
                        RANK() OVER (ORDER BY AVG((sc.score / gc.max_score) * 100) DESC) AS `rank`
                     FROM scores sc
                     JOIN students st ON sc.student_id = st.id
                     JOIN grade_components gc ON sc.component_id = gc.id
                     JOIN grade_periods gp ON gc.period_id = gp.id
                     WHERE gp.subject_id = ?
                     GROUP BY st.id
                     ORDER BY `rank` ASC
                     LIMIT 15",
                    [$subjectId]
                );
                Response::json([
                    'subjects' => $enrolled,
                    'selectedSubjectId' => $subjectId,
                    'rankings' => $rankings,
                    'myStudentId' => $ctx['student']['id'],
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load academic ranking.'], 500);
            }
        });

        // ── Notifications
        $r->get('/notifications', function (Request $req): void {
            try {
                $items = Db::all(
                    'SELECT * FROM notifications WHERE user_id = ? ORDER BY is_read ASC, created_at DESC LIMIT 20',
                    [$req->user['id']]
                );
                $unreadCount = 0;
                foreach ($items as $n) {
                    if (!js_truthy($n['is_read'])) {
                        $unreadCount++;
                    }
                }
                Response::json(['notifications' => $items, 'unreadCount' => $unreadCount]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load notifications.'], 500);
            }
        });

        $r->patch('/notifications/read', function (Request $req): void {
            try {
                Db::run('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$req->user['id']]);
                Response::json(['message' => 'All notifications marked as read.']);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update notifications.'], 500);
            }
        });

        // ── Profile & Password
        $r->get('/profile', function (Request $req) use ($getCtx): void {
            try {
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $ur = $ctx['userRow'];
                $strands = Db::all('SELECT id, code, name, track FROM strands WHERE active = 1 ORDER BY id ASC');
                $sections = Db::all("SELECT id, name, grade_level, strand_id FROM academic_sections WHERE status = 'Active' ORDER BY grade_level, name");
                Response::json([
                    'user' => [
                        'id' => $ur['id'],
                        'username' => $ur['username'],
                        'email' => $ur['email'],
                        'full_name' => $ur['full_name'],
                        'role' => $ur['role'],
                        'account_status' => $ur['account_status'],
                        'avatar_url' => js_or($ur['avatar_url'], null),
                    ],
                    'student' => $ctx['student'],
                    'strands' => $strands,
                    'sections' => $sections,
                    'allowProfileEdits' => Policies::bool('allow_student_profile_edits', true),
                    'minPasswordLength' => Policies::number('min_password_length', 8),
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to load profile.'], 500);
            }
        });

        $r->put('/profile/avatar', function (Request $req) use ($getCtx): void {
            try {
                if (!Policies::bool('allow_student_profile_edits', true)) {
                    Response::json(['error' => 'Student profile editing is locked by administrator policy.'], 403);
                    return;
                }
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $hasAvatar = array_key_exists('avatar_url', $req->body);
                $rawAvatar = $req->input('avatar_url');
                if ($hasAvatar && $rawAvatar !== null && !is_string($rawAvatar)) {
                    Response::json(['error' => 'Profile picture must be an image.'], 400);
                    return;
                }
                $avatarUrl = null;
                if (is_string($rawAvatar) && js_trim($rawAvatar) !== '') {
                    $candidate = js_trim($rawAvatar);
                    if (js_strlen($candidate) > 90000) {
                        Response::json(['error' => 'That image is too large. Please choose a smaller photo.'], 400);
                        return;
                    }
                    if (!Security::isSupportedAvatarDataUrl($candidate)) {
                        Response::json(['error' => 'Please choose a valid PNG, JPG, WEBP, or GIF image.'], 400);
                        return;
                    }
                    $avatarUrl = $candidate;
                }
                Db::run('UPDATE users SET avatar_url = ? WHERE id = ?', [$avatarUrl, $ctx['userRow']['id']]);
                Audit::log(
                    'UPDATE_PROFILE_AVATAR',
                    'users',
                    (string) $ctx['userRow']['id'],
                    $avatarUrl ? 'Student updated profile picture' : 'Student removed profile picture',
                    $ctx['userRow']['full_name'],
                    (int) $ctx['userRow']['id']
                );
                $updatedUser = Db::get('SELECT avatar_url FROM users WHERE id = ?', [$ctx['userRow']['id']]);
                Response::json([
                    'message' => $avatarUrl ? 'Profile picture updated.' : 'Profile picture removed.',
                    'avatar_url' => js_or($updatedUser['avatar_url'] ?? null, null),
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update profile picture.'], 500);
            }
        });

        $r->put('/profile', function (Request $req) use ($getCtx): void {
            try {
                if (!Policies::bool('allow_student_profile_edits', true)) {
                    Response::json(['error' => 'Student profile editing is locked by administrator policy.'], 403);
                    return;
                }
                $ctx = $getCtx($req);
                if (!$ctx || !$ctx['student']) {
                    Response::json(['error' => 'Student record not found.'], 404);
                    return;
                }
                $ur = $ctx['userRow'];
                $st = $ctx['student'];
                $fullName = $req->input('full_name');
                $username = $req->input('username');
                $email = $req->input('email');
                $gender = $req->input('gender');
                $strandId = $req->input('strand_id');
                $gradeLevel = $req->input('grade_level');
                $section = $req->input('section');
                $contactNumber = $req->input('contact_number');

                if (js_truthy($username) && is_string($username) && js_trim($username) !== $ur['username']) {
                    $dup = Db::get('SELECT id FROM users WHERE username = ? AND id != ?', [js_trim($username), $ur['id']]);
                    if ($dup) {
                        Response::json(['error' => 'Username is already taken.'], 400);
                        return;
                    }
                }
                if (js_truthy($email) && is_string($email) && js_trim($email) !== $ur['email']) {
                    $dup = Db::get('SELECT id FROM users WHERE email = ? AND id != ?', [js_trim($email), $ur['id']]);
                    if ($dup) {
                        Response::json(['error' => 'Email is already in use.'], 400);
                        return;
                    }
                }
                $fnTrim = is_string($fullName) ? js_trim($fullName) : '';
                $unTrim = is_string($username) ? js_trim($username) : '';
                $emTrim = is_string($email) ? js_trim($email) : '';
                $nextFullName = $fnTrim !== '' ? $fnTrim : $ur['full_name'];
                $nextUsername = $unTrim !== '' ? $unTrim : $ur['username'];
                $nextEmail = $emTrim !== '' ? $emTrim : $ur['email'];

                Db::run('UPDATE users SET full_name = ?, username = ?, email = ? WHERE id = ?', [$nextFullName, $nextUsername, $nextEmail, $ur['id']]);

                $cleanedName = preg_replace('/\(.*\)/', ' ', $nextFullName);
                $cleanedName = preg_replace('/\s+/', ' ', $cleanedName);
                $cleanedName = js_trim($cleanedName);
                $commaIndex = strpos($cleanedName, ',');
                $fn = $st['first_name'];
                $ln = $st['last_name'];
                if ($commaIndex !== false) {
                    $lastPart = js_trim(substr($cleanedName, 0, $commaIndex));
                    $firstPart = js_trim(substr($cleanedName, $commaIndex + 1));
                    if ($lastPart !== '') {
                        $ln = $lastPart;
                    }
                    if ($firstPart !== '') {
                        $fn = $firstPart;
                    }
                } else {
                    $parts = array_values(array_filter(explode(' ', $cleanedName), static fn($p) => $p !== ''));
                    if (count($parts) > 0) {
                        $fn = $parts[0];
                        $ln = count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : $st['last_name'];
                    }
                }
                Db::run(
                    'UPDATE students SET first_name = ?, last_name = ?, gender = ?, strand_id = ?, grade_level = ?, section = ?, email = ?, contact_number = ? WHERE id = ?',
                    [
                        $fn,
                        $ln,
                        js_or($gender, $st['gender']),
                        js_truthy($strandId) ? js_num($strandId) : $st['strand_id'],
                        js_truthy($gradeLevel) ? js_num($gradeLevel) : $st['grade_level'],
                        js_or($section, $st['section']),
                        $nextEmail,
                        $contactNumber ?? $st['contact_number'],
                        $st['id'],
                    ]
                );
                Audit::log('UPDATE_STUDENT_PROFILE', 'students', (string) $st['id'], "Student {$nextUsername} updated profile details", $nextFullName, (int) $ur['id']);
                $updatedUser = Db::get('SELECT * FROM users WHERE id = ?', [$ur['id']]);
                Response::json([
                    'message' => 'Profile changes saved successfully.',
                    'student' => Auth::resolveStudentProfile($updatedUser),
                ]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update profile.'], 500);
            }
        });

        $r->put('/password', function (Request $req): void {
            try {
                $currentPassword = $req->input('currentPassword');
                $newPassword = $req->input('newPassword');
                $minLen = Policies::number('min_password_length', 8);
                if (js_falsy($currentPassword) || js_falsy($newPassword)) {
                    Response::json(['error' => 'Current password and new password are required.'], 400);
                    return;
                }
                if (js_strlen(js_str($newPassword)) < $minLen) {
                    Response::json(['error' => 'New password must be at least ' . js_str($minLen) . ' characters.'], 400);
                    return;
                }
                $userRow = Db::get('SELECT * FROM users WHERE id = ?', [$req->user['id']]);
                if (!$userRow || !is_string($currentPassword) || !password_verify($currentPassword, $userRow['password_hash'])) {
                    Response::json(['error' => 'Current password is incorrect.'], 401);
                    return;
                }
                $hash = password_hash(js_str($newPassword), PASSWORD_BCRYPT, ['cost' => 12]);
                $nextTokenVersion = (int) ($userRow['token_version'] ?? 0) + 1;
                Db::run('UPDATE users SET password_hash = ?, token_version = ? WHERE id = ?', [$hash, $nextTokenVersion, $userRow['id']]);
                Audit::log('UPDATE_PASSWORD', 'users', (string) $userRow['id'], "User {$userRow['username']} updated account password", $userRow['full_name'], (int) $userRow['id']);
                $sessionHours = max(1, min(168, (float) Policies::number('jwt_session_hours', 24)));
                $token = Auth::createToken([
                    'id' => (int) $userRow['id'],
                    'username' => $userRow['username'],
                    'email' => $userRow['email'],
                    'role' => $userRow['role'],
                    'full_name' => $userRow['full_name'],
                    'token_version' => $nextTokenVersion,
                ], (int) round($sessionHours * 3600));
                Response::json(['message' => 'Password updated successfully. Other active sessions were signed out.', 'token' => $token]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to update password.'], 500);
            }
        });
    });
};
