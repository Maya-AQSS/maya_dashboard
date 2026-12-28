<?php

declare(strict_types=1);

namespace App\Services\PanelAlerts;

use App\Models\PanelAlert;
use App\Repositories\Contracts\PanelAlertRepositoryInterface;
use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use Cron\CronExpression;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Re-materializes recurring panel alerts: when a recurring alert's cron is due,
 * shifts its visibility window to a fresh occurrence (visible_from = now, for as
 * long as duration_minutes or, without it, as long as the window it replaces) so it
 * surfaces again in the widget and bell, and notifies its recipients again.
 */
final class PanelAlertMaterializer
{
    public function __construct(
        private readonly PanelAlertRepositoryInterface $alerts,
        private readonly PanelAlertNotificationServiceInterface $notifications,
    ) {}

    /**
     * An alert that fails is reported and retried on the next pass; it never stops the rest.
     *
     * @return array{materialized: int, failed: int}
     */
    public function run(?Carbon $now = null): array
    {
        $now = $now ?? now();
        $result = ['materialized' => 0, 'failed' => 0];

        foreach ($this->alerts->allRecurring() as $alert) {
            try {
                if ($this->isDue($alert, $now)) {
                    $this->materialize($alert, $now);
                    $result['materialized']++;
                }
            } catch (Throwable $e) {
                $result['failed']++;
                report(new RuntimeException("Panel alert {$alert->id} could not be materialized: {$e->getMessage()}", previous: $e));
            }
        }

        return $result;
    }

    public function isDue(PanelAlert $alert, Carbon $now): bool
    {
        // La primera ventana la fija quien crea la alerta: antes de su inicio no hay repeticiones.
        if ($alert->schedule_cron === null || $now->lessThan($alert->visible_from)) {
            return false;
        }

        $cron = new CronExpression($alert->schedule_cron);
        $since = $this->countsSince($alert);

        // Due when a scheduled run falls in (since, now]; one that coincides with a start
        // still to be materialized counts too.
        $nextRun = $alert->visible_from->greaterThan($since)
            ? $cron->getNextRunDate($alert->visible_from, allowCurrentDate: true, timeZone: config('app.timezone'))
            : $cron->getNextRunDate($since, timeZone: config('app.timezone'));

        return $nextRun <= $now;
    }

    /**
     * Last time we materialized, or when the current cron was set if that is later.
     */
    private function countsSince(PanelAlert $alert): Carbon
    {
        $since = $alert->last_materialized_at ?? $alert->created_at;

        return $alert->schedule_changed_at?->greaterThan($since) ? $alert->schedule_changed_at : $since;
    }

    private function materialize(PanelAlert $alert, Carbon $now): void
    {
        $until = match (true) {
            $alert->duration_minutes !== null => $now->copy()->addMinutes($alert->duration_minutes),
            $alert->visible_until !== null => $now->copy()->add($alert->visible_from->diff($alert->visible_until)),
            default => null,
        };

        DB::transaction(function () use ($alert, $now, $until): void {
            $this->alerts->update($alert, [
                'visible_from' => $now,
                'visible_until' => $until,
                'last_materialized_at' => $now,
            ]);

            $this->notifications->notifyAfterCommit($alert->id, 'renotified');
        });
    }
}
