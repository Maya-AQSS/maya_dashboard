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
 * shifts its visibility window to a fresh occurrence (visible_from = now,
 * visible_until = now + duration_minutes) so it surfaces again in the widget
 * and bell, and notifies its recipients again.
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
        if ($alert->schedule_cron === null) {
            return false;
        }

        $cron = new CronExpression($alert->schedule_cron);

        // Anchor: last time we materialized, else the row's creation time.
        $since = $alert->last_materialized_at ?? $alert->created_at ?? $now->copy()->subYear();

        // Due when a scheduled run falls in (since, now].
        $nextRun = $cron->getNextRunDate($since->toDateTimeString());

        return $nextRun <= $now;
    }

    private function materialize(PanelAlert $alert, Carbon $now): void
    {
        $duration = $alert->duration_minutes;

        DB::transaction(function () use ($alert, $now, $duration): void {
            $this->alerts->update($alert, [
                'visible_from' => $now,
                'visible_until' => $duration !== null ? $now->copy()->addMinutes((int) $duration) : null,
                'last_materialized_at' => $now,
            ]);

            $this->notifications->notifyAfterCommit($alert->id, 'renotified');
        });
    }
}
