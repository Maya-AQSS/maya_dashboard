<?php

declare(strict_types=1);

use App\Models\PanelAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->freezeSecond();
    $this->signIn('dashboard.panel_alerts.create', 'dashboard.panel_alerts.update');
    $this->edit = fn (PanelAlert $alert, array $data) => $this->putJson("/api/v1/panel-alerts/{$alert->id}", $data);
});

// ─── Ventana de visibilidad ───────────────────────────────────────────────────

it('deja editar una alerta ya empezada reenviando su misma fecha de inicio', function () {
    $alert = $this->createAlert(['visible_from' => now()->subHour()]);

    ($this->edit)($alert, ['text' => 'Nuevo', 'visible_from' => now()->subHour()->toIso8601String()])->assertOk();
    ($this->edit)($alert, ['visible_from' => now()->subHours(2)->toIso8601String()])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('visible_from');
});

it('no cambia la caducidad si la edición no toca la ventana', function () {
    $until = now()->addDays(3);
    $alert = $this->createAlert(['visible_until' => $until, 'duration_minutes' => 60, 'schedule_cron' => '0 9 * * 1']);

    ($this->edit)($alert, ['schedule_cron' => '0 8 * * 1'])->assertOk();
    expect($alert->fresh()->visible_until->equalTo($until))->toBeTrue()
        ->and($this->sentNotifications)->toBe([]);

    ($this->edit)($alert, ['text' => 'Otro'])->assertOk();
    expect($alert->fresh()->visible_until->equalTo($until))->toBeTrue();
});

it('recalcula la caducidad si cambian la duración o el inicio', function () {
    $alert = $this->createAlert(['visible_until' => now()->addDays(3), 'duration_minutes' => 60]);

    ($this->edit)($alert, ['duration_minutes' => 90])->assertOk();
    expect($alert->fresh()->visible_until->equalTo(now()->subHour()->addMinutes(90)))->toBeTrue();

    ($this->edit)($alert, ['visible_from' => now()->addDay()->toIso8601String()])->assertOk();
    expect($alert->fresh()->visible_until->equalTo(now()->addDay()->addMinutes(90)))->toBeTrue();
});

it('rechaza una ventana que acaba antes de empezar aunque solo llegue una de las dos fechas', function () {
    $alert = $this->createAlert(['visible_from' => now()->addDays(10), 'visible_until' => now()->addDays(11)]);

    ($this->edit)($alert, ['visible_until' => now()->addDay()->toIso8601String()])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('visible_until');
    ($this->edit)($alert, ['visible_from' => now()->addDays(12)->toIso8601String()])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('visible_from');

    expect($this->sentNotifications)->toBe([]);
});

it('pide duración o fin a una alerta que se repite', function () {
    $new = ['text' => 'Semanal', 'severity' => 'low', 'visible_from' => now()->toIso8601String(), 'schedule_cron' => '0 9 * * 1'];

    $this->postJson('/api/v1/panel-alerts', $new)
        ->assertUnprocessable()
        ->assertJsonPath('errors.duration_minutes.0', __('validation.panel_alert.duration_required'));
    $this->postJson('/api/v1/panel-alerts', [...$new, 'duration_minutes' => 60])->assertCreated();
    $this->postJson('/api/v1/panel-alerts', [...$new, 'visible_until' => now()->addDay()->toIso8601String()])->assertCreated();

    $endless = $this->createAlert(['visible_until' => null]);
    ($this->edit)($endless, ['schedule_cron' => '0 9 * * 1'])->assertUnprocessable()->assertJsonValidationErrorFor('duration_minutes');
    ($this->edit)($endless, ['text' => 'Sin tocar la recurrencia'])->assertOk();
    ($this->edit)($endless, ['schedule_cron' => '0 9 * * 1', 'duration_minutes' => 60])->assertOk();
    ($this->edit)($endless, ['duration_minutes' => null, 'visible_until' => null])->assertUnprocessable();
});

it('responde 404 si la alerta no existe', function () {
    $this->putJson('/api/v1/panel-alerts/9999', ['visible_until' => now()->addDay()->toIso8601String()])->assertNotFound();
});

// ─── Idiomas ──────────────────────────────────────────────────────────────────

it('usa el idioma por defecto guardado y no exige castellano', function () {
    $alert = $this->createAlert(['text' => 'Bon dia', 'default_locale' => 'va']);

    ($this->edit)($alert, ['translations' => ['text' => ['va' => 'Bona nit']]])->assertOk()->assertJsonPath('data.text', 'Bona nit');
    ($this->edit)($alert, ['translations' => ['text' => ['es' => 'Buenas noches']]])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('translations.text.va');
});

it('cambiar el texto suelto conserva los demás idiomas', function () {
    $alert = $this->createAlert(['text' => 'Hola']);
    $alert->syncTranslations('text', ['es' => 'Hola', 'en' => 'Hello']);

    ($this->edit)($alert, ['text' => 'Buenas'])->assertOk();

    expect($alert->fresh()->translationsMap()['text'])->toEqual(['es' => 'Buenas', 'en' => 'Hello']);
});

