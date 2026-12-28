<?php

declare(strict_types=1);

namespace App\Models;

use App\Casts\AsAudience;
use App\Observers\PanelAlertObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Maya\Translations\Concerns\HasTranslations;

#[ObservedBy([PanelAlertObserver::class])]
#[Fillable([
    'text',
    'default_locale',
    'severity',
    'action_label',
    'action_url',
    'visible_from',
    'visible_until',
    'schedule_cron',
    'schedule_changed_at',
    'duration_minutes',
    'last_materialized_at',
    'source',
    'created_by',
    'audience',
])]
class PanelAlert extends Model
{
    use HasFactory;
    use HasTranslations;

    /** Campos traducibles vía la tabla polimórfica `translations`. */
    protected array $translatable = ['text', 'action_label'];

    protected function casts(): array
    {
        return [
            'visible_from' => 'datetime',
            'visible_until' => 'datetime',
            'schedule_changed_at' => 'datetime',
            'last_materialized_at' => 'datetime',
            'duration_minutes' => 'integer',
            'audience' => AsAudience::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Scope to alerts currently visible: visible_from <= now AND (visible_until IS NULL OR visible_until >= now).
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query
            ->where('visible_from', '<=', now())
            ->where(function (Builder $q) {
                $q->whereNull('visible_until')
                    ->orWhere('visible_until', '>=', now());
            });
    }

    /**
     * Recurring alerts have a cron expression that drives re-materialization.
     */
    #[Scope]
    protected function recurring(Builder $query): Builder
    {
        return $query->whereNotNull('schedule_cron');
    }

    public function isRecurring(): bool
    {
        return $this->schedule_cron !== null;
    }
}
