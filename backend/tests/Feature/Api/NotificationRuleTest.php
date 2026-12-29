<?php

declare(strict_types=1);

use App\Models\NotificationDefinition;
use App\Models\NotificationRule;
use App\Models\User;
use App\Services\Contracts\AlertAudienceValidatorInterface;
use App\Support\NotificationConditionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maya\Auth\Middleware\JwtMiddleware;
use Maya\Auth\Middleware\RequirePermissionMiddleware;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->withoutMiddleware([
        JwtMiddleware::class,
        RequirePermissionMiddleware::class,
    ]);

    $this->userId = (string) Str::uuid();
    User::forceCreate(['id' => $this->userId, 'email' => 'rule-test@maya.localhost', 'name' => 'Rule Test', 'is_active' => true]);

    // Grant the rule admin permissions so the FormRequest
    // defense-in-depth check (AuthorizesByPermission) passes.
    DB::table('user_resolved_permissions')->insert([
        ['user_id' => $this->userId, 'permission_slug' => 'dashboard.panel_alert_rules.create'],
        ['user_id' => $this->userId, 'permission_slug' => 'dashboard.panel_alert_rules.update'],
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
    $validator = Mockery::mock(AlertAudienceValidatorInterface::class);
    $validator->shouldReceive('assertCreatorOwnsAudience')->andReturnNull();
    $this->app->instance(AlertAudienceValidatorInterface::class, $validator);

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
    $conditions = ['logic' => 'AND', 'items' => [['table' => 'document_reviews', 'field' => 'status', ...$condition]]];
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
    $conditions = ['logic' => 'OR', 'items' => [['table' => 'document_reviews', 'field' => 'status', ...$condition]]];

    $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *', 'conditions' => $conditions,
    ])->assertCreated();

    expect(NotificationRule::sole()->conditions)->toEqual($conditions);
})->with([
    [['op' => 'eq', 'value' => 'draft']], [['op' => 'eq', 'value' => false]], [['op' => 'gt', 'value' => 0]],
    [['op' => 'in', 'value' => ['a', 'b']]], [['op' => 'is_null']], [['op' => 'is_null', 'value' => null]], [['op' => 'within_days', 'value' => 0]],
]);

