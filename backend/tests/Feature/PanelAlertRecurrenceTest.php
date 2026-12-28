<?php

declare(strict_types=1);

use App\DTOs\AlertAudienceDto;
use App\Models\PanelAlert;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use App\Services\Contracts\AlertAudienceServiceInterface;
use App\Services\PanelAlerts\PanelAlertMaterializer;
use App\Services\PanelAlerts\PanelAlertService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Str;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(fn () => $this->signIn());

function recurringAlert(array $overrides = []): PanelAlert
{
    return PanelAlert::forceCreate(array_merge([
        'text' => 'Recurring alert',
        'severity' => 'high',
        'visible_from' => now()->subDays(2),
        'visible_until' => now()->subDay(),
        'schedule_cron' => '0 9 * * 1',
        'duration_minutes' => 120,
        'last_materialized_at' => now()->subDays(8),
        'source' => 'manual',
        'created_by' => (string) Str::uuid(),
        'audience' => AlertAudienceDto::allRecipients(),
    ], $overrides));
}

// ─── Materializer (recurrence) ──────────────────────────────────────────────

it('re-materializes a recurring alert whose cron is due', function () {
    $now = Carbon::parse('2026-06-08 10:00:00'); // a Monday, after 09:00
    // The fixture's dates are relative to now(): freeze it so last_materialized_at
    // (now − 8 days) falls before the Monday 09:00 run, whatever the real date is.
    $this->travelTo($now);

    $alert = recurringAlert();

    $this->sentNotifications = [];

    expect(app(PanelAlertMaterializer::class)->run($now))->toBe(['materialized' => 1, 'failed' => 0])
        ->and($this->sentNotifications)->toHaveCount(1);

    $alert->refresh();
    expect($alert->visible_from->toDateTimeString())->toBe('2026-06-08 10:00:00');
    expect($alert->visible_until->toDateTimeString())->toBe('2026-06-08 12:00:00'); // +120 min
    expect($alert->last_materialized_at->toDateTimeString())->toBe('2026-06-08 10:00:00');
});

it('does not re-materialize when the cron is not yet due', function () {
    recurringAlert(['last_materialized_at' => Carbon::parse('2026-06-08 09:00:00')]);

    // Tuesday — next Monday run hasn't happened since last materialization.
    $now = Carbon::parse('2026-06-09 10:00:00');

    expect(app(PanelAlertMaterializer::class)->run($now)['materialized'])->toBe(0);
});

it('ignores non-recurring alerts', function () {
    PanelAlert::factory()->create(['schedule_cron' => null]);

    expect(app(PanelAlertMaterializer::class)->run(now())['materialized'])->toBe(0);
});

// ─── Cuándo toca y cuánto dura ───────────────────────────────────────────────

it('no publica una alerta recurrente antes de su inicio y sí en la primera repetición desde él', function () {
    $this->travelTo('2026-06-01 10:00:00');
    $alert = recurringAlert([
        'schedule_cron' => '0 9 * * *',
        'visible_from' => '2026-07-01 09:00:00',
        'visible_until' => '2026-07-01 11:00:00',
        'last_materialized_at' => null,
    ]);
    $run = fn (string $at) => app(PanelAlertMaterializer::class)->run(Carbon::parse($at))['materialized'];

    expect($run('2026-06-02 09:00:05'))->toBe(0)
        ->and($run('2026-07-01 08:59:59'))->toBe(0)
        ->and($alert->fresh()->visible_from->toDateTimeString())->toBe('2026-07-01 09:00:00')
        ->and($run('2026-07-01 09:00:05'))->toBe(1)
        ->and($run('2026-07-01 09:01:05'))->toBe(0)
        ->and($run('2026-07-02 09:00:05'))->toBe(1);
});

it('no se adelanta ni unos segundos si el inicio cae dentro del minuto del cron', function () {
    $this->travelTo('2026-06-01 10:00:00');
    recurringAlert(['schedule_cron' => '0 9 * * *', 'visible_from' => '2026-07-01 09:00:30', 'last_materialized_at' => null]);
    $run = fn (string $at) => app(PanelAlertMaterializer::class)->run(Carbon::parse($at))['materialized'];

    expect($run('2026-07-01 09:00:05'))->toBe(0)
        ->and($run('2026-07-01 09:01:05'))->toBe(1);
});

it('sin duración, cada repetición dura lo que la ventana anterior', function () {
    $this->travelTo('2026-06-08 08:00:00');
    $alert = recurringAlert([
        'visible_from' => '2026-06-01 09:00:00',
        'visible_until' => '2026-06-01 12:30:00',
        'duration_minutes' => null,
        'last_materialized_at' => '2026-06-01 09:00:00',
    ]);

    app(PanelAlertMaterializer::class)->run(Carbon::parse('2026-06-08 09:00:00'));

    expect($alert->fresh()->visible_until->toDateTimeString())->toBe('2026-06-08 12:30:00');
});

