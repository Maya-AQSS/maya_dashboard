<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\DTOs\IncomingNotificationPayload;
use App\DTOs\NotificationDto;
use App\Events\NotificationCreated;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Services\Contracts\NotificationDefinitionServiceInterface;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use App\Support\NotificationContent;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Maya\Messaging\Publishers\ResilientLogPublisher;
use Maya\Messaging\Support\MessagingConfig;
use Throwable;

class NotificationIngestionService implements NotificationIngestionServiceInterface
{
    /** TTL in seconds for the user-exists cache entry. */
    private const USER_CACHE_TTL = 300;

    private const CODE_MALFORMED_PAYLOAD = 'LAR-DASH-003';

    private const CODE_RECIPIENT_NOT_FOUND = 'LAR-DASH-004';

    private const CODE_TYPE_DISABLED = 'LAR-DASH-005';

    private const CODE_BROADCAST_FAILED = 'LAR-DASH-006';

    private const CODE_LINK_DROPPED = 'LAR-DASH-007';

    public function __construct(
        private readonly NotificationRepositoryInterface $repo,
        private readonly ResilientLogPublisher $resilientLogPublisher,
        private readonly NotificationDefinitionServiceInterface $definitions,
    ) {}

    public function ingest(array $payload, string $messageId): bool
    {
        try {
            if ($messageId === '' || ! mb_check_encoding($messageId, 'UTF-8') || str_contains($messageId, "\0") || mb_strlen($messageId) > 255) {
                throw new InvalidArgumentException('message_id es obligatorio, en UTF-8 y de 255 caracteres como mucho');
            }

            $dto = IncomingNotificationPayload::fromArray($payload);

            // Gate de toggle: si el tipo está desactivado en el catálogo, se descarta
            // (se confirma el mensaje para no reencolarlo). Claves sin definición se
            // permiten por defecto.
            if (! $this->definitions->isKeyEnabled($dto->type)) {
                $this->log('low', 'Notification dropped: type disabled.', self::CODE_TYPE_DISABLED, $messageId, $dto);

                return true; // descartada por configuración, no es un error
            }

            $definition = $this->definitions->findByKey($dto->type);

            if ($definition !== null && ! $this->sameApp($dto->app, $definition->sourceApp)) {
                throw new InvalidArgumentException("el tipo de aviso es de {$definition->sourceApp}, no de quien lo envía");
            }

            $titleKey = $dto->titleKey ?? $definition?->titleKey;
            $bodyKey = $dto->bodyKey ?? $definition?->bodyKey;

            if ($dto->title === '' && $dto->body === '' && $titleKey === null && $bodyKey === null) {
                throw new InvalidArgumentException('el aviso no tiene texto y su tipo no está en el catálogo');
            }
        } catch (InvalidArgumentException $e) {
            $this->resilientLogPublisher->publishStructured(
                'medium',
                $e->getMessage(),
                self::CODE_MALFORMED_PAYLOAD,
                // Limpio: con un byte que no es UTF-8 no se podría ni publicar el registro.
                IncomingNotificationPayload::withoutNulls([
                    'message_id' => mb_scrub($messageId, 'UTF-8'),
                    'app' => $payload['app'] ?? null,
                    'type' => $payload['type'] ?? null,
                    'payload_keys' => array_keys($payload),
                ]),
                MessagingConfig::appSlug(),
            );

            return false; // indica mensaje no-recuperable al consumer
        }

        // Solo los avisos comunes (scope=dashboard) llegan aquí sin destinatario.
        $recipientId = $dto->recipientKeycloakId !== '' ? $dto->recipientKeycloakId : null;

        if ($recipientId !== null && ! $this->recipientExists($recipientId)) {
            $this->log('medium', 'Notification skipped: recipient not found in users.', self::CODE_RECIPIENT_NOT_FOUND, $messageId, $dto, [
                'recipient_keycloak_id' => $recipientId,
            ]);

            return false;
        }

        // Defaults desde la definición cuando el payload los omite.
        $severity = $dto->severity
            ?? $definition?->defaultSeverity
            ?? ($dto->isCritical ? 'high' : 'info');

        // URL: explícita del payload, o resuelta desde el url_template de la definición.
        $url = $dto->url ?? NotificationContent::resolveUrl($definition?->urlTemplate, $dto->params);

        if ($dto->urlRejected) {
            $this->log('medium', 'Notification link rejected: not a path nor http(s).', self::CODE_LINK_DROPPED, $messageId, $dto);
        } elseif ($url === null && filled($definition?->urlTemplate)) {
            $this->log('low', 'Notification saved without link: params missing.', self::CODE_LINK_DROPPED, $messageId, $dto, [
                'url_template' => $definition->urlTemplate,
            ]);
        }

        $notificationModel = $this->repo->createOnceByMessageId($messageId, [
            'app' => $dto->app,
            'type' => $dto->type,
            'recipient_id' => $recipientId,
            'title' => $dto->title !== '' ? $dto->title : null,
            'body' => $dto->body !== '' ? $dto->body : null,
            'title_key' => $titleKey,
            'body_key' => $bodyKey,
            'params' => $dto->params,
            'severity' => $severity,
            'url' => $url,
            'target_app' => $definition?->targetApp,
            'channels' => $dto->channels,
            'metadata' => $dto->metadata,
            // Eloquent guarda la hora sin su zona: hay que pasarla antes a la de la aplicación.
            'created_at' => $dto->createdAt?->setTimezone(config('app.timezone')) ?? now(),
            'scope' => $dto->scope,
        ]);

        // Un mensaje reenviado, o dos a la vez con el mismo id, no vuelve a sonar.
        if ($notificationModel->wasRecentlyCreated) {
            $this->broadcast(NotificationDto::fromModel($notificationModel), $messageId, $dto);
        }

        return true;
    }

