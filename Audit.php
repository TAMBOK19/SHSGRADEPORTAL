<?php
declare(strict_types=1);

final class Audit
{
    public static function log(
        string $action,
        string $entity,
        ?string $entityId,
        string $details,
        ?string $userName = 'Admin',
        ?int $userId = 1,
        string $ipAddress = '127.0.0.1'
    ): void {
        Db::run(
            'INSERT INTO audit_logs (user_id, user_name, action, entity, entity_id, details, ip_address) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, $userName ?? 'Admin', $action, $entity, $entityId, $details, $ipAddress]
        );
    }
}
