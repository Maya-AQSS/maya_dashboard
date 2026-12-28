<?php

declare(strict_types=1);

namespace App\Broadcasting;

use Laravel\Reverb\Contracts\ApplicationProvider;
use Laravel\Reverb\Contracts\Connection;
use Laravel\Reverb\Protocols\Pusher\ConnectionRegistry;
use Laravel\Reverb\Protocols\Pusher\Server;
use WeakMap;

/**
 * Cierra las conexiones que llevan abiertas más de `reverb.max_connection_seconds`. Reverb solo comprueba
 * el token al suscribirse: sin esto, una conexión abierta seguía recibiendo avisos con la sesión cerrada,
 * caducada o dada de baja. El navegador vuelve a conectar solo y se autoriza con el token que tenga.
 */
final class CloseLongLivedConnections
{
    /** @var WeakMap<Connection, int> Reverb no guarda cuándo se abrió cada una: se anota al verla. */
    private WeakMap $firstSeen;

    public function __construct(
        private readonly ApplicationProvider $applications,
        private readonly ConnectionRegistry $connections,
        private readonly Server $server,
    ) {
        $this->firstSeen = new WeakMap;
    }

    public function __invoke(): void
    {
        $now = now()->getTimestamp();
        $limit = (int) config('reverb.max_connection_seconds');

        foreach ($this->applications->all() as $application) {
            foreach ($this->connections->for($application) as $connection) {
                $this->firstSeen[$connection] ??= $now;

                if ($now - $this->firstSeen[$connection] >= $limit) {
                    $this->server->close($connection);
                }
            }
        }
    }
}
