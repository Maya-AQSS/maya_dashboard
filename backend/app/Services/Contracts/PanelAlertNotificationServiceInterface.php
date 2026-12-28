<?php

declare(strict_types=1);

namespace App\Services\Contracts;

interface PanelAlertNotificationServiceInterface
{
    /**
     * Avisa a la audiencia de la alerta cuando se confirme la transacción abierta, y lo audita con
     * la acción indicada (`notified` o `renotified`).
     *
     * Llámalo dentro de la transacción que guarda la alerta, después de sus traducciones: la
     * alerta y sus destinatarios se leen en el momento, así que si esa lectura falla se deshace
     * también el cambio y no queda una alerta publicada de la que nadie se ha enterado.
     */
    public function notifyAfterCommit(int $alertId, string $auditAction): void;
}
