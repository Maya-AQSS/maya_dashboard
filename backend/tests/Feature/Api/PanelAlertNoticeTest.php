<?php

declare(strict_types=1);

use App\Models\PanelAlert;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| Cuándo se avisa a los destinatarios de una alerta y con qué texto.
*/
beforeEach(function () {
    $this->freezeSecond();
    $this->signIn('dashboard.panel_alerts.create', 'dashboard.panel_alerts.update');

    $this->payload = [
        'severity' => 'low',
        'visible_from' => now()->toIso8601String(),
        'visible_until' => now()->addDay()->toIso8601String(),
        'default_locale' => 'es',
        'translations' => ['text' => ['es' => 'Hola', 'en' => 'Hello']],
        'notify_all' => true,
    ];
});

it('el aviso de una alerta nueva lleva todos sus idiomas', function () {
    $this->postJson('/api/v1/panel-alerts', $this->payload)->assertCreated();

    expect($this->sentNotifications)->toHaveCount(1)
        ->and($this->sentNotifications[0]['metadata']['i18n']['body'])->toEqual(['es' => 'Hola', 'en' => 'Hello'])
        ->and(array_column($this->audits, 'action'))->toBe(['created', 'notified']);
});

it('el aviso de una edición lleva los textos nuevos', function () {
    $id = $this->postJson('/api/v1/panel-alerts', $this->payload)->json('data.id');
    $this->sentNotifications = [];

    $this->putJson("/api/v1/panel-alerts/{$id}", ['translations' => ['text' => ['es' => 'Adiós', 'en' => 'Bye']]])->assertOk();

    expect($this->sentNotifications)->toHaveCount(1)
        ->and($this->sentNotifications[0]['body'])->toBe('Adiós')
        ->and($this->sentNotifications[0]['metadata']['i18n']['body'])->toEqual(['es' => 'Adiós', 'en' => 'Bye']);
});

it('avisa si solo cambia el texto de otro idioma', function () {
    $id = $this->postJson('/api/v1/panel-alerts', $this->payload)->json('data.id');
    $this->sentNotifications = [];

    $this->putJson("/api/v1/panel-alerts/{$id}", ['translations' => ['text' => ['es' => 'Hola', 'en' => 'Hi']]])->assertOk();

    expect($this->sentNotifications)->toHaveCount(1)
        ->and($this->sentNotifications[0]['metadata']['i18n']['body']['en'])->toBe('Hi');
});

it('no vuelve a avisar si se guarda sin cambiar nada', function (array $audience) {
    $this->joinTeam($this->userId, 'T1');
    $payload = [...$this->payload, ...$audience];
    $id = $this->postJson('/api/v1/panel-alerts', $payload)->assertCreated()->json('data.id');
    $this->sentNotifications = $this->audits = [];

    $this->putJson("/api/v1/panel-alerts/{$id}", $payload)->assertOk();
    $this->putJson("/api/v1/panel-alerts/{$id}", $payload)->assertOk();

    expect($this->sentNotifications)->toBe([])
        ->and($this->audits)->toBe([]);
})->with([
    'para todos' => [['notify_all' => true]],
    'para un equipo' => [['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => 'T1']],
]);

it('no vuelve a avisar al guardar igual una alerta anterior a las traducciones', function () {
    $alert = $this->createAlert(['text' => 'Hola']);

    $this->putJson("/api/v1/panel-alerts/{$alert->id}", ['text' => 'Hola'])->assertOk();

    expect($this->sentNotifications)->toBe([]);
});

it('no avisa si solo cambia el cron', function () {
    $alert = $this->createAlert(['schedule_cron' => '0 9 * * 1']);

    $this->putJson("/api/v1/panel-alerts/{$alert->id}", ['schedule_cron' => '0 8 * * 1'])->assertOk();

    expect($this->sentNotifications)->toBe([])
        ->and(array_column($this->audits, 'action'))->toBe(['updated']);
});

it('avisa si cambia la audiencia', function () {
    $this->joinTeam($this->userId, 'T1');
    $alert = $this->createAlert();

    $this->putJson("/api/v1/panel-alerts/{$alert->id}", ['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => 'T1'])->assertOk();

    expect(array_column($this->sentNotifications, 'recipientId'))->toBe([$this->userId])
        ->and(array_column($this->audits, 'action'))->toBe(['updated', 'renotified']);
});

it('no deja la alerta guardada si no se puede leer a quién avisar', function () {
    $repository = Mockery::mock(AlertAudienceRepositoryInterface::class);
    $repository->shouldReceive('cursorRecipientIdsForAudience')->andThrow(new RuntimeException('Odoo caído'));
    $this->app->instance(AlertAudienceRepositoryInterface::class, $repository);

    $this->postJson('/api/v1/panel-alerts', $this->payload)->assertServerError();

    expect(PanelAlert::count())->toBe(0)
        ->and($this->audits)->toBe([]);
});
