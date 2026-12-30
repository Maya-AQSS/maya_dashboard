<?php

declare(strict_types=1);

namespace App\Observers;

/**
 * CRUD audit Observer para NotificationRule (events.md Caso A): quién crea, cambia o borra una
 * regla programada.
 */
final class NotificationRuleObserver extends BaseAuditObserver
{
    protected function entityType(): string
    {
        return 'notification_rule';
    }
}
