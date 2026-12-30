<?php

declare(strict_types=1);

namespace Tests\Concerns;

use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Contracts\WebSocketConnection;
use Laravel\Reverb\Protocols\Pusher\Server;
use Laravel\Reverb\Servers\Reverb\Factory;
use Ratchet\RFC6455\Messaging\Frame;

/**
 * El servidor de Reverb de verdad, con la configuración de la aplicación y conexiones en memoria.
 */
trait TalksToReverb
{
    private Server $reverb;

    public function startReverb(): void
    {
        config([
            'reverb.apps.apps.0.key' => 'clave',
            'reverb.apps.apps.0.secret' => 'secreto',
            'reverb.apps.apps.0.app_id' => 'maya-dashboard',
        ]);
        Factory::makePusherRouter('');
        $this->reverb = $this->app->make(Server::class);
        $this->app->instance(Server::class, $this->reverb);
    }

    /** Conexión abierta y suscrita al canal, con lo que se le envía en `received`. */
    public function connectToReverb(string $channel): Connection
    {
        $socket = new class implements WebSocketConnection
        {
            public function id(): int|string
            {
                return spl_object_id($this);
            }

            public function send(mixed $message): void {}

            public function close(mixed $message = null): void {}
        };

        $connection = new class($socket, $this->app->make(ApplicationProvider::class)->all()->first(), 'https://dashboard.localhost') extends Connection
        {
            /** @var list<array<string, mixed>> */
            public array $received = [];

            public bool $open = true;

            public function identifier(): string
            {
                return (string) $this->connection->id();
            }

            public function id(): string
            {
                return '1.'.$this->connection->id();
            }

            public function send(string $message): void
            {
                $this->received[] = json_decode($message, true);
            }

            public function control(string $type = Frame::OP_PING): void {}

            public function terminate(): void
            {
                $this->open = false;
            }
        };

        $this->reverb->open($connection);
        $this->sendToReverb($connection, 'pusher:subscribe', [
            'channel' => $channel,
            'auth' => 'clave:'.hash_hmac('sha256', "{$connection->id()}:{$channel}", 'secreto'),
        ]);

        return $connection;
    }

    /** @param array<string, mixed> $data */
    public function sendToReverb(Connection $connection, string $event, array $data = [], ?string $channel = null): void
    {
        $this->reverb->message($connection, json_encode(array_filter(['event' => $event, 'channel' => $channel, 'data' => $data])));
    }
}
