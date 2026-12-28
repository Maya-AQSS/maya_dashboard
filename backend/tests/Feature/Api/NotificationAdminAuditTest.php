<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Models\NotificationDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(fn () => $this->signIn(
    'dashboard.panel_alerts.update', 'dashboard.panel_alert_rules.create', 'dashboard.panel_alert_rules.update', 'dashboard.panel_alert_rules.delete', 'dashboard.notifications.update',
));

it('audita quién desactiva un tipo de aviso', function () {
    $definition = NotificationDefinition::factory()->create(['enabled' => true]);
    $this->audits = [];

    $this->putJson("/api/v1/notification-definitions/{$definition->id}", ['enabled' => false])->assertOk();

    expect($this->audits)->toHaveCount(1)
        ->and($this->audits[0])->toMatchArray(['entityType' => 'notification_definition', 'entityId' => (string) $definition->id, 'action' => 'updated', 'userId' => $this->userId])
        ->and($this->audits[0]['previousValue']['enabled'])->toBeTrue()
        ->and($this->audits[0]['newValue']['enabled'])->toBeFalse();
});

it('audita el alta, el cambio y el borrado de una regla', function () {
    NotificationDefinition::factory()->scheduled()->create(['key' => 'x.scheduled']);
    $this->audits = [];

    $id = $this->postJson('/api/v1/notification-rules', ['evaluator_key' => 'x.scheduled', 'name' => 'Regla', 'schedule_cron' => '0 7 * * *', 'params' => ['threshold' => 5]])
        ->assertCreated()
        ->json('data.id');
    $this->putJson("/api/v1/notification-rules/{$id}", ['params' => ['threshold' => 9]])->assertOk();
    $this->deleteJson("/api/v1/notification-rules/{$id}")->assertNoContent();

    expect(array_column($this->audits, 'action'))->toBe(['created', 'updated', 'deleted'])
        ->and(array_unique(array_column($this->audits, 'entityType')))->toBe(['notification_rule'])
        ->and($this->audits[1]['previousValue']['params'])->toBe(['threshold' => 5])
        ->and($this->audits[1]['newValue']['params'])->toBe(['threshold' => 9]);
});

it('audita una sola vez que se marcan todas como leídas', function () {
    Notification::factory()->count(3)->create(['recipient_id' => $this->userId, 'read_at' => null]);
    $this->audits = [];

    $this->postJson('/api/v1/notifications/mark-all-read')->assertOk()->assertJsonPath('data.updated', 3);
    $this->postJson('/api/v1/notifications/mark-all-read')->assertOk()->assertJsonPath('data.updated', 0);

    expect($this->audits)->toHaveCount(1)
        ->and($this->audits[0])->toMatchArray(['entityType' => 'notification', 'action' => 'mark_all_read', 'userId' => $this->userId, 'newValue' => ['updated' => 3]]);
});
