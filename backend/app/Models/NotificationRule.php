<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\AsAudience;
use App\Observers\NotificationRuleObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A configurable instance of a scheduled notification rule (level B). The
 * owning service reads its active rules via the v_notification_rules FDW view
 * and runs the evaluator identified by `evaluator_key`.
 */
#[ObservedBy([NotificationRuleObserver::class])]
#[Fillable([
    'evaluator_key',
    'source_app',
    'name',
    'description',
    'params',
    'conditions',
    'schedule_cron',
    'audience',
    'severity',
    'enabled',
    'created_by',
])]
class NotificationRule extends Model
{
    use HasFactory;

    /** Mismo valor por defecto que la columna: sin él, el modelo recién creado lo lee como nulo. */
    protected $attributes = [
        'enabled' => true,
    ];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'conditions' => 'array',
            'audience' => AsAudience::class,
            'enabled' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function scopeForApp(Builder $query, string $app): Builder
    {
        return $query->where('source_app', $app);
    }

    // Con prefijo `scope`, no #[Scope]: un método `enabled()` choca con la columna `enabled` y
    // leerla en un modelo recién creado sin ese atributo lanza ArgumentCountError.
    public function scopeEnabled(Builder $query): Builder
    {
        return $query->where('enabled', true);
    }
}
