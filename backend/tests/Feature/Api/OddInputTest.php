<?php

declare(strict_types=1);

use App\Models\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| Una petición rara no puede acabar en un error de la base.
*/
beforeEach(fn () => $this->signIn(
    'dashboard.notifications.index', 'dashboard.notifications.show', 'dashboard.notifications.update',
    'dashboard.panel_alerts.index', 'dashboard.panel_alerts.show', 'dashboard.panel_alerts.update', 'dashboard.panel_alerts.delete',
    'dashboard.panel_alert_rules.index', 'dashboard.panel_alert_rules.show', 'dashboard.panel_alert_rules.update',
));

it('un orden vacío usa el de siempre', function (string $url) {
    $this->getJson('/api/v1/'.str_replace('{user}', $this->userId, $url))->assertOk();
})->with([
    'notifications?sort_by=&sort_dir=', 'notification-rules?sort_by=&sort_dir=', 'notification-definitions?sort_by=&sort_dir=',
    'panel-alerts?sort_by=&sort_dir=', 'dashboard/user/{user}/applications?sort_by=&sort_dir=',
]);

it('un id de veintitrés cifras no existe', function (string $verb, string $url) {
    $this->json($verb, '/api/v1/'.str_replace('{id}', '99999999999999999999999', $url))->assertNotFound();
})->with([
    ['GET', 'notifications/{id}'], ['POST', 'notifications/{id}/read'], ['DELETE', 'notifications/{id}'],
    ['PUT', 'notification-definitions/{id}'], ['GET', 'notification-rules/{id}'], ['PUT', 'notification-rules/{id}'],
    ['GET', 'panel-alerts/{id}'], ['PUT', 'panel-alerts/{id}'], ['DELETE', 'panel-alerts/{id}'],
]);

it('filtra la bandeja por fecha, con hora o sin ella', function (string $query, array $expected) {
    foreach (['2026-12-27 23:00:00', '2026-12-28 09:00:00', '2026-12-28 23:30:00'] as $at) {
        Notification::factory()->create(['recipient_id' => $this->userId, 'title' => $at, 'created_at' => $at]);
    }

    $titles = array_column($this->getJson("/api/v1/notifications?sort_dir=asc&{$query}")->assertOk()->json('data'), 'title');

    expect($titles)->toBe($expected);
})->with([
    'hasta un día, entero' => ['date_to=2026-12-28', ['2026-12-27 23:00:00', '2026-12-28 09:00:00', '2026-12-28 23:30:00']],
    'hasta una hora' => ['date_to=2026-12-28T10:00:00Z', ['2026-12-27 23:00:00', '2026-12-28 09:00:00']],
    'desde un día' => ['date_from=2026-12-28', ['2026-12-28 09:00:00', '2026-12-28 23:30:00']],
    'desde una hora' => ['date_from=2026-12-28T10:00:00Z', ['2026-12-28 23:30:00']],
]);

it('una fecha que la base no admite se rechaza', function (string $url, string $field) {
    $this->grant('dashboard.bookings');

    $this->getJson("/api/v1/dashboard/user/{$this->userId}/{$url}")->assertUnprocessable()->assertJsonValidationErrorFor($field);
})->with([
    'fichajes' => ['attendances?date=0000-01-01', 'date'],
    'reservas' => ['bookings?from=0000-01-01&to=2026-12-28', 'from'],
]);
