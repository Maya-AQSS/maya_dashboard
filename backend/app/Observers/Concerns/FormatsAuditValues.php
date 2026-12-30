<?php

declare(strict_types=1);

namespace App\Observers\Concerns;

use Illuminate\Database\Eloquent\Model;
use Maya\Messaging\Observers\Concerns\NormalizesAuditTemporalPayload;

/**
 * Un solo formato para los valores auditados: fechas en ISO 8601 y JSON decodificado. PostgreSQL y
 * Eloquent escriben el mismo valor de forma distinta (`+00` en las fechas; espacios y orden de las
 * claves en `jsonb`), y sin esto la auditoría muestra como cambio lo que no ha cambiado.
 */
trait FormatsAuditValues
{
    use NormalizesAuditTemporalPayload;

    /**
     * @param  array<string, mixed>  $values  Atributos sin casts, como los guarda el modelo.
     * @return array<string, mixed>
     */
    private function auditValues(Model $model, array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($value) && $model->hasCast($key) && is_array($decoded = json_decode($value, true))) {
                $values[$key] = $this->sortKeys($decoded);
            }
        }

        $temporal = array_filter(
            array_keys($values),
            fn (string $key): bool => in_array($key, $model->getDates(), true) || $model->hasCast($key, ['date', 'datetime']),
        );

        return $this->normalizeAuditTemporalPayload($values, array_values($temporal)) ?? [];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private function sortKeys(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => is_array($item) ? $this->sortKeys($item) : $item, $value);
    }
}
