<?php

use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->withoutMiddleware([
        \Maya\Auth\Middleware\JwtMiddleware::class,
        \Maya\Auth\Middleware\RequirePermissionMiddleware::class,
    ]);

    $this->userId = (string) Str::uuid();
    User::forceCreate(['id' => $this->userId, 'email' => 'rule-test@maya.localhost', 'name' => 'Rule Test', 'is_active' => true]);

    // Grant the panel-alert admin permissions so the FormRequest
    // defense-in-depth check (AuthorizesByPermission) passes.
    DB::table('user_resolved_permissions')->insert([
        ['user_id' => $this->userId, 'permission_slug' => 'dashboard.panel_alerts.create'],
        ['user_id' => $this->userId, 'permission_slug' => 'dashboard.panel_alerts.update'],
    ]);

    $userId = $this->userId;
    $this->app['events']->listen(RouteMatched::class, function ($event) use ($userId) {
        $event->request->attributes->set('jwt_user', ['id' => $userId, 'sub' => $userId]);
    });

    // A scheduled definition the rule can reference.
    NotificationDefinition::factory()->scheduled()->create([
        'key' => 'dms.pending_validations_threshold',
        'source_app' => 'maya-dms',
        'default_severity' => 'medium',
        'enabled' => true,
    ]);
});

it('creates a rule referencing a scheduled definition', function () {
    $response = $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold',
        'name' => 'Pendientes > 20',
        'params' => ['threshold' => 20],
        'schedule_cron' => '0 7 * * *',
        'notify_all' => true,
    ]);

    $response->assertStatus(201);
    expect($response->json('data.source_app'))->toBe('maya-dms'); // auto-filled from definition
    expect($response->json('data.params.threshold'))->toBe(20);
    expect(NotificationRule::count())->toBe(1);
});

it('responds with the stored default when enabled is not sent', function () {
    $response = $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold',
        'name' => 'Sin enabled',
        'schedule_cron' => '0 7 * * *',
        'notify_all' => true,
    ])->assertStatus(201);

    expect($response->json('data.enabled'))->toBeTrue()
        ->and(NotificationRule::sole()->enabled)->toBeTrue();
});

it('rechaza enabled y params nulos al crear y al editar', function (string $field) {
    $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold',
        'name' => 'Campo nulo',
        'schedule_cron' => '0 7 * * *',
        'notify_all' => true,
        $field => null,
    ])->assertUnprocessable()->assertJsonValidationErrorFor($field);

    $rule = NotificationRule::factory()->create(['enabled' => true, 'params' => ['threshold' => 20]]);
    $this->putJson("/api/v1/notification-rules/{$rule->id}", [$field => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrorFor($field);
    expect($rule->fresh()->enabled)->toBeTrue()
        ->and($rule->fresh()->params)->toBe(['threshold' => 20]);
})->with(['enabled', 'params']);

it('rejects a rule whose evaluator_key is not a scheduled definition', function () {
    NotificationDefinition::factory()->create(['key' => 'document.published', 'category' => 'event']);

    $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'document.published',
        'name' => 'bad',
        'schedule_cron' => '0 7 * * *',
        'notify_all' => true,
    ])->assertStatus(422);

    $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'does.not.exist',
        'name' => 'bad',
        'schedule_cron' => '0 7 * * *',
        'notify_all' => true,
    ])->assertStatus(422);
});

it('lists, shows, updates and deletes rules', function () {
    $rule = NotificationRule::factory()->create(['name' => 'Original']);

    $this->getJson('/api/v1/notification-rules')->assertOk()->assertJsonPath('data.0.id', $rule->id);
    $this->getJson("/api/v1/notification-rules/{$rule->id}")->assertOk()->assertJsonPath('data.name', 'Original');

    $this->putJson("/api/v1/notification-rules/{$rule->id}", ['name' => 'Editada', 'params' => ['threshold' => 50]])
        ->assertOk()->assertJsonPath('data.name', 'Editada')->assertJsonPath('data.params.threshold', 50);

    $this->deleteJson("/api/v1/notification-rules/{$rule->id}")->assertNoContent();
    expect(NotificationRule::find($rule->id))->toBeNull();
});

