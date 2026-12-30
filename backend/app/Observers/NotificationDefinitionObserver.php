<?php

declare(strict_types=1);

namespace App\Observers;

/**
 * CRUD audit Observer para NotificationDefinition (events.md Caso A): quién activa o desactiva un tipo
 * de aviso para todo el centro.
 */
final class NotificationDefinitionObserver extends BaseAuditObserver
{
    protected function entityType(): string
    {
        return 'notification_definition';
    }
}