it('al cambiar el idioma por defecto, el texto pasa a ser el de ese idioma', function () {
    $alert = $this->createAlert(['text' => 'Hola', 'action_label' => 'Ver']);
    $alert->syncTranslations('text', ['es' => 'Hola', 'en' => 'Hello']);
    $alert->syncTranslations('action_label', ['es' => 'Ver', 'en' => 'See']);

    ($this->edit)($alert, ['default_locale' => 'va'])->assertUnprocessable()->assertJsonValidationErrorFor('default_locale');
    ($this->edit)($alert, ['default_locale' => 'en'])
        ->assertOk()
        ->assertJsonPath('data.text', 'Hello')
        ->assertJsonPath('data.action_label', 'See')
        ->assertJsonPath('data.translations.text.es', 'Hola');
});

it('vaciar la etiqueta del botón borra también sus traducciones', function (array $data) {
    $alert = $this->createAlert(['action_label' => 'Ver']);
    $alert->syncTranslations('action_label', ['es' => 'Ver', 'en' => 'See']);

    ($this->edit)($alert, $data)->assertOk()->assertJsonPath('data.action_label', null);

    expect($alert->fresh()->translationsMap())->not->toHaveKey('action_label');
})->with([
    'suelta' => [['action_label' => null]],
    'por idiomas' => [['translations' => ['action_label' => []]]],
]);

it('rechaza un código de idioma imposible sin guardar ni avisar', function (string $locale) {
    $this->postJson('/api/v1/panel-alerts', [
        'severity' => 'low',
        'visible_from' => now()->toIso8601String(),
        'translations' => ['text' => ['es' => 'Hola', $locale => 'x']],
    ])->assertUnprocessable()->assertJsonValidationErrorFor('translations.text');

    expect(PanelAlert::count())->toBe(0)->and($this->sentNotifications)->toBe([]);
})->with([str_repeat('x', 60), 'español', '1']);

it('admite los códigos de idioma del catálogo de Odoo', function (string $locale) {
    $this->postJson('/api/v1/panel-alerts', [
        'severity' => 'low',
        'visible_from' => now()->toIso8601String(),
        'translations' => ['text' => ['es' => 'Hola', $locale => 'x']],
    ])->assertCreated()->assertJsonPath("data.translations.text.{$locale}", 'x');
})->with(['va', 'ca_ES', 'zh-Hant']);

// ─── Tamaño ───────────────────────────────────────────────────────────────────

it('limita el tamaño del texto y el número de idiomas, al crear y al editar', function (array $data, ?string $error) {
    $base = ['severity' => 'low', 'visible_from' => now()->toIso8601String()];
    $requests = [
        $this->postJson('/api/v1/panel-alerts', [...$base, ...$data]),
        ($this->edit)($this->createAlert(), $data),
    ];

    foreach ($requests as $response) {
        $error === null ? $response->assertSuccessful() : $response->assertUnprocessable()->assertJsonValidationErrorFor($error);
    }
})->with(function () {
    $locales = fn (int $count, string $text): array => array_merge(['es' => $text], array_combine(
        array_map(fn (int $n): string => 'x'.chr(97 + $n), range(1, $count - 1)),
        array_fill(1, $count - 1, $text),
    ));

    return [
        'texto en el límite' => [['text' => str_repeat('á', 5000)], null],
        'texto largo' => [['text' => str_repeat('á', 5001)], 'text'],
        'traducción en el límite' => [['translations' => ['text' => $locales(10, str_repeat('á', 5000))]], null],
        'traducción larga' => [['translations' => ['text' => ['es' => 'Aviso', 'va' => str_repeat('á', 5001)]]], 'translations.text.va'],
        'demasiados idiomas' => [['translations' => ['text' => $locales(11, 'Aviso')]], 'translations.text'],
        'demasiados idiomas en el botón' => [['text' => 'Aviso', 'translations' => ['text' => ['es' => 'Aviso'], 'action_label' => $locales(11, 'Ver')]], 'translations.action_label'],
    ];
});

// ─── Enlace ───────────────────────────────────────────────────────────────────

it('el enlace de una alerta solo puede ser http o https, al crear y al editar', function (string $url, bool $valid) {
    $data = ['text' => 'Aviso', 'action_url' => $url];
    $responses = [
        $this->postJson('/api/v1/panel-alerts', ['severity' => 'low', 'visible_from' => now()->toIso8601String(), ...$data]),
        ($this->edit)($this->createAlert(), $data),
    ];

    foreach ($responses as $response) {
        $valid ? $response->assertSuccessful() : $response->assertUnprocessable()->assertJsonValidationErrorFor('action_url');
    }
})->with([
    ['https://dms.maya.test/documents/7', true], ['http://dms.maya.test', true],
    ['data://text/html,x', false], ['blob://dms.maya.test/x', false], ['file:///etc/hosts', false], ['ftp://sitio.test/x', false], ['javascript:alert(1)', false],
]);