it('persists audience as a value object', function () {
    // Bypass the creator-owns-audience check (covered elsewhere); we test persistence.
    $validator = Mockery::mock(\App\Services\Contracts\AlertAudienceValidatorInterface::class);
    $validator->shouldReceive('assertCreatorOwnsAudience')->andReturnNull();
    $this->app->instance(\App\Services\Contracts\AlertAudienceValidatorInterface::class, $validator);

    $response = $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold',
        'name' => 'Equipo dir',
        'schedule_cron' => '0 7 * * *',
        'notify_all' => false,
        'audience_kind' => 'team',
        'audience_team_id' => 'team-9',
    ]);

    $response->assertStatus(201);
    expect($response->json('data.notify_all'))->toBeFalse();
    expect($response->json('data.audience_team_id'))->toBe('team-9');
});

it('exposes only enabled rules of enabled definitions through the v_notification_rules view', function () {
    NotificationRule::factory()->create(['evaluator_key' => 'dms.pending_validations_threshold', 'severity' => null, 'enabled' => true]);
    NotificationRule::factory()->disabled()->create(['evaluator_key' => 'dms.pending_validations_threshold']);

    $rows = DB::select('SELECT evaluator_key, severity FROM v_notification_rules');
    expect($rows)->toHaveCount(1);
    expect($rows[0]->severity)->toBe('medium'); // coalesced from definition default

    // Disabling the definition hides all its rules from the contract view.
    NotificationDefinition::where('key', 'dms.pending_validations_threshold')->update(['enabled' => false]);
    expect(DB::select('SELECT 1 FROM v_notification_rules'))->toHaveCount(0);
});

it('rechaza una condición sin un valor que sirva a su operador', function (array $condition) {
    $conditions = ['logic' => 'AND', 'items' => [['table' => 'documents', 'field' => 'status', ...$condition]]];
    $rule = NotificationRule::factory()->create();

    foreach ([['POST', '/api/v1/notification-rules'], ['PUT', "/api/v1/notification-rules/{$rule->id}"]] as [$verb, $url]) {
        $this->json($verb, $url, [
            'evaluator_key' => 'dms.pending_validations_threshold', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *', 'conditions' => $conditions,
        ])->assertUnprocessable()->assertJsonValidationErrorFor('conditions.items.0.value');
    }
})->with([
    'eq sin valor' => [['op' => 'eq']],
    'eq con nulo' => [['op' => 'eq', 'value' => null]],
    'eq con vacío' => [['op' => 'eq', 'value' => '']],
    'eq con lista' => [['op' => 'eq', 'value' => ['a']]],
    'in con nulo' => [['op' => 'in', 'value' => null]],
    'in con lista vacía' => [['op' => 'in', 'value' => []]],
    'in con texto' => [['op' => 'in', 'value' => 'draft']],
    'días sin valor' => [['op' => 'within_days']],
    'días negativos' => [['op' => 'older_than_days', 'value' => -1]],
]);

it('admite cada operador con su valor', function (array $condition) {
    $conditions = ['logic' => 'OR', 'items' => [['table' => 'documents', 'field' => 'status', ...$condition]]];

    $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *', 'conditions' => $conditions,
    ])->assertCreated();

    expect(NotificationRule::sole()->conditions)->toEqual($conditions);
})->with([
    [['op' => 'eq', 'value' => 'draft']], [['op' => 'eq', 'value' => false]], [['op' => 'gt', 'value' => 0]],
    [['op' => 'in', 'value' => ['a', 'b']]], [['op' => 'is_null']], [['op' => 'is_null', 'value' => null]], [['op' => 'within_days', 'value' => 0]],
]);
