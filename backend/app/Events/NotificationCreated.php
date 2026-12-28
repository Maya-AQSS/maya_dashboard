<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

/**
 * Emitido inmediatamente (ShouldBroadcastNow) tras persistir una nueva
 * notificación en BD, para que el frontend la reciba por WebSocket sin
 * pasar por la cola de broadcasting.
 *
 * Canal: private-notifications.{userId}   (Keycloak UUID del destinatario)
 * Evento JS: notification.created
 */
final class NotificationCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** Deja sitio al nombre del evento y a los canales, que van en la misma petición. */
    private const MAX_BYTES = 9000;

    private const SHORT_TEXT = 500;

    /**
     * @param  array<string, mixed>  $notification  Payload serializado de la notificación persistida.
     * @param  string  $userId  Keycloak UUID del destinatario ('' si solo scope=dashboard).
     * @param  string  $scope  user | dashboard | both — decide los canales de emisión.
     */
    public function __construct(
        private readonly array $notification,
        private readonly string $userId,
        private readonly string $scope = 'user',
    ) {}

    /**
     * Personal channel for the recipient (when present) and/or the shared
     * dashboard channel for scope=dashboard|both (fixes the previous
     * polling-only delivery of global alerts).
     *
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [];

        if ($this->userId !== '') {
            $channels[] = new PrivateChannel('notifications.'.$this->userId);
        }

        if ($this->scope === 'dashboard' || $this->scope === 'both') {
            $channels[] = new PrivateChannel('notifications.dashboard');
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'notification.created';
    }

    /**
     * Reverb rechaza las peticiones de más de 10 000 bytes: un aviso largo se emite con los textos
     * recortados, y entero se lee de la API.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $notification = $this->notification;

        if ($this->bytes($notification) <= self::MAX_BYTES) {
            return $notification;
        }

        $short = static fn (mixed $text): mixed => is_string($text) ? Str::limit(strip_tags($text), self::SHORT_TEXT) : $text;

        $notification['body'] = $short($notification['body'] ?? null);
        if (is_array($notification['metadata']['i18n']['body'] ?? null)) {
            $notification['metadata']['i18n']['body'] = array_map($short, $notification['metadata']['i18n']['body']);
        }

        // Lo que quede de más está en los datos propios de la app que avisa, no en el texto.
        if ($this->bytes($notification) > self::MAX_BYTES) {
            $notification['metadata'] = [];
        }

        return $notification;
    }

    /**
     * El protocolo de Pusher manda los datos como un JSON dentro de otro.
     *
     * @param  array<string, mixed>  $notification
     */
    private function bytes(array $notification): int
    {
        return strlen((string) json_encode(json_encode($notification)));
    }
}