    /**
     * Es best-effort: la fila guardada ya es la verdad, y un fallo de Reverb (caído/credenciales) no
     * debe abortar la ingestión.
     */
    private function broadcast(NotificationDto $notification, string $messageId, IncomingNotificationPayload $dto): void
    {
        try {
            event(new NotificationCreated(
                notification: $notification->toArray(),
                userId: $notification->recipientId,
                scope: (string) ($notification->scope ?? 'user'),
            ));
        } catch (Throwable $e) {
            $this->log('medium', 'Notification persisted but broadcast failed: '.$e->getMessage(), self::CODE_BROADCAST_FAILED, $messageId, $dto, [
                'notification_id' => $notification->id,
            ]);
        }
    }

    /**
     * Las reglas programadas de maya_dms firman como `dms`; el resto de los avisos, con el nombre entero.
     */
    private function sameApp(string $sender, string $owner): bool
    {
        return Str::after($sender, 'maya-') === Str::after($owner, 'maya-');
    }

    /**
     * La caché solo ahorra consultas: si falla, se pregunta a la base. Se guarda solo el «sí»,
     * para que quien se da de alta reciba los avisos desde el primer momento.
     */
    private function recipientExists(string $keycloakId): bool
    {
        $cacheKey = 'notification_user_exists:'.$keycloakId;

        if (rescue(fn (): bool => (bool) Cache::get($cacheKey), false)) {
            return true;
        }

        $exists = $this->repo->userExists($keycloakId);

        if ($exists) {
            rescue(fn (): bool => Cache::put($cacheKey, true, self::USER_CACHE_TTL));
        }

        return $exists;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function log(string $severity, string $message, string $code, string $messageId, IncomingNotificationPayload $dto, array $extra = []): void
    {
        $this->resilientLogPublisher->publishStructured(
            $severity,
            $message,
            $code,
            ['message_id' => $messageId, 'app' => $dto->app, 'type' => $dto->type, ...$extra],
            MessagingConfig::appSlug(),
        );
    }
}