/** @param array<string, mixed> $body */
function assertRuleRejected(array $body, string $error): void
{
    $rule = NotificationRule::factory()->create();
    $base = ['evaluator_key' => 'dms.pending_validations_threshold', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *'];

    test()->postJson('/api/v1/notification-rules', [...$base, ...$body])->assertUnprocessable()->assertJsonValidationErrorFor($error);
    test()->putJson("/api/v1/notification-rules/{$rule->id}", $body)->assertUnprocessable()->assertJsonValidationErrorFor($error);
    expect(NotificationRule::count())->toBe(1)->and($rule->fresh()->conditions)->toBeNull();
}

it('solo admite condiciones sobre los campos previstos', function (array $items, string $error) {
    assertRuleRejected(['conditions' => ['logic' => 'AND', 'items' => $items]], $error);
})->with(function () {
    $item = fn (mixed $table, mixed $field) => ['table' => $table, 'field' => $field, 'op' => 'is_not_null'];

    return [
        'contenido de un bloque' => [[$item('document_blocks', 'content')], 'conditions.items.0.field'],
        'texto de un comentario' => [[$item('comments', 'body')], 'conditions.items.0.field'],
        'segunda condición' => [[$item('document_blocks', 'is_filled'), $item('document_blocks', 'content')], 'conditions.items.1.field'],
        'campo de otra tabla' => [[$item('documents', 'reviewer_id')], 'conditions.items.0.field'],
        'tabla no prevista' => [[$item('users', 'id')], 'conditions.items.0.table'],
        'tabla que no es un texto' => [[$item(['documents'], 'created_at')], 'conditions.items.0.table'],
    ];
});

it('solo admite avisar a una columna con personas, y un máximo de filas', function (array $params, string $error) {
    assertRuleRejected([
        'params' => $params,
        'conditions' => ['logic' => 'AND', 'items' => [['table' => 'document_blocks', 'field' => 'is_filled', 'op' => 'eq', 'value' => true]]],
    ], $error);
})->with([
    'columna con contenido' => [['recipient_column' => 'content'], 'params.recipient_column'],
    'columna de otra tabla' => [['recipient_column' => 'reviewer_id'], 'params.recipient_column'],
    'columna que no es un texto' => [['recipient_column' => ['locked_by']], 'params.recipient_column'],
    'demasiadas filas' => [['max_rows' => 1001], 'params.max_rows'],
    'ninguna fila' => [['max_rows' => 0], 'params.max_rows'],
    'filas que no son un número' => [['max_rows' => '10'], 'params.max_rows'],
]);

it('guarda los parámetros admitidos sin perder los demás', function () {
    $conditions = ['logic' => 'AND', 'items' => [['table' => 'document_blocks', 'field' => 'is_filled', 'op' => 'eq', 'value' => true]]];

    $id = $this->postJson('/api/v1/notification-rules', [
        'evaluator_key' => 'dms.pending_validations_threshold', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *',
        'params' => ['recipient_column' => 'locked_by', 'max_rows' => 1000, 'threshold' => 3], 'conditions' => $conditions,
    ])->assertCreated()->json('data.id');

    expect(NotificationRule::sole()->params)->toEqual(['recipient_column' => 'locked_by', 'max_rows' => 1000, 'threshold' => 3]);

    // Al editar solo una parte, se compara con la que está guardada.
    $this->putJson("/api/v1/notification-rules/{$id}", ['params' => ['recipient_column' => 'last_edited_by']])->assertOk();
    $this->putJson("/api/v1/notification-rules/{$id}", ['params' => ['recipient_column' => 'reviewer_id']])
        ->assertUnprocessable()->assertJsonValidationErrorFor('params.recipient_column');
    $this->putJson("/api/v1/notification-rules/{$id}", ['conditions' => ['logic' => 'AND', 'items' => [['table' => 'comments', 'field' => 'author_id', 'op' => 'is_not_null']]]])
        ->assertUnprocessable()->assertJsonValidationErrorFor('params.recipient_column');
});

it('admite todos los campos que ofrece el formulario', function () {
    $catalog = base_path('../frontend/src/features/panel-alerts/data/conditionFieldCatalog.ts');
    if (! is_file($catalog)) {
        $this->markTestSkipped('Solo está el backend, sin el formulario.');
    }

    preg_match_all("/^ {4}key: '(\w+)'|^ {6}\{ key: '(\w+)'/m", file_get_contents($catalog), $matches, PREG_SET_ORDER);
    $offered = [];
    foreach ($matches as $match) {
        isset($match[2]) ? $offered[$table][] = $match[2] : $table = $match[1];
    }

    expect($offered)->toEqual(array_map(fn (array $table) => $table['fields'], NotificationConditionCatalog::TABLES));
});

it('rechaza parámetros que el evaluador no podría usar', function (array $params, string $error) {
    $rule = NotificationRule::factory()->create([
        'evaluator_key' => 'logs.error_spike', 'params' => ['window_seconds' => 60, 'threshold' => 10], 'conditions' => null,
    ]);

    $this->putJson("/api/v1/notification-rules/{$rule->id}", ['params' => $params])
        ->assertStatus(422)->assertJsonValidationErrorFor($error);
    expect($rule->fresh()->params)->toEqual(['window_seconds' => 60, 'threshold' => 10]);

    $this->putJson("/api/v1/notification-rules/{$rule->id}", ['params' => ['window_seconds' => 120, 'threshold' => 5]])->assertOk();
})->with([
    'ventana en letra' => [['window_seconds' => 'cinco', 'threshold' => 10], 'params.window_seconds'],
    'umbral cero' => [['window_seconds' => 60, 'threshold' => 0], 'params.threshold'],
    'parámetro desconocido' => [['window_seconds' => 60, 'treshold' => 10], 'params.treshold'],
]);
