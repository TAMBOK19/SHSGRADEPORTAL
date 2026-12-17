<?php
declare(strict_types=1);

return function (Router $router): void {
    $router->group('/api/rooms', [], function (Router $r): void {
        $r->get('/', function (Request $req): void {
            try {
                $searchRaw = $req->qStr('search');
                $search = js_truthy($searchRaw) ? js_trim((string) $searchRaw) : '';
                $categoryRaw = $req->qStr('category');
                $category = js_truthy($categoryRaw) ? js_trim((string) $categoryRaw) : '';
                $buildingRaw = $req->qStr('buildingId');
                $buildingId = js_truthy($buildingRaw) ? js_num($buildingRaw) : null;
                $floorRaw = $req->qStr('floor');
                $floor = js_truthy($floorRaw) ? js_num($floorRaw) : null;
                $strandRaw = $req->qStr('strand');
                $strand = js_truthy($strandRaw) ? js_trim((string) $strandRaw) : '';

                $where = [];
                $params = [];
                if ($search !== '') {
                    $where[] = '(r.room_number LIKE ? OR r.name LIKE ? OR r.assigned_personnel LIKE ? OR r.description LIKE ? OR l.name LIKE ?)';
                    $term = "%{$search}%";
                    array_push($params, $term, $term, $term, $term, $term);
                }
                if ($category !== '') {
                    $where[] = 'r.category = ?';
                    $params[] = $category;
                }
                if (js_truthy($buildingId)) {
                    $where[] = 'r.building_id = ?';
                    $params[] = $buildingId;
                }
                if (js_truthy($floor)) {
                    $where[] = 'r.floor = ?';
                    $params[] = $floor;
                }
                if ($strand !== '') {
                    $where[] = 'r.assigned_strand = ?';
                    $params[] = $strand;
                }
                $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
                $rooms = Db::all("
                    SELECT
                        r.*,
                        l.name AS building_name,
                        l.code AS building_code,
                        l.color AS building_color,
                        l.map_x AS building_x,
                        l.map_y AS building_y
                    FROM rooms r
                    JOIN locations l ON r.building_id = l.id
                    {$whereSql}
                    ORDER BY r.building_id ASC, r.floor ASC, r.room_number ASC
                ", $params);
                Response::json(['rooms' => $rooms]);
            } catch (Throwable $e) {
                error_log('Error fetching rooms: ' . $e->getMessage());
                Response::json(['error' => 'Failed to retrieve room records.'], 500);
            }
        });

        $r->get('/{id}', function (Request $req): void {
            try {
                $room = Db::get("
                    SELECT
                        r.*,
                        l.name AS building_name,
                        l.code AS building_code,
                        l.color AS building_color,
                        l.description AS building_description,
                        l.map_x AS building_x,
                        l.map_y AS building_y,
                        l.width AS building_width,
                        l.height AS building_height
                    FROM rooms r
                    JOIN locations l ON r.building_id = l.id
                    WHERE r.id = ?
                ", [$req->params['id']]);
                if (!$room) {
                    Response::json(['error' => 'Room not found.'], 404);
                    return;
                }
                Response::json(['room' => $room]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to retrieve room details.'], 500);
            }
        });

        $admin = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];

        $r->post('/', function (Request $req): void {
            try {
                $roomNumber = $req->input('room_number');
                $name = $req->input('name');
                $buildingId = $req->input('building_id');
                $floorPresent = array_key_exists('floor', $req->body);
                $category = $req->input('category');
                if (js_falsy($roomNumber) || js_falsy($name) || js_falsy($buildingId) || !$floorPresent || js_falsy($category)) {
                    Response::json(['error' => 'Room number, name, building, floor, and category are required.'], 400);
                    return;
                }
                $existing = Db::get('SELECT id FROM rooms WHERE room_number = ?', [$roomNumber]);
                if ($existing) {
                    Response::json(['error' => "Room number \"{$roomNumber}\" already exists."], 400);
                    return;
                }
                $floor = $req->input('floor');
                $capacity = $req->input('capacity');
                $isAccessible = $req->input('is_accessible');
                $newId = Db::insert(
                    'INSERT INTO rooms (
                        room_number, name, building_id, floor, category, capacity,
                        description, directions_from_gate, directions_from_lobby,
                        assigned_strand, assigned_section, assigned_personnel,
                        is_accessible, status, svg_x, svg_y, svg_width, svg_height
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $roomNumber,
                        $name,
                        js_num($buildingId),
                        js_num($floor),
                        $category,
                        js_truthy($capacity) ? js_num($capacity) : 45,
                        js_or($req->input('description'), ''),
                        js_or($req->input('directions_from_gate'), 'Proceed from main gate to designated building.'),
                        js_or($req->input('directions_from_lobby'), 'Take main stairs to floor level.'),
                        js_or($req->input('assigned_strand'), null),
                        js_or($req->input('assigned_section'), null),
                        js_or($req->input('assigned_personnel'), null),
                        $isAccessible !== null ? (js_truthy($isAccessible) ? 1 : 0) : (array_key_exists('is_accessible', $req->body) ? 0 : 1),
                        js_or($req->input('status'), 'Available'),
                        js_or($req->input('svg_x'), 100),
                        js_or($req->input('svg_y'), 100),
                        js_or($req->input('svg_width'), 60),
                        js_or($req->input('svg_height'), 60),
                    ]
                );
                Audit::log('CREATE_ROOM', 'rooms', (string) $newId, "Created room {$roomNumber} - {$name}", $req->user['full_name'], (int) $req->user['id']);
                $created = Db::get('SELECT * FROM rooms WHERE id = ?', [$newId]);
                Response::json(['room' => $created, 'message' => 'Room created successfully.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'rooms') ?: 'Failed to create room.'], 500);
            }
        }, $admin);

        $r->put('/{id}', function (Request $req): void {
            try {
                $roomId = $req->params['id'];
                $existing = Db::get('SELECT * FROM rooms WHERE id = ?', [$roomId]);
                if (!$existing) {
                    Response::json(['error' => 'Room not found.'], 404);
                    return;
                }
                $pick = static function (string $key) use ($req, $existing) {
                    if (!array_key_exists($key, $req->body)) {
                        return $existing[$key];
                    }
                    return $req->body[$key] ?? $existing[$key];
                };
                $pickDefined = static function (string $key) use ($req, $existing) {
                    return array_key_exists($key, $req->body) ? $req->body[$key] : $existing[$key];
                };
                $roomNumber = $pick('room_number');
                $values = [
                    $roomNumber,
                    $pick('name'),
                    array_key_exists('building_id', $req->body) ? js_num($req->body['building_id']) : $existing['building_id'],
                    array_key_exists('floor', $req->body) ? js_num($req->body['floor']) : $existing['floor'],
                    $pick('category'),
                    array_key_exists('capacity', $req->body) ? js_num($req->body['capacity']) : $existing['capacity'],
                    $pick('description'),
                    $pick('directions_from_gate'),
                    $pick('directions_from_lobby'),
                    $pickDefined('assigned_strand'),
                    $pickDefined('assigned_section'),
                    $pickDefined('assigned_personnel'),
                    array_key_exists('is_accessible', $req->body) ? (js_truthy($req->body['is_accessible']) ? 1 : 0) : $existing['is_accessible'],
                    $pick('status'),
                    $pickDefined('svg_x'),
                    $pickDefined('svg_y'),
                    $pickDefined('svg_width'),
                    $pickDefined('svg_height'),
                    $roomId,
                ];
                Db::run(
                    'UPDATE rooms SET
                        room_number = ?, name = ?, building_id = ?, floor = ?, category = ?, capacity = ?,
                        description = ?, directions_from_gate = ?, directions_from_lobby = ?,
                        assigned_strand = ?, assigned_section = ?, assigned_personnel = ?,
                        is_accessible = ?, status = ?, svg_x = ?, svg_y = ?, svg_width = ?, svg_height = ?
                    WHERE id = ?',
                    $values
                );
                Audit::log('UPDATE_ROOM', 'rooms', (string) $roomId, 'Updated room ' . js_or($req->input('room_number'), $existing['room_number']), $req->user['full_name'], (int) $req->user['id']);
                $updated = Db::get('SELECT * FROM rooms WHERE id = ?', [$roomId]);
                Response::json(['room' => $updated, 'message' => 'Room updated successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'rooms') ?: 'Failed to update room.'], 500);
            }
        }, $admin);

        $r->delete('/{id}', function (Request $req): void {
            try {
                $roomId = $req->params['id'];
                $existing = Db::get('SELECT * FROM rooms WHERE id = ?', [$roomId]);
                if (!$existing) {
                    Response::json(['error' => 'Room not found.'], 404);
                    return;
                }
                Db::run('DELETE FROM rooms WHERE id = ?', [$roomId]);
                Audit::log('DELETE_ROOM', 'rooms', (string) $roomId, 'Deleted room ' . $existing['room_number'], $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Room ' . $existing['room_number'] . ' deleted successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'rooms') ?: 'Failed to delete room.'], 500);
            }
        }, $admin);
    });
};
