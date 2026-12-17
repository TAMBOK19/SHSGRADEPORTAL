<?php
declare(strict_types=1);

return function (Router $router): void {
    $admin = [fn(Request $r) => Auth::authenticate($r), fn(Request $r) => Auth::requireAdmin($r)];
    $router->get('/api/audit-logs', function (Request $req): void {
        try {
            $pageRaw = $req->qStr('page');
            $page = max(1, js_num_or($pageRaw, 1));
            $limitRaw = $req->qStr('limit');
            $limit = max(1, min(100, js_num_or($limitRaw, 30)));
            $pageInt = js_int($page);
            $limitInt = js_int($limit);
            $offset = ($pageInt - 1) * $limitInt;
            $total = (int) Db::value('SELECT COUNT(*) FROM audit_logs');
            $logs = Db::all('SELECT * FROM audit_logs ORDER BY id DESC LIMIT ? OFFSET ?', [$limitInt, $offset]);
            Response::json([
                'logs' => $logs,
                'pagination' => [
                    'page' => $pageInt,
                    'limit' => $limitInt,
                    'total' => $total,
                    'totalPages' => (int) ceil($total / $limitInt),
                ],
            ]);
        } catch (Throwable $e) {
            Response::json(['error' => 'Failed to retrieve audit logs.'], 500);
        }
    }, $admin);
};
