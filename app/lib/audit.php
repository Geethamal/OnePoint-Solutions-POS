<?php
declare(strict_types=1);

/** Record who did what. Called for every sensitive action. */
function audit(string $action, ?string $entity = null, ?int $entityId = null, array $details = [], ?int $userId = null): void
{
    $userId ??= $_SESSION['user_id'] ?? null;
    db()->prepare(
        'INSERT INTO audit_log (user_id, action, entity, entity_id, details, ip) VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $userId,
        $action,
        $entity,
        $entityId,
        $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
        client_ip(),
    ]);
}
