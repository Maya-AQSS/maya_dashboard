<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Models\PanelAlert;
use App\Models\UserDashboardLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| PostgreSQL y Eloquent escriben el mismo valor de forma distinta. Si los dos lados del diff no
| llevan el mismo formato, la auditoría muestra como cambio lo que solo es otra escritura.
*/
beforeEach(function () {
    $this->signIn();
    $this->freezeSecond();
});

it('publica las fechas de los dos lados en ISO 8601', function () {
    $alert = $this->createAlert(['visible_until' => now()->addDay()]);

    $alert->fresh()->update(['visible_until' => now()->addDays(9)]);

    $diff = collect($this->audits)->firstWhere('action', 'updated');
    expect($diff['previousValue']['visible_until'])->toBe(now()->addDay()->toIso8601ZuluString())
        ->and($diff['newValue']['visible_until'])->toBe(now()->addDays(9)->toIso8601ZuluString());
});

it('publica el JSON de los dos lados decodificado y con las claves en el mismo orden', function () {
    $widget = fn (int $x): array => ['i' => 'fichajes', 'x' => $x, 'y' => 0, 'w' => 4, 'h' => 2];
    $layout = UserDashboardLayout::forceCreate(['user_id' => $this->userId, 'layout' => [$widget(0)]]);

    $layout->fresh()->update(['layout' => [$widget(6)]]);

    $diff = collect($this->audits)->firstWhere('action', 'updated');
    expect($diff['previousValue']['layout'])->toBe([['h' => 2, 'i' => 'fichajes', 'w' => 4, 'x' => 0, 'y' => 0]])
        ->and($diff['newValue']['layout'])->toBe([['h' => 2, 'i' => 'fichajes', 'w' => 4, 'x' => 6, 'y' => 0]]);
});

it('publica la audiencia de los dos lados con la misma forma', function () {
    $alert = $this->createAlert();

    $alert->fresh()->update(['audience' => $this->teamAudience('T1')]);

    $diff = collect($this->audits)->firstWhere('action', 'updated');
    expect(array_keys($diff['previousValue']['audience']))->toBe(array_keys($diff['newValue']['audience']))
        ->and($diff['previousValue']['audience']['notify_all'])->toBeTrue()
        ->and($diff['newValue']['audience']['audience_team_id'])->toBe('T1');
});

it('usa el mismo formato al crear y al borrar', function () {
    $alert = PanelAlert::findOrFail($this->createAlert()->id);
    $notification = Notification::factory()->create(['recipient_id' => $this->userId, 'params' => ['count' => 3]]);

    $alert->delete();
    $notification->fresh()->delete();

    $created = collect($this->audits)->where('entityType', 'notification')->firstWhere('action', 'created');
    $deleted = collect($this->audits)->where('action', 'deleted')->keyBy('entityType');
    expect($created['newValue']['params'])->toBe(['count' => 3])
        ->and($deleted['notification']['previousValue']['params'])->toBe(['count' => 3])
        ->and($deleted['panel_alert']['previousValue']['visible_from'])->toBe(now()->subHour()->toIso8601ZuluString())
        ->and($deleted['panel_alert']['previousValue']['audience']['notify_all'])->toBeTrue();
});

it('deja el texto tal cual aunque parezca JSON', function () {
    $alert = $this->createAlert(['text' => '[revisar]']);

    $alert->fresh()->update(['text' => '["no", "es", "json"]']);

    $diff = collect($this->audits)->firstWhere('action', 'updated');
    expect($diff['previousValue']['text'])->toBe('[revisar]')
        ->and($diff['newValue']['text'])->toBe('["no", "es", "json"]');
});
