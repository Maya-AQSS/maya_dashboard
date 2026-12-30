<?php

declare(strict_types=1);

use App\DTOs\AlertAudienceDto;
use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use App\Models\PanelAlert;
use App\Repositories\Contracts\AlertAudienceRepositoryInterface;
use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Maya\Profile\Dtos\AcademicContextDto;
use Maya\Profile\Dtos\AcademicItemDto;
use Maya\Profile\Dtos\StudyDto;
use Maya\Profile\Services\Contracts\AcademicContextServiceInterface;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| A quién llega y quién ve una alerta del panel.
*/
beforeEach(function () {
    $this->freezeSecond();
    $this->signIn('dashboard.panel_alerts.create', 'dashboard.panel_alerts.update', 'dashboard.panel_alert_rules.create', 'dashboard.panel_alert_rules.update');
    $this->joinTeam($this->userId, 'T1');
    $this->outsider = $this->createUser();
    $this->payload = fn (array $audience): array => [
        'text' => 'Aviso', 'severity' => 'low', 'visible_from' => now()->toIso8601String(), ...$audience,
    ];
});

// ─── Destinatarios ────────────────────────────────────────────────────────────

it('reparte solo a los usuarios activos de la audiencia', function (array $audience, ?Closure $join) {
    $member = $this->createUser();
    $inactive = $this->createUser(active: false);
    if ($join !== null) {
        $join($this, $member);
        $join($this, $inactive);
    }

    $recipients = iterator_to_array(
        app(AlertAudienceRepositoryInterface::class)->cursorRecipientIdsForAudience(AlertAudienceDto::fromArray($audience)),
        false,
    );

    expect($recipients)->toEqualCanonicalizing($join === null ? [$this->userId, $this->outsider, $member] : [$member]);
})->with([
    'todos' => [['notify_all' => true], null],
    'equipo' => [
        ['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => 'T7'],
        fn ($test, string $user) => $test->joinTeam($user, 'T7'),
    ],
    'tipo de estudio' => [
        ['notify_all' => false, 'audience_kind' => 'academic', 'academic_level' => 'study_type', 'audience_study_type_id' => 'E'],
        fn ($test, string $user) => DB::table('user_study_types')->insert(['id' => (string) Str::uuid(), 'user_id' => $user, 'study_type_id' => 'E']),
    ],
    'estudio' => [
        ['notify_all' => false, 'audience_kind' => 'academic', 'academic_level' => 'study', 'audience_study_type_id' => 'E', 'audience_study_id' => 'S'],
        fn ($test, string $user) => DB::table('user_studies')->insert(['id' => (string) Str::uuid(), 'user_id' => $user, 'study_id' => 'S']),
    ],
    'módulo' => [
        ['notify_all' => false, 'audience_kind' => 'academic', 'academic_level' => 'module', 'audience_study_type_id' => 'E', 'audience_study_id' => 'S', 'audience_module_id' => 'M'],
        fn ($test, string $user) => DB::table('user_course_modules')->insert(['id' => (string) Str::uuid(), 'user_id' => $user, 'module_id' => 'M']),
    ],
]);

it('una audiencia que no se puede leer no llega a nadie y queda registrada', function (?string $stored) {
    Exceptions::fake();
    $alert = $this->createAlert();
    DB::table('panel_alerts')->where('id', $alert->id)->update(['audience' => $stored]);

    app(PanelAlertNotificationServiceInterface::class)->notifyAfterCommit($alert->id, 'notified');

    expect($this->sentNotifications)->toBe([]);
    $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertJsonCount(0, 'data.alerts');
    Exceptions::assertReported(fn (RuntimeException $e): bool => str_contains($e->getMessage(), "Panel alert {$alert->id} "));
})->with(['nula' => null, 'vacía' => '{}', 'sin notify_all ni grupo' => '{"severity": "low"}', 'otro tipo de JSON' => '"todos"']);

// ─── Elegir audiencia ─────────────────────────────────────────────────────────

it('elegir un equipo sin decir notify_all acota la alerta al equipo', function () {
    $team = ['audience_kind' => 'team', 'audience_team_id' => 'T1'];

    $this->postJson('/api/v1/panel-alerts', ($this->payload)($team))->assertCreated()->assertJsonPath('data.notify_all', false);
    expect(array_column($this->sentNotifications, 'recipientId'))->toBe([$this->userId]);

    $alert = $this->createAlert();
    $this->putJson("/api/v1/panel-alerts/{$alert->id}", $team)->assertOk()->assertJsonPath('data.notify_all', false);
    expect(array_column($this->sentNotifications, 'recipientId'))->toBe([$this->userId]);
});

it('sin elegir grupo, la alerta nueva va a todos', function () {
    $this->postJson('/api/v1/panel-alerts', ($this->payload)([]))->assertCreated()->assertJsonPath('data.notify_all', true);

    expect($this->sentNotifications)->toHaveCount(2);
});

it('rechaza un grupo a medias en vez de avisar a todos', function (array $audience) {
    $this->postJson('/api/v1/panel-alerts', ($this->payload)($audience))->assertUnprocessable()->assertJsonValidationErrorFor('audience_kind');

    $alert = $this->createAlert();
    $this->putJson("/api/v1/panel-alerts/{$alert->id}", $audience)->assertUnprocessable()->assertJsonValidationErrorFor('audience_kind');

    expect($this->sentNotifications)->toBe([]);
})->with(['solo el equipo' => [['audience_team_id' => 'T1']], 'notify_all falso y nada más' => [['notify_all' => false]]]);

it('las reglas siguen el mismo criterio', function () {
    NotificationDefinition::factory()->scheduled()->create(['key' => 'x.scheduled']);
    $rule = ['evaluator_key' => 'x.scheduled', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *'];

    $this->postJson('/api/v1/notification-rules', [...$rule, 'audience_kind' => 'team', 'audience_team_id' => 'T1'])
        ->assertCreated()
        ->assertJsonPath('data.notify_all', false);

    $seeded = NotificationRule::factory()->create(['audience' => null]);
    $this->grant('dashboard.panel_alert_rules.show');
    $this->getJson("/api/v1/notification-rules/{$seeded->id}")->assertOk()->assertJsonPath('data.notify_all', true);
});

it('solo deja dirigir una alerta a un equipo propio', function () {
    $team = fn (string $id): array => ['notify_all' => false, 'audience_kind' => 'team', 'audience_team_id' => $id];

    $this->postJson('/api/v1/panel-alerts', ($this->payload)($team('T1')))->assertCreated();
    $this->postJson('/api/v1/panel-alerts', ($this->payload)($team('T2')))
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor('audience_team_id');
    expect(PanelAlert::count())->toBe(1);
});

it('si no se puede consultar el contexto académico, da 503 y lo registra', function (array $audience, string $block) {
    Log::spy();
    $status = ['study_types' => 'ok', 'studies' => 'ok', 'modules' => 'ok', 'teams' => 'ok', $block => 'unavailable'];
    $this->mock(AcademicContextServiceInterface::class)->shouldReceive('forUser')->andReturn(new AcademicContextDto(
        studyTypes: [new AcademicItemDto('E', 'E', 'E')],
        studies: [new StudyDto('S', 'S', 'S', 'E')],
        modules: [],
        teams: [],
        status: $status,
    ));

    $this->postJson('/api/v1/panel-alerts', ($this->payload)(['notify_all' => false, ...$audience]))->assertServiceUnavailable();

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, 'academic context unavailable') && $context === ['block' => $block],
    );
    expect(PanelAlert::count())->toBe(0);
})->with([
    'equipos' => [['audience_kind' => 'team', 'audience_team_id' => 'T1'], 'teams'],
    'tipos de estudio' => [['audience_kind' => 'academic', 'academic_level' => 'study_type', 'audience_study_type_id' => 'E'], 'study_types'],
    'estudios' => [['audience_kind' => 'academic', 'academic_level' => 'study', 'audience_study_type_id' => 'E', 'audience_study_id' => 'S'], 'studies'],
    'módulos' => [['audience_kind' => 'academic', 'academic_level' => 'module', 'audience_study_type_id' => 'E', 'audience_study_id' => 'S', 'audience_module_id' => 'M'], 'modules'],
]);