it('cuenta las repeticiones desde que se pone o se cambia el cron, no desde antes', function (array $alert) {
    $this->travelTo('2026-12-28 10:00:30'); // lunes
    $this->grant('dashboard.panel_alerts.update');
    $alert = recurringAlert([
        'visible_from' => now()->subDays(60),
        'visible_until' => now()->subDays(59),
        'created_at' => now()->subDays(60),
        'duration_minutes' => 60,
        ...$alert,
    ]);

    $this->putJson("/api/v1/panel-alerts/{$alert->id}", ['schedule_cron' => '0 9 * * 5'])->assertOk();

    expect(app(PanelAlertMaterializer::class)->run()['materialized'])->toBe(0);
    $this->travelTo('2027-01-01 09:00:05'); // viernes
    expect(app(PanelAlertMaterializer::class)->run()['materialized'])->toBe(1);
})->with([
    'sin cron hasta ahora' => [['schedule_cron' => null, 'last_materialized_at' => null]],
    'mensual hasta ahora' => [['schedule_cron' => '0 9 1 * *', 'last_materialized_at' => '2026-12-01 09:00:00']],
]);

// ─── Una alerta que falla no detiene a las demás ─────────────────────────────

it('sigue con las demás si el cron de una alerta no se puede calcular', function (string $cron) {
    Exceptions::fake();
    $broken = recurringAlert(['schedule_cron' => $cron]);
    $healthy = recurringAlert(['schedule_cron' => '* * * * *']);

    $this->artisan('panel-alerts:materialize')
        ->expectsOutputToContain('Re-materialized 1 ')
        ->expectsOutputToContain('1 recurring panel alert(s) could not be processed')
        ->assertFailed();

    expect($healthy->fresh()->last_materialized_at->isToday())->toBeTrue();
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), "Panel alert {$broken->id} "));
})->with(['30 de febrero' => '0 0 30 2 *', 'sin sentido' => 'cada lunes']);

it('repite en la pasada siguiente la alerta cuyo aviso no se pudo preparar', function () {
    Exceptions::fake();
    $this->freezeSecond();
    $lastRun = now()->subHour();
    $first = recurringAlert(['schedule_cron' => '* * * * *', 'last_materialized_at' => $lastRun]);
    $second = recurringAlert(['schedule_cron' => '* * * * *', 'last_materialized_at' => $lastRun]);

    $real = app(AlertAudienceRepositoryInterface::class);
    $calls = 0;
    $flaky = Mockery::mock(AlertAudienceRepositoryInterface::class);
    $flaky->shouldReceive('cursorRecipientIdsForAudience')->andReturnUsing(function ($audience) use ($real, &$calls) {
        return ++$calls === 1 ? throw new RuntimeException('Odoo caído') : $real->cursorRecipientIdsForAudience($audience);
    });
    $this->app->instance(AlertAudienceRepositoryInterface::class, $flaky);

    expect(app(PanelAlertMaterializer::class)->run())->toBe(['materialized' => 1, 'failed' => 1])
        ->and($first->fresh()->last_materialized_at->equalTo($lastRun))->toBeTrue()
        ->and($second->fresh()->last_materialized_at->equalTo(now()))->toBeTrue()
        ->and($this->sentNotifications)->toHaveCount(1);

    expect(app(PanelAlertMaterializer::class)->run())->toBe(['materialized' => 1, 'failed' => 0])
        ->and($first->fresh()->last_materialized_at->equalTo(now()))->toBeTrue()
        ->and($this->sentNotifications)->toHaveCount(2);
});

// ─── Window computation from duration (fix B2) ───────────────────────────────

it('derives visible_until from duration_minutes on create', function () {
    $audience = Mockery::mock(AlertAudienceServiceInterface::class);
    $audience->shouldReceive('attributesForPersist')->andReturnUsing(fn ($creator, $data) => array_merge(
        $data,
        AlertAudienceDto::allRecipients()->toPersistenceArray(),
    ));

    $service = app()->make(PanelAlertService::class, ['audience' => $audience]);

    $dto = $service->create([
        'text' => 'Timed alert',
        'severity' => 'medium',
        'visible_from' => '2026-06-08 10:00:00',
        'duration_minutes' => 90,
        // no explicit visible_until
    ], (string) Str::uuid());

    expect($dto->visibleUntil)->not->toBeNull();
    expect(Carbon::parse($dto->visibleUntil)->toDateTimeString())->toBe('2026-06-08 11:30:00');
});
