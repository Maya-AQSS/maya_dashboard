<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\PanelAlert;
use App\Observers\Concerns\FormatsAuditValues;
use App\Services\PanelAlerts\PanelAlertAuditTrail;
use Illuminate\Support\Facades\DB;

/**
 * Audits every mutation of a panel_alerts row with its before/after values, so forensic queries
 * can reconstruct who created, modified or removed a visible panel alert.
 *
 * Recipients are not notified from here: the translations are saved after the row, and an
 * edit may change only them (see PanelAlertService).
 */
final class PanelAlertObserver
{
    use FormatsAuditValues;

    public function __construct(private readonly PanelAlertAuditTrail $audit) {}

    public function created(PanelAlert $alert): void
    {
        $this->recordAfterCommit('created', $alert, null, $alert->getAttributes());
    }

    public function updated(PanelAlert $alert): void
    {
        $new = $alert->getChanges();

        if ($new === []) {
            return;
        }

        $this->recordAfterCommit('updated', $alert, array_intersect_key($alert->getRawOriginal(), $new), $new);
    }

    public function deleted(PanelAlert $alert): void
    {
        $this->recordAfterCommit('deleted', $alert, $alert->getAttributes(), null);
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function recordAfterCommit(string $action, PanelAlert $alert, ?array $previous, ?array $new): void
    {
        $previous = $previous === null ? null : $this->auditValues($alert, $previous);
        $new = $new === null ? null : $this->auditValues($alert, $new);
        $alertId = (int) $alert->getKey();

        DB::afterCommit(fn () => $this->audit->record($action, $alertId, $previous, $new));
    }
}
