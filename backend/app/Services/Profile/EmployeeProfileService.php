<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Repositories\Readers\EmployeeProfileReader;
use App\Repositories\Writers\EmployeeProfileWriter;
use Maya\Messaging\Publishers\AuditPublisher;

// ODOO_BRIDGE — Eliminar cuando Odoo proporcione un API de escritura del perfil de empleado.
final class EmployeeProfileService
{
    public function __construct(
        private readonly EmployeeProfileWriter $writer,
        private readonly EmployeeProfileReader $reader,
        private readonly AuditPublisher $audit,
    ) {}

    /**
     * @param  array<string, string|null>  $changes
     */
    public function update(string $userId, array $changes): void
    {
        if ($changes === []) {
            return;
        }

        $this->writer->save($userId, $changes);

        // Ya está guardado: que falle la caché solo retrasa verlo, hasta que caduque.
        rescue(fn () => $this->reader->invalidate($userId));

        // Qué campos, sin sus valores: son datos personales (docs/src/backlog/F-08.1, escenario 2).
        $this->audit->publish(
            applicationSlug: 'maya-dashboard',
            entityType: 'employee_profile',
            entityId: $userId,
            action: 'updated',
            userId: $userId,
            newValue: ['fields' => array_keys($changes)],
        );
    }
}
