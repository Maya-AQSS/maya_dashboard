<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(fn () => $this->signIn(
    'dashboard.notifications.index', 'dashboard.notifications.show', 'dashboard.notifications.update', 'dashboard.panel_alerts.show', 'dashboard.panel_alert_rules.show',
));

it('reconoce y resuelve un aviso propio, y no el de otro', function (string $action, string $field) {
    $mine = Notification::factory()->create(['recipient_id' => $this->userId]);
    $other = Notification::factory()->create(['recipient_id' => $this->createUser()]);

    $this->postJson("/api/v1/notifications/{$mine->id}/{$action}")->assertOk();
    $this->postJson("/api/v1/notifications/{$other->id}/{$action}")->assertNotFound();

    expect($mine->fresh()->{"{$field}_at"})->not->toBeNull()
        ->and($mine->fresh()->{"{$field}_by"})->toBe($this->userId)
        ->and($other->fresh()->{"{$field}_at"})->toBeNull();
})->with([['acknowledge', 'acknowledged'], ['resolve', 'resolved']]);

it('abre un aviso propio y no el de otro', function () {
    $mine = Notification::factory()->create(['recipient_id' => $this->userId, 'title' => 'Mío']);
    $other = Notification::factory()->create(['recipient_id' => $this->createUser()]);

    $this->getJson("/api/v1/notifications/{$mine->id}")->assertOk()->assertJsonPath('data.title', 'Mío');
    $this->getJson("/api/v1/notifications/{$other->id}")->assertNotFound();
});

it('filtra la bandeja por gravedad y por aplicación', function () {
    Notification::factory()->create(['recipient_id' => $this->userId, 'severity' => 'critical', 'app' => 'maya-dms', 'title' => 'A']);
    Notification::factory()->create(['recipient_id' => $this->userId, 'severity' => 'info', 'app' => 'maya-logs', 'title' => 'B']);
    $titles = fn (string $query): array => array_column($this->getJson("/api/v1/notifications?{$query}")->assertOk()->json('data'), 'title');

    expect($titles('is_critical=1'))->toBe(['A'])
        ->and($titles('is_critical=0'))->toBe(['B'])
        ->and($titles('app=maya-logs'))->toBe(['B']);
});

it('abre una alerta y una regla por su id', function () {
    $alert = $this->createAlert(['text' => 'Corte de luz', 'schedule_cron' => '0 9 * * 1', 'duration_minutes' => 90]);
    $rule = NotificationRule::factory()->create(['name' => 'Pendientes', 'created_by' => $this->userId]);

    $this->getJson("/api/v1/panel-alerts/{$alert->id}")
        ->assertOk()
        ->assertJsonPath('data.text', 'Corte de luz')
        ->assertJsonPath('data.schedule_cron', '0 9 * * 1')
        ->assertJsonPath('data.duration_minutes', 90);
    $this->getJson("/api/v1/notification-rules/{$rule->id}")
        ->assertOk()
        ->assertJsonPath('data.name', 'Pendientes')
        ->assertJsonPath('data.created_by', $this->userId);
});

it('el catálogo solo enseña las aplicaciones activas con permiso, y filtra las favoritas', function () {
    $this->grant('dms.login');
    $names = fn (string $query = ''): array => array_column($this->getJson("/api/v1/dashboard/user/{$this->userId}/applications{$query}")->assertOk()->json('data'), 'name');
    $visible = Application::create(['name' => 'Aules', 'slug' => 'aules']);
    Application::create(['name' => 'DMS', 'slug' => 'dms', 'view_permission_slug' => 'dms.login']);
    Application::create(['name' => 'Oculta', 'slug' => 'oculta', 'view_permission_slug' => 'otra.app']);
    Application::create(['name' => 'Apagada', 'slug' => 'apagada', 'is_active' => false]);
    $this->postJson("/api/v1/dashboard/user/{$this->userId}/favorites", ['application_id' => $visible->id])->assertOk();

    expect($names())->toBe(['Aules', 'DMS'])
        ->and($names('?favorite=yes'))->toBe(['Aules'])
        ->and($names('?favorite=no'))->toBe(['DMS']);
});

it('el recordatorio de fichaje sale una sola vez al día', function () {
    NotificationDefinition::factory()->create(['key' => 'attendance.not_clocked_in', 'source_app' => 'maya-dashboard']);

    $this->postJson('/api/v1/notifications/attendance-reminder')->assertOk()->assertJsonPath('data.reminded', true);
    $this->postJson('/api/v1/notifications/attendance-reminder')->assertOk()->assertJsonPath('data.reminded', false);

    $this->assertDatabaseCount('notifications', 1);
});
