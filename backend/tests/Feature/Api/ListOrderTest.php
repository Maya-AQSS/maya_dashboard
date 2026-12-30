<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->signIn('dashboard.panel_alerts.index', 'dashboard.panel_alert_rules.index', 'dashboard.notifications.index');
});

it('un listado paginado no repite filas ni se salta otras cuando empatan', function (string $url, string $table, Closure $seed) {
    foreach (range(1, 30) as $_) {
        $seed($this);
    }
    // PostgreSQL devuelve los empates en el orden en que encuentra las filas: moverlas lo altera.
    DB::table($table)->whereRaw('id % 3 = 0')->update(['updated_at' => now()]);

    $ids = [];
    foreach (range(1, 6) as $page) {
        $path = str_replace('{user}', $this->userId, $url);
        $ids = [...$ids, ...array_column($this->getJson("/api/v1/{$path}per_page=5&page={$page}")->assertOk()->json('data'), 'id')];
    }

    expect($ids)->toHaveCount(30)->and(array_unique($ids))->toHaveCount(30);
})->with([
    'alertas' => ['panel-alerts?', 'panel_alerts', fn ($test) => $test->createAlert()],
    'reglas' => ['notification-rules?', 'notification_rules', fn ($test) => NotificationRule::factory()->create(['name' => 'Igual'])],
    'aplicaciones' => ['dashboard/user/{user}/applications?', 'applications', fn ($test) => Application::create(['name' => 'Igual', 'slug' => fake()->unique()->slug()])],
]);

it('todos los listados paginados acaban ordenando por id', function (string $url) {
    $this->createAlert();
    NotificationDefinition::factory()->create();
    NotificationRule::factory()->create();
    Notification::factory()->create(['recipient_id' => $this->userId]);
    $app = Application::create(['name' => 'App', 'slug' => 'app']);
    DB::table('user_favorite_applications')->insert(['user_id' => $this->userId, 'application_id' => $app->id]);

    DB::enableQueryLog();
    $this->getJson('/api/v1/'.str_replace('{user}', $this->userId, $url))->assertOk();

    $paginated = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql): bool => str_contains($sql, 'limit') && str_contains($sql, 'offset'));

    expect($paginated)->toHaveCount(1)
        ->and($paginated->first())->toMatch('/order by .*"id" (asc|desc) limit/');
})->with([
    'notifications', 'notifications?sort_by=read_at&sort_dir=asc', 'panel-alerts', 'panel-alerts?sort_by=severity',
    'notification-rules', 'notification-definitions', 'notification-definitions?sort_by=default_severity',
    'dashboard/user/{user}/applications', 'dashboard/user/{user}/favorites',
]);

it('lista los favoritos por nombre', function () {
    foreach (['Maya DMS', 'Aules', 'Odoo'] as $name) {
        $app = Application::create(['name' => $name, 'slug' => str($name)->slug()]);
        DB::table('user_favorite_applications')->insert(['user_id' => $this->userId, 'application_id' => $app->id]);
    }

    $names = array_column($this->getJson("/api/v1/dashboard/user/{$this->userId}/favorites")->assertOk()->json('data'), 'name');

    expect($names)->toBe(['Aules', 'Maya DMS', 'Odoo']);
});

it('ordena por gravedad según su importancia', function () {
    $severities = ['info', 'critical', 'low', 'high', 'medium'];
    foreach ($severities as $severity) {
        $this->createAlert(['severity' => $severity]);
        NotificationDefinition::factory()->create(['default_severity' => $severity]);
        Notification::factory()->create(['recipient_id' => $this->userId, 'severity' => $severity]);
    }
    $order = fn (string $url, string $field): array => array_column($this->getJson("/api/v1/{$url}")->assertOk()->json('data'), $field);

    expect($order('panel-alerts?sort_by=severity&sort_dir=desc', 'severity'))->toBe(['critical', 'high', 'medium', 'low', 'info'])
        ->and($order('panel-alerts?sort_by=severity&sort_dir=asc', 'severity'))->toBe(['info', 'low', 'medium', 'high', 'critical'])
        ->and($order('notification-definitions?sort_by=default_severity&sort_dir=desc', 'default_severity'))->toBe(['critical', 'high', 'medium', 'low', 'info']);
});