// ─── Widget ───────────────────────────────────────────────────────────────────

it('el widget muestra solo las alertas vigentes de mi audiencia', function () {
    DB::table('user_study_types')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->userId, 'study_type_id' => 'E']);
    DB::table('user_studies')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->userId, 'study_id' => 'S']);
    DB::table('user_course_modules')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->userId, 'module_id' => 'M']);
    $academic = fn (string $level, string $type, ?string $study = null, ?string $module = null) => AlertAudienceDto::fromArray([
        'notify_all' => false, 'audience_kind' => 'academic', 'academic_level' => $level,
        'audience_study_type_id' => $type, 'audience_study_id' => $study, 'audience_module_id' => $module,
    ]);

    $this->createAlert(['text' => 'todos']);
    $this->createAlert(['text' => 'mi equipo', 'audience' => $this->teamAudience('T1')]);
    $this->createAlert(['text' => 'mi tipo', 'audience' => $academic('study_type', 'E')]);
    $this->createAlert(['text' => 'mi estudio', 'audience' => $academic('study', 'E', 'S')]);
    $this->createAlert(['text' => 'mi módulo', 'audience' => $academic('module', 'E', 'S', 'M')]);
    $this->createAlert(['text' => 'otro equipo', 'audience' => $this->teamAudience('T2')]);
    $this->createAlert(['text' => 'otro estudio de mi tipo', 'audience' => $academic('study', 'E', 'S2')]);
    $this->createAlert(['text' => 'otro módulo de mi estudio', 'audience' => $academic('module', 'E', 'S', 'M2')]);
    $this->createAlert(['text' => 'caducada', 'visible_until' => now()->subMinute()]);
    $this->createAlert(['text' => 'futura', 'visible_from' => now()->addHour()]);
    $seen = fn (): array => array_column($this->getJson('/api/v1/panel-alerts/active')->assertOk()->json('data.alerts'), 'text');

    expect($seen())->toEqualCanonicalizing(['todos', 'mi equipo', 'mi tipo', 'mi estudio', 'mi módulo']);

    $this->userId = $this->outsider;
    expect($seen())->toBe(['todos']);
});

