<?php

declare(strict_types=1);

namespace App\Services\PanelAlerts;

use Maya\Auth\Support\JwtSubject;
use Maya\Messaging\Publishers\AuditPublisher;

/**
 * Publica en maya.audit lo que pasa con una alerta del panel: quién la crea, cambia o borra, con
 * sus valores, y a cuántos destinatarios se intenta avisar.
 *
 * Routing key: maya_dashboard.panel_alert.<action>
 */
final class PanelAlertAuditTrail
{
    private const APPLICATION_SLUG = 'maya-dashboard';

    private const ENTITY_TYPE = 'panel_alert';

    public function __construct(private readonly AuditPublisher $publisher) {}

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    public function record(string $action, int $alertId, ?array $previous, ?array $new): void
    {
        $request = request();

        $this->publisher->publish(
            applicationSlug: self::APPLICATION_SLUG,
            entityType: self::ENTITY_TYPE,
            entityId: (string) $alertId,
            action: $action,
            userId: JwtSubject::fromRequest($request) ?? 'system',
            previousValue: $previous,
            newValue: $new,
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
        );
    }
}
