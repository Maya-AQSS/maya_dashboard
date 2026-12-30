<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Orden por importancia: la columna es texto y por sí sola se ordena por letra.
 */
final class SeverityOrder
{
    /**
     * @param  Builder<covariant Model>  $query
     * @param  'severity'|'default_severity'  $column
     * @param  'asc'|'desc'  $direction  `desc` pone delante lo más grave.
     */
    public static function apply(Builder $query, string $column, string $direction): void
    {
        $query->orderByRaw("CASE {$column} WHEN 'critical' THEN 5 WHEN 'high' THEN 4 WHEN 'medium' THEN 3 WHEN 'low' THEN 2 ELSE 1 END {$direction}");
    }
}
