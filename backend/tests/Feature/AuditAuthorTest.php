<?php

declare(strict_types=1);

use App\Models\Application;
use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
 * Quien hace el cambio sale del token. Aquí desaparece de la vista de personas de Odoo justo antes de
 * guardar, que es lo que ve la aplicación si esa vista deja de responder a mitad de la petición.
 */
beforeEach(function () {
    $this->signIn(
        'dashboard.panel_alerts.update', 'dashboard.panel_alert_rules.update',
        'dashboard.notifications.update', 'dashboard.dashboard.update',
    );
    $this->definition = NotificationDefinition::factory()->scheduled()->create(['key' => 'x.scheduled', 'enabled' => true]);
    $this->rule = NotificationRule::factory()->create(['evaluator_key' => 'x.scheduled']);
    $this->notification = Notification::factory()->create(['recipient_id' => $this->userId, 'read_at' => null]);
    $this->application = Application::create(['name' => 'App', 'slug' => 'app', 'traefik_url' => 'https://app.maya.test']);
    $this->audits = [];

    Event::listen('eloquent.saving: *', function (): void {
        User::query()->whereKey($this->userId)->delete();
    });
});

it('atribuye cada cambio a quien lo hace aunque Odoo se corte a mitad', function (string $entityType, string $method, string $url, array $body = []) {
    $url = strtr($url, [
        '{definition}' => $this->definition->id, '{rule}' => $this->rule->id,
        '{notification}' => $this->notification->id, '{user}' => $this->userId,
    ]);

    $this->json($method, "/api/v1/{$url}", $body === ['application_id'] ? ['application_id' => $this->application->id] : $body)
        ->assertOk();

    expect($this->audits)->toHaveCount(1)
        ->and($this->audits[0])->toMatchArray([
            'entityType' => $entityType,
            'userId' => $this->userId,
            'ipAddress' => '127.0.0.1',
            'userAgent' => 'Symfony',
        ]);
})->with([
    'un tipo de aviso' => ['notification_definition', 'PUT', 'notification-definitions/{definition}', ['enabled' => false]],
    'una regla' => ['notification_rule', 'PUT', 'notification-rules/{rule}', ['name' => 'Otra']],
    'un aviso' => ['notification', 'POST', 'notifications/{notification}/read'],
    'un favorito' => ['user_favorite_application', 'POST', 'dashboard/user/{user}/favorites', ['application_id']],
    'el panel' => ['user_dashboard_layout', 'PUT', 'dashboard/user/{user}/dashboard-layout', ['layout' => []]],
]);

it('la descripción de un aviso leído dice quién lo leyó', function () {
    $this->postJson("/api/v1/notifications/{$this->notification->id}/read")->assertOk();

    expect($this->audits[0]['newValue']['_context']['description'])->toContain($this->userId)->not->toContain('sistema');
});

it('sin petición, el cambio es del sistema y no lleva dirección ni navegador', function () {
    NotificationDefinition::factory()->create();

    expect($this->audits[0])->toMatchArray(['userId' => 'system', 'ipAddress' => null, 'userAgent' => null]);
});
