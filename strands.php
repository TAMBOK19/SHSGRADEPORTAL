<?php
declare(strict_types=1);

return function (Router $router): void {
    $router->group('/api/strands', [], function (Router $r): void {
        $r->get('/', function (Request $req): void {
            try {
                $strands = Db::all("
                    SELECT
                        s.*,
                        COUNT(st.id) AS student_count,
                        CAST(SUM(CASE WHEN st.grade_level = 11 THEN 1 ELSE 0 END) AS SIGNED) AS grade_11_count,
                        CAST(SUM(CASE WHEN st.grade_level = 12 THEN 1 ELSE 0 END) AS SIGNED) AS grade_12_count
                    FROM strands s
                    LEFT JOIN students st ON s.id = st.strand_id
                    GROUP BY s.id
                    ORDER BY s.id ASC
                ");
                Response::json(['strands' => $strands]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to retrieve strands.'], 500);
            }
        });

        $r->get('/{id}', function (Request $req): void {
            try {
                $strand = Db::get("
                    SELECT
                        s.*,
                        COUNT(st.id) AS student_count,
                        CAST(SUM(CASE WHEN st.grade_level = 11 THEN 1 ELSE 0 END) AS SIGNED) AS grade_11_count,
                        CAST(SUM(CASE WHEN st.grade_level = 12 THEN 1 ELSE 0 END) AS SIGNED) AS grade_12_count
                    FROM strands s
                    LEFT JOIN students st ON s.id = st.strand_id
                    WHERE s.id = ?
                    GROUP BY s.id
                ", [$req->params['id']]);
                if (!$strand) {
                    Response::json(['error' => 'Strand not found.'], 404);
                    return;
                }
                Response::json(['strand' => $strand]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to retrieve strand details.'], 500);
            }
        });

        $admin = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];

        $r->post('/', function (Request $req): void {
            try {
                $code = $req->input('code');
                $name = $req->input('name');
                $track = $req->input('track');
                $description = $req->input('description');
                if (js_falsy($code) || js_falsy($name) || js_falsy($track) || js_falsy($description)) {
                    Response::json(['error' => 'Strand code, name, track, and description are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO strands (code, name, track, description, coordinator, color, target_careers, active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)',
                    [
                        $code,
                        $name,
                        $track,
                        $description,
                        js_or($req->input('coordinator'), 'TBA'),
                        js_or($req->input('color'), '#2563eb'),
                        js_or($req->input('target_careers'), ''),
                    ]
                );
                Audit::log('CREATE_STRAND', 'strands', (string) $newId, "Created strand {$code} - {$name}", $req->user['full_name'], (int) $req->user['id']);
                $newStrand = Db::get('SELECT * FROM strands WHERE id = ?', [$newId]);
                Response::json(['strand' => $newStrand, 'message' => 'Strand created successfully.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'strands') ?: 'Failed to create strand.'], 500);
            }
        }, $admin);

        $r->put('/{id}', function (Request $req): void {
            try {
                $id = $req->params['id'];
                $existing = Db::get('SELECT * FROM strands WHERE id = ?', [$id]);
                if (!$existing) {
                    Response::json(['error' => 'Strand not found.'], 404);
                    return;
                }
                $val = static function (string $key) use ($req, $existing) {
                    if (!array_key_exists($key, $req->body)) {
                        return $existing[$key];
                    }
                    return $req->body[$key] ?? $existing[$key];
                };
                $code = $val('code');
                $name = $val('name');
                $track = $val('track');
                $description = $val('description');
                $coordinator = $val('coordinator');
                $color = $val('color');
                $targetCareers = $val('target_careers');
                $active = array_key_exists('active', $req->body)
                    ? (js_truthy($req->body['active']) ? 1 : 0)
                    : $existing['active'];
                Db::run(
                    'UPDATE strands SET code = ?, name = ?, track = ?, description = ?, coordinator = ?, color = ?, target_careers = ?, active = ? WHERE id = ?',
                    [$code, $name, $track, $description, $coordinator, $color, $targetCareers, $active, $id]
                );
                Audit::log('UPDATE_STRAND', 'strands', (string) $id, 'Updated strand ' . js_or($req->input('code'), $existing['code']), $req->user['full_name'], (int) $req->user['id']);
                $updated = Db::get('SELECT * FROM strands WHERE id = ?', [$id]);
                Response::json(['strand' => $updated, 'message' => 'Strand updated successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'strands') ?: 'Failed to update strand.'], 500);
            }
        }, $admin);

        $r->delete('/{id}', function (Request $req): void {
            try {
                $strandId = $req->params['id'];
                $existing = Db::get('SELECT * FROM strands WHERE id = ?', [$strandId]);
                if (!$existing) {
                    Response::json(['error' => 'Strand not found.'], 404);
                    return;
                }
                $studentCount = (int) Db::value('SELECT COUNT(*) FROM students WHERE strand_id = ?', [$strandId]);
                if ($studentCount > 0) {
                    Response::json([
                        'error' => "Cannot delete strand \"{$existing['code']}\" because it currently has {$studentCount} enrolled students. Deactivate it instead.",
                    ], 400);
                    return;
                }
                Db::run('DELETE FROM strands WHERE id = ?', [$strandId]);
                Audit::log('DELETE_STRAND', 'strands', (string) $strandId, 'Deleted strand ' . $existing['code'], $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Strand ' . $existing['code'] . ' deleted successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'strands') ?: 'Failed to delete strand.'], 500);
            }
        }, $admin);
    });
};