it('a un usuario inactivo el widget solo le muestra las alertas para todos', function () {
    DB::table('users')->where('id', $this->userId)->update(['is_active' => false]);
    $this->createAlert(['text' => 'todos']);
    $this->createAlert(['text' => 'mi equipo', 'audience' => $this->teamAudience('T1')]);

    $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertJsonCount(1, 'data.alerts');
});

it('el widget encuentra mi alerta detrás de sesenta ajenas, sin una consulta por alerta', function () {
    $this->createAlert(['visible_from' => now()->subDays(2), 'text' => 'mía']);
    foreach (range(1, 60) as $_) {
        $this->createAlert(['audience' => $this->teamAudience('T9')]);
    }

    DB::enableQueryLog();
    $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertJsonCount(1, 'data.alerts')->assertJsonPath('data.alerts.0.text', 'mía');

    expect(count(DB::getQueryLog()))->toBeLessThan(10);
});

it('el widget no consulta los grupos si todas las alertas son para todos', function () {
    $this->createAlert();

    DB::enableQueryLog();
    $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertJsonCount(1, 'data.alerts');

    expect(collect(DB::getQueryLog())->pluck('query')->implode("\n"))->not->toContain('team_members')->not->toContain('user_stud');
});

it('el widget devuelve como mucho 20 alertas', function () {
    foreach (range(1, 21) as $_) {
        $this->createAlert();
    }

    $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertJsonCount(20, 'data.alerts');
});

it('el widget recibe lo que enseña y ningún dato de gestión', function () {
    $this->createAlert(['text' => 'mi equipo', 'audience' => $this->teamAudience('T1'), 'schedule_cron' => '0 7 * * *', 'duration_minutes' => 30]);

    $alert = $this->getJson('/api/v1/panel-alerts/active')->assertOk()->assertDontSee('"T1"', false)->assertDontSee($this->userId)->json('data.alerts.0');

    expect(array_keys($alert))->toBe([
        'id', 'text', 'default_locale', 'translations', 'severity', 'action_label', 'action_url', 'visible_from', 'visible_until',
    ]);
});
