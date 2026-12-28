<?php

declare(strict_types=1);

use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->signIn('dashboard.panel_alerts.create', 'dashboard.panel_alerts.update', 'dashboard.panel_alert_rules.create', 'dashboard.panel_alert_rules.update');
    NotificationDefinition::factory()->scheduled()->create(['key' => 'x.scheduled']);

    $this->send = function (string $case, string $cron) {
        [$verb, $url, $data] = match ($case) {
            'crear alerta' => ['POST', 'panel-alerts', [
                'text' => 'Aviso', 'severity' => 'low', 'visible_from' => now()->toIso8601String(), 'duration_minutes' => 60,
            ]],
            'editar alerta' => ['PUT', 'panel-alerts/'.$this->createAlert(['duration_minutes' => 60])->id, []],
            'crear regla' => ['POST', 'notification-rules', ['evaluator_key' => 'x.scheduled', 'name' => 'Regla']],
            'editar regla' => ['PUT', 'notification-rules/'.NotificationRule::factory()->create()->id, []],
        };

        return $this->json($verb, "/api/v1/{$url}", [...$data, 'schedule_cron' => $cron]);
    };
});

it('rechaza un cron que no se entiende o que no se cumple nunca', function (string $case, string $cron, string $message) {
    ($this->send)($case, $cron)
        ->assertUnprocessable()
        ->assertJsonPath('errors.schedule_cron.0', __($message));
})->with(['crear alerta', 'editar alerta', 'crear regla', 'editar regla'])->with([
    'sin sentido' => ['cada lunes', 'validation.cron.invalid'],
    '30 de febrero' => ['0 0 30 2 *', 'validation.cron.never_runs'],
]);

it('admite un cron que se cumple aunque tarde años', function (string $case, string $cron) {
    expect(($this->send)($case, $cron)->status())->toBeIn([200, 201]);
})->with(['crear alerta', 'editar alerta', 'crear regla', 'editar regla'])->with(['0 9 * * 1', '0 0 29 2 *', '@daily']);
