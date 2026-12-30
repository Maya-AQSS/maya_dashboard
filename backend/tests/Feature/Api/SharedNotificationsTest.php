<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| Avisos comunes (scope=dashboard): no tienen destinatario y los lee el widget del panel.
*/
beforeEach(function () {
    $this->signIn('dashboard.notifications.index', 'dashboard.notifications.show', 'dashboard.notifications.update');

    app(NotificationIngestionServiceInterface::class)->ingest([
        'app' => 'maya-logs', 'type' => 'logs.error_spike', 'recipient_keycloak_id' => '', 'scope' => 'dashboard',
        'title' => 'Pico de errores', 'severity' => 'critical',
    ], 'pico-1');
    Notification::factory()->create(['recipient_id' => $this->userId, 'title' => 'Mío', 'severity' => 'critical', 'read_at' => null]);

    $this->titles = fn (string $query = ''): array => array_column($this->getJson("/api/v1/notifications{$query}")->assertOk()->json('data'), 'title');
});

it('quien gestiona las alertas lee los avisos comunes que pide el widget', function () {
    $this->grant('dashboard.panel_alerts.index');

    expect(($this->titles)('?scope=dashboard&is_critical=1&acknowledged=0'))->toBe(['Pico de errores'])
        ->and(($this->titles)('?scope=dashboard&is_critical=0'))->toBe([]);
});

it('sin ese permiso, el filtro sigue mirando solo la bandeja propia', function () {
    expect(($this->titles)('?scope=dashboard'))->toBe([]);
});

it('los avisos comunes no se mezclan con la bandeja ni cuentan como no leídos', function () {
    $this->grant('dashboard.panel_alerts.index');

    expect(($this->titles)())->toBe(['Mío']);
    $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread', 1);
});

it('leer un aviso común no lo marca para nadie, y no se puede reconocer ni borrar', function () {
    $this->grant('dashboard.panel_alerts.index');
    $shared = Notification::where('scope', 'dashboard')->sole();

    foreach (['read', 'acknowledge', 'resolve'] as $action) {
        $this->postJson("/api/v1/notifications/{$shared->id}/{$action}")->assertNotFound();
    }
    $this->deleteJson("/api/v1/notifications/{$shared->id}")->assertNotFound();

    expect($shared->fresh())->read_at->toBeNull()->acknowledged_at->toBeNull();
});

it('no enseña los avisos personales de otros', function () {
    $this->grant('dashboard.panel_alerts.index');
    Notification::factory()->create(['recipient_id' => $this->createUser(), 'title' => 'Ajeno', 'scope' => 'both']);
    Notification::factory()->create(['recipient_id' => $this->createUser(), 'title' => 'Ajeno', 'scope' => 'dashboard']);

    expect(($this->titles)('?scope=dashboard'))->toBe(['Pico de errores'])
        ->and(($this->titles)('?scope=both'))->toBe([]);
});
