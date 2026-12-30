<?php

declare(strict_types=1);

namespace App\Repositories\Readers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lee el perfil de empleado del usuario autenticado desde la FDW local
 * `employee_profiles` (proyectada desde `odoo.public.v_app_employee_profile`).
 *
 * Devuelve los campos que el dashboard incluye en `/me` para que el frontend
 * los cachée en sesión junto con permisos y contexto académico.
 *
 * Nunca lanza: si no se puede leer, lo registra y devuelve null, para que `/me` siga
 * respondiendo y pueda decir que los datos no están disponibles en vez de darlos por vacíos.
 *
 * Cache: TTL 5 min, key `me_employee:v2:{userId}`, cifrada: lleva el IBAN, y Redis lo comparten
 * todas las apps. Se invalida al actualizarse el perfil via PATCH /me/employee.
 */
final class EmployeeProfileReader
{
    private const CACHE_TTL = 300;

    /**
     * @return array{
     *   personal_email: string|null,
     *   position_type: string|null,
     *   supervisor_name: string|null,
     *   mentor_name: string|null,
     *   keys: string|null,
     *   date_keys_handover: string|null,
     *   date_keys_return: string|null,
     *   iban: string|null,
     *   id_card_rfid: string|null,
     *   car_registration_number_1: string|null,
     *   car_registration_number_2: string|null,
     *   car_registration_number_3: string|null,
     * }|null
     */
    public function read(string $userId): ?array
    {
        if ($userId === '') {
            return self::empty();
        }

        try {
            $cached = Cache::get($this->cacheKey($userId));
            if (is_string($cached)) {
                return json_decode(Crypt::decryptString($cached), true, flags: JSON_THROW_ON_ERROR);
            }
        } catch (Throwable $e) {
            // La caché solo ahorra la consulta.
            report($e);
        }

        try {
            $profile = $this->fetch($userId);
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        rescue(fn () => Cache::put(
            $this->cacheKey($userId),
            Crypt::encryptString(json_encode($profile, JSON_THROW_ON_ERROR)),
            self::CACHE_TTL,
        ));

        return $profile;
    }

    public function invalidate(string $userId): void
    {
        Cache::forget($this->cacheKey($userId));
    }

    /**
     * @return array<string, string|null>
     */
    private function fetch(string $userId): array
    {
        $row = DB::table('employee_profiles')
            ->where('user_id', '=', $userId)
            ->first();

        $base = $row === null ? self::empty() : [
            'personal_email' => $this->str($row->personal_email ?? null),
            'position_type' => $this->str($row->position_type ?? null),
            'supervisor_name' => $this->str($row->supervisor_name ?? null),
            'mentor_name' => $this->str($row->mentor_name ?? null),
            'keys' => $this->str($row->keys ?? null),
            'date_keys_handover' => $this->str($row->date_keys_handover ?? null),
            'date_keys_return' => $this->str($row->date_keys_return ?? null),
            'iban' => $this->str($row->iban ?? null),
            'id_card_rfid' => $this->str($row->id_card_rfid ?? null),
            'car_registration_number_1' => $this->str($row->car_registration_number_1 ?? null),
            'car_registration_number_2' => $this->str($row->car_registration_number_2 ?? null),
            'car_registration_number_3' => $this->str($row->car_registration_number_3 ?? null),
        ];

        // ODOO_BRIDGE — Merge local overrides over FDW data for editable fields.
        // Remove when Odoo provides a writable employee profile API.
        $override = DB::table('employee_profile_overrides')
            ->where('user_id', '=', $userId)
            ->first();

        foreach (['personal_email', 'iban', 'car_registration_number_1', 'car_registration_number_2', 'car_registration_number_3'] as $field) {
            // Nulo es «sin cambios propios»; vacío, que el usuario lo ha borrado.
            if (($override->$field ?? null) !== null) {
                $base[$field] = $this->str($override->$field);
            }
        }

        return $base;
    }

    /**
     * @return array<string, null>
     */
    public static function empty(): array
    {
        return [
            'personal_email' => null,
            'position_type' => null,
            'supervisor_name' => null,
            'mentor_name' => null,
            'keys' => null,
            'date_keys_handover' => null,
            'date_keys_return' => null,
            'iban' => null,
            'id_card_rfid' => null,
            'car_registration_number_1' => null,
            'car_registration_number_2' => null,
            'car_registration_number_3' => null,
        ];
    }

    /** La versión de la clave cambia con la forma de lo guardado: al desplegar o volver atrás conviven dos versiones de la app. */
    private function cacheKey(string $userId): string
    {
        return "me_employee:v2:{$userId}";
    }

    private function str(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }
}
