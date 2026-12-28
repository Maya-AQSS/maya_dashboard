<?php

declare(strict_types=1);

namespace App\Services\PanelAlerts;

use App\DTOs\PanelAlertDto;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use App\Repositories\Contracts\PanelAlertRepositoryInterface;
use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maya\Messaging\Publishers\NotificationPublisher;
use Maya\Messaging\Publishers\ResilientLogPublisher;
use Maya\Messaging\Support\MessagingConfig;
use RuntimeException;
use Throwable;

final class PanelAlertNotificationService implements PanelAlertNotificationServiceInterface
{
    private const CODE_NOTIFY_USER_FAILED = 'LAR-DASH-001';

    public function __construct(
        private readonly NotificationPublisher $notificationPublisher,
        private readonly ResilientLogPublisher $resilientLogPublisher,
        private readonly AlertAudienceRepositoryInterface $audience,
        private readonly PanelAlertRepositoryInterface $alerts,
        private readonly PanelAlertAuditTrail $audit,
    ) {}

    public function notifyAfterCommit(int $alertId, string $auditAction): void
    {
        $alert = $this->alerts->findDtoOrFail($alertId);

        if ($alert->audience->isUnreadable()) {
            report(new RuntimeException("Panel alert {$alertId} has no readable audience: nobody is notified."));
        }

        $recipientIds = iterator_to_array($this->audience->cursorRecipientIdsForAudience($alert->audience), false);

        DB::afterCommit(function () use ($alert, $recipientIds, $auditAction): void {
            $this->send($alert, $recipientIds);

            $this->audit->record($auditAction, $alert->id, null, [
                'type' => 'panel_alert.'.$alert->source,
                // Intentos, no entregas: el publicador no dice si el mensaje llegó al broker.
                'attempted_count' => count($recipientIds),
                'severity' => $alert->severity,
                'source' => $alert->source,
            ]);
        });
    }

    /**
     * @param  list<string>  $recipientIds
     */
    private function send(PanelAlertDto $alert, array $recipientIds): void
    {
        $type = 'panel_alert.'.$alert->source;
        $title = Str::limit(strip_tags($alert->text), 120, '…');
        $isCritical = in_array($alert->severity, ['critical', 'high'], true);

        // Variantes por idioma del contenido libre. El worker no conoce el
        // locale del destinatario, así que enviamos TODAS las traducciones en
        // metadata.i18n y el frontend elige `me.locale` → default. El title/body
        // sueltos quedan en el idioma por defecto (fallback de lectura + email).
        $textByLocale = $alert->translations['text'] ?? [$alert->defaultLocale => $alert->text];
        $i18n = [
            'default_locale' => $alert->defaultLocale,
            'title' => array_map(
                static fn (string $v): string => Str::limit(strip_tags($v), 120, '…'),
                $textByLocale,
            ),
            'body' => $textByLocale,
        ];

        $metadata = [
            'panel_alert_id' => $alert->id,
            'severity' => $alert->severity,
            'source' => $alert->source,
            'action_label' => $alert->actionLabel,
            'action_url' => $alert->actionUrl,
            'i18n' => $i18n,
        ];

        foreach ($recipientIds as $recipientId) {
            try {
                $this->notificationPublisher->send(
                    type: $type,
                    recipientId: $recipientId,
                    title: $title,
                    body: $alert->text,
                    channels: ['app'],
                    metadata: $metadata,
                    app: MessagingConfig::appSlug(),
                    isCritical: $isCritical,
                    scope: 'user',
                    severity: $alert->severity,
                    url: $alert->actionUrl,
                );
            } catch (Throwable $e) {
                $this->resilientLogPublisher->publishFromThrowable(
                    $e,
                    'medium',
                    self::CODE_NOTIFY_USER_FAILED,
                    [
                        'type' => $type,
                        'panel_alert_id' => $alert->id,
                        'recipient_keycloak_id' => $recipientId,
                    ],
                    MessagingConfig::appSlug(),
                );
            }
        }
    }
}
