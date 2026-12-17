<?php
declare(strict_types=1);

return function (Router $router): void {
    $admin = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];

    $router->get('/api/students', function (Request $req): void {
        try {
            $searchRaw = $req->qStr('search');
            $search = js_truthy($searchRaw) ? js_trim((string) $searchRaw) : '';
            $strandRaw = $req->qStr('strandId');
            $strandId = js_truthy($strandRaw) ? js_num($strandRaw) : null;
            $gradeRaw = $req->qStr('gradeLevel');
            $gradeLevel = js_truthy($gradeRaw) ? js_num($gradeRaw) : null;
            $statusRaw = $req->qStr('status');
            $status = js_truthy($statusRaw) ? js_trim((string) $statusRaw) : '';
            $page = max(1, js_num_or($req->qStr('page'), 1));
            $limit = max(1, min(100, js_num_or($req->qStr('limit'), 20)));
            $pageInt = js_int($page);
            $limitInt = js_int($limit);
            $offset = ($pageInt - 1) * $limitInt;

            $where = [];
            $params = [];
            if ($search !== '') {
                $where[] = '(st.student_id LIKE ? OR st.first_name LIKE ? OR st.last_name LIKE ? OR st.section LIKE ?)';
                $term = "%{$search}%";
                array_push($params, $term, $term, $term, $term);
            }
            if (js_truthy($strandId)) {
                $where[] = 'st.strand_id = ?';
                $params[] = $strandId;
            }
            if (js_truthy($gradeLevel)) {
                $where[] = 'st.grade_level = ?';
                $params[] = $gradeLevel;
            }
            if ($status !== '') {
                $where[] = 'st.status = ?';
                $params[] = $status;
            }
            $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
            $totalCount = (int) Db::value("SELECT COUNT(*) FROM students st JOIN strands s ON st.strand_id = s.id {$whereSql}", $params);
            $students = Db::all("
                SELECT
                    st.id, st.student_id, st.first_name, st.last_name, st.gender, st.grade_level,
                    st.strand_id, s.code AS strand_code, s.name AS strand_name, s.color AS strand_color,
                    st.section, st.status, st.contact_number, st.email, st.enrollment_date, st.created_at
                FROM students st
                JOIN strands s ON st.strand_id = s.id
                {$whereSql}
                ORDER BY st.id DESC
                LIMIT ? OFFSET ?
            ", [...$params, $limitInt, $offset]);

            Response::json([
                'students' => $students,
                'pagination' => [
                    'page' => $pageInt,
                    'limit' => $limitInt,
                    'total' => $totalCount,
                    'totalPages' => (int) ceil($totalCount / $limitInt),
                ],
            ]);
        } catch (Throwable $e) {
            error_log('Error fetching students: ' . $e->getMessage());
            Response::json(['error' => 'Failed to retrieve student records.'], 500);
        }
    }, $admin);

    $router->get('/api/students/export/csv', function (Request $req): void {
        try {
            $students = Db::all("
                SELECT st.student_id, st.first_name, st.last_name, st.gender, st.grade_level,
                    s.code AS strand, st.section, st.status, st.contact_number, st.email, st.enrollment_date
                FROM students st
                JOIN strands s ON st.strand_id = s.id
                ORDER BY st.grade_level ASC, s.code ASC, st.last_name ASC
            ");
            $headers = ['Student ID', 'First Name', 'Last Name', 'Gender', 'Grade Level', 'Strand', 'Section', 'Status', 'Contact Number', 'Email', 'Enrollment Date'];
            $rows = [];
            foreach ($students as $s) {
                $cells = [
                    $s['student_id'],
                    $s['first_name'],
                    $s['last_name'],
                    $s['gender'],
                    $s['grade_level'],
                    $s['strand'],
                    $s['section'],
                    $s['status'],
                    $s['contact_number'],
                    $s['email'],
                    $s['enrollment_date'],
                ];
                $rows[] = implode(',', array_map([Security::class, 'toCsvCell'], $cells));
            }
            $csv = implode("\r\n", array_merge([implode(',', $headers)], $rows));
            Response::setHeader('Content-Type', 'text/csv; charset=utf-8');
            Response::setHeader('Content-Disposition', 'attachment; filename="ZPPSU_SHS_Students_' . gmdate('Y-m-d') . '.csv"');
            http_response_code(200);
            echo $csv;
        } catch (Throwable $e) {
            Response::json(['error' => 'Failed to export student data.'], 500);
        }
    }, $admin);

    $router->get('/api/students/{id}', function (Request $req): void {
        try {
            $student = Db::get(
                'SELECT st.*, s.code AS strand_code, s.name AS strand_name FROM students st JOIN strands s ON st.strand_id = s.id WHERE st.id = ?',
                [$req->params['id']]
            );
            if (!$student) {
                Response::json(['error' => 'Student record not found.'], 404);
                return;
            }
            Response::json(['student' => $student]);
        } catch (Throwable $e) {
            Response::json(['error' => 'Failed to fetch student record.'], 500);
        }
    }, $admin);

    $router->post('/api/students', function (Request $req): void {
        try {
            $firstName = $req->input('first_name');
            $lastName = $req->input('last_name');
            $gradeLevel = $req->input('grade_level');
            $strandId = $req->input('strand_id');
            $section = $req->input('section');
            if (js_falsy($firstName) || js_falsy($lastName) || js_falsy($gradeLevel) || js_falsy($strandId) || js_falsy($section)) {
                Response::json(['error' => 'Missing required student information.'], 400);
                return;
            }
            $finalId = $req->input('student_id');
            if (js_falsy($finalId)) {
                $strand = Db::get('SELECT code FROM strands WHERE id = ?', [$strandId]);
                $strandCode = $strand ? $strand['code'] : 'SHS';
                $count = (int) Db::value('SELECT COUNT(*) FROM students') + 1;
                $finalId = '2026-' . $strandCode . '-' . str_pad((string) $count, 3, '0', STR_PAD_LEFT);
            }
            $duplicate = Db::get('SELECT id FROM students WHERE student_id = ?', [$finalId]);
            if ($duplicate) {
                Response::json(['error' => "Student ID \"{$finalId}\" is already registered."], 400);
                return;
            }
            $newId = Db::insert(
                'INSERT INTO students (student_id, first_name, last_name, gender, grade_level, strand_id, section, status, contact_number, email, enrollment_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $finalId,
                    $firstName,
                    $lastName,
                    js_or($req->input('gender'), 'Other'),
                    js_num($gradeLevel),
                    js_num($strandId),
                    $section,
                    js_or($req->input('status'), 'Enrolled'),
                    js_or($req->input('contact_number'), ''),
                    js_or($req->input('email'), ''),
                    js_or($req->input('enrollment_date'), gmdate('Y-m-d')),
                ]
            );
            Audit::log('CREATE_STUDENT', 'students', (string) $newId, "Enrolled student {$firstName} {$lastName} ({$finalId})", $req->user['full_name'], (int) $req->user['id']);
            $created = Db::get(
                'SELECT st.*, s.code AS strand_code, s.name AS strand_name FROM students st JOIN strands s ON st.strand_id = s.id WHERE st.id = ?',
                [$newId]
            );
            Response::json(['student' => $created, 'message' => 'Student successfully registered.'], 201);
        } catch (Throwable $e) {
            Response::json(['error' => Db::message($e, 'students') ?: 'Failed to create student record.'], 500);
        }
    }, $admin);

    $router->put('/api/students/{id}', function (Request $req): void {
        try {
            $studentId = $req->params['id'];
            $existing = Db::get('SELECT * FROM students WHERE id = ?', [$studentId]);
            if (!$existing) {
                Response::json(['error' => 'Student not found.'], 404);
                return;
            }
            $pick = static function (string $key) use ($req, $existing) {
                if (!array_key_exists($key, $req->body)) {
                    return $existing[$key];
                }
                return $req->body[$key] ?? $existing[$key];
            };
            $firstName = $pick('first_name');
            $lastName = $pick('last_name');
            Db::run(
                'UPDATE students SET student_id = ?, first_name = ?, last_name = ?, gender = ?, grade_level = ?, strand_id = ?, section = ?, status = ?, contact_number = ?, email = ?, enrollment_date = ? WHERE id = ?',
                [
                    $pick('student_id'),
                    $firstName,
                    $lastName,
                    $pick('gender'),
                    array_key_exists('grade_level', $req->body) ? js_num($req->body['grade_level']) : $existing['grade_level'],
                    array_key_exists('strand_id', $req->body) ? js_num($req->body['strand_id']) : $existing['strand_id'],
                    $pick('section'),
                    $pick('status'),
                    $pick('contact_number'),
                    $pick('email'),
                    $pick('enrollment_date'),
                    $studentId,
                ]
            );
            Audit::log('UPDATE_STUDENT', 'students', (string) $studentId, 'Updated student ' . js_or($req->input('first_name'), $existing['first_name']) . ' ' . js_or($req->input('last_name'), $existing['last_name']), $req->user['full_name'], (int) $req->user['id']);
            $updated = Db::get(
                'SELECT st.*, s.code AS strand_code, s.name AS strand_name FROM students st JOIN strands s ON st.strand_id = s.id WHERE st.id = ?',
                [$studentId]
            );
            Response::json(['student' => $updated, 'message' => 'Student record updated successfully.']);
        } catch (Throwable $e) {
            Response::json(['error' => Db::message($e, 'students') ?: 'Failed to update student record.'], 500);
        }
    }, $admin);

    $router->delete('/api/students/{id}', function (Request $req): void {
        try {
            $studentId = $req->params['id'];
            $existing = Db::get('SELECT * FROM students WHERE id = ?', [$studentId]);
            if (!$existing) {
                Response::json(['error' => 'Student not found.'], 404);
                return;
            }
            Db::run('DELETE FROM students WHERE id = ?', [$studentId]);
            Audit::log('DELETE_STUDENT', 'students', (string) $studentId, "Removed student {$existing['first_name']} {$existing['last_name']} ({$existing['student_id']})", $req->user['full_name'], (int) $req->user['id']);
            Response::json(['message' => "Student {$existing['first_name']} {$existing['last_name']} removed successfully."]);
        } catch (Throwable $e) {
            Response::json(['error' => Db::message($e, 'students') ?: 'Failed to remove student record.'], 500);
        }
    }, $admin);
};
