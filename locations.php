<?php
declare(strict_types=1);

return function (Router $router): void {
    $router->group('/api/locations', [], function (Router $r): void {
        $r->get('/', function (Request $req): void {
            try {
                $locations = Db::all('
                    SELECT l.*, COUNT(r.id) AS room_count
                    FROM locations l
                    LEFT JOIN rooms r ON l.id = r.building_id
                    GROUP BY l.id
                    ORDER BY l.id ASC
                ');
                Response::json(['locations' => $locations]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to retrieve campus locations.'], 500);
            }
        });

        $r->get('/{id}', function (Request $req): void {
            try {
                $location = Db::get('SELECT * FROM locations WHERE id = ?', [$req->params['id']]);
                if (!$location) {
                    Response::json(['error' => 'Campus location not found.'], 404);
                    return;
                }
                $rooms = Db::all('SELECT * FROM rooms WHERE building_id = ? ORDER BY floor ASC, room_number ASC', [$req->params['id']]);
                Response::json(['location' => $location, 'rooms' => $rooms]);
            } catch (Throwable $e) {
                Response::json(['error' => 'Failed to retrieve location details.'], 500);
            }
        });

        $admin = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];

        $r->post('/', function (Request $req): void {
            try {
                $name = $req->input('name');
                $code = $req->input('code');
                $category = $req->input('category');
                if (js_falsy($name) || js_falsy($code) || js_falsy($category)) {
                    Response::json(['error' => 'Location name, code, and category are required.'], 400);
                    return;
                }
                $newId = Db::insert(
                    'INSERT INTO locations (name, code, category, description, map_x, map_y, width, height, color, floors_count) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [
                        $name,
                        $code,
                        $category,
                        js_or($req->input('description'), ''),
                        js_or($req->input('map_x'), 100),
                        js_or($req->input('map_y'), 100),
                        js_or($req->input('width'), 200),
                        js_or($req->input('height'), 120),
                        js_or($req->input('color'), '#1e40af'),
                        js_or($req->input('floors_count'), 3),
                    ]
                );
                Audit::log('CREATE_LOCATION', 'locations', (string) $newId, "Created building {$name} ({$code})", $req->user['full_name'], (int) $req->user['id']);
                $created = Db::get('SELECT * FROM locations WHERE id = ?', [$newId]);
                Response::json(['location' => $created, 'message' => 'Campus building created successfully.'], 201);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'locations') ?: 'Failed to create campus location.'], 500);
            }
        }, $admin);

        $r->put('/{id}', function (Request $req): void {
            try {
                $locationId = $req->params['id'];
                $existing = Db::get('SELECT * FROM locations WHERE id = ?', [$locationId]);
                if (!$existing) {
                    Response::json(['error' => 'Location not found.'], 404);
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
                $val = [
                    'name' => $pick('name'),
                    'code' => $pick('code'),
                    'category' => $pick('category'),
                    'description' => $pick('description'),
                    'map_x' => $pickDefined('map_x'),
                    'map_y' => $pickDefined('map_y'),
                    'width' => $pickDefined('width'),
                    'height' => $pickDefined('height'),
                    'color' => $pick('color'),
                    'floors_count' => $pickDefined('floors_count'),
                ];
                Db::run(
                    'UPDATE locations SET name = ?, code = ?, category = ?, description = ?, map_x = ?, map_y = ?, width = ?, height = ?, color = ?, floors_count = ? WHERE id = ?',
                    [...array_values($val), $locationId]
                );
                Audit::log('UPDATE_LOCATION', 'locations', (string) $locationId, 'Updated building ' . js_or($req->input('name'), $existing['name']), $req->user['full_name'], (int) $req->user['id']);
                $updated = Db::get('SELECT * FROM locations WHERE id = ?', [$locationId]);
                Response::json(['location' => $updated, 'message' => 'Location updated successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'locations') ?: 'Failed to update campus location.'], 500);
            }
        }, $admin);

        $r->delete('/{id}', function (Request $req): void {
            try {
                $locationId = $req->params['id'];
                $existing = Db::get('SELECT * FROM locations WHERE id = ?', [$locationId]);
                if (!$existing) {
                    Response::json(['error' => 'Location not found.'], 404);
                    return;
                }
                Db::run('DELETE FROM locations WHERE id = ?', [$locationId]);
                Audit::log('DELETE_LOCATION', 'locations', (string) $locationId, 'Deleted building ' . $existing['name'], $req->user['full_name'], (int) $req->user['id']);
                Response::json(['message' => 'Location ' . $existing['name'] . ' removed successfully.']);
            } catch (Throwable $e) {
                Response::json(['error' => Db::message($e, 'locations') ?: 'Failed to remove location.'], 500);
            }
        }, $admin);
    });
};
