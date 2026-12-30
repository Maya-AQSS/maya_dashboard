<?php

declare(strict_types=1);

namespace App\Repositories\Writers;

use Illuminate\Support\Facades\DB;

// ODOO_BRIDGE — Eliminar cuando Odoo proporcione un API de escritura del perfil de empleado.
final class EmployeeProfileWriter
{
    /**
     * Guarda solo los campos recibidos: los que no llegan conservan lo que hubiera.
     *
     * Un campo vaciado se guarda como texto vacío, no como nulo: nulo significa «sin cambios
     * propios» y el lector volvería a enseñar el valor de Odoo.
     *
     * @param  array<string, string|null>  $changes
     */
    public function save(string $userId, array $changes): void
    {
        DB::table('employee_profile_overrides')->upsert(
            [
                ...array_map(static fn (?string $value): string => $value ?? '', $changes),
                'user_id' => $userId,
                'updated_at' => now(),
                'created_at' => now(),
            ],
            ['user_id'],
            [...array_keys($changes), 'updated_at'],
        );
    }
}
