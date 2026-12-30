<?php

declare(strict_types=1);

use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maya\Messaging\Publishers\NotificationPublisher;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(function () {
    $this->signIn();
    $this->notify = fn (int $alertId) => app(PanelAlertNotificationServiceInterface::class)->notifyAfterCommit($alertId, 'notified');
});

it('notifies every active user and audits how many it tried', function () {
    $other = $this->createUser();
    $this->createUser(active: false);
    $alert = $this->createAlert(['severity' => 'high']);

    ($this->notify)($alert->id);

    expect(array_column($this->sentNotifications, 'recipientId'))->toEqualCanonicalizing([$this->userId, $other])
        ->and($this->audits)->toHaveCount(1)
        ->and($this->audits[0]['action'])->toBe('notified')
        ->and($this->audits[0]['entityId'])->toBe((string) $alert->id)
        ->and($this->audits[0]['newValue'])->toBe([
            'type' => 'panel_alert.manual', 'attempted_count' => 2, 'severity' => 'high', 'source' => 'manual',
        ]);
});

it('uses panel_alert.scheduled type for scheduled-sourced alerts', function () {
    $alert = $this->createAlert(['source' => 'scheduled', 'severity' => 'medium']);

    ($this->notify)($alert->id);

    expect($this->sentNotifications)->toHaveCount(1)
        ->and($this->sentNotifications[0])->toMatchArray([
            'type' => 'panel_alert.scheduled', 'recipientId' => $this->userId, 'isCritical' => false, 'scope' => 'user',
        ]);
});

it('publishes structured log to maya.logs when notification publish fails for a user and goes on with the rest', function () {
    $this->createUser();
    $alert = $this->createAlert();
    $publisher = Mockery::mock(NotificationPublisher::class);
    $publisher->shouldReceive('send')->twice()->andThrow(new RuntimeException('AMQP unavailable'));
    $this->app->instance(NotificationPublisher::class, $publisher);

    ($this->notify)($alert->id);

    expect($this->publishedLogs)->toHaveCount(2)
        ->and($this->publishedLogs[0])->toMatchArray([
            'severity' => 'medium', 'message' => 'AMQP unavailable', 'errorCode' => 'LAR-DASH-001', 'app' => 'maya-dashboard',
        ])
        ->and($this->publishedLogs[0]['metadata'])->toMatchArray(['type' => 'panel_alert.manual', 'panel_alert_id' => $alert->id])
        ->and(array_column(array_column($this->publishedLogs, 'metadata'), 'recipient_keycloak_id'))->toContain($this->userId);
});

it('no avisa hasta que se confirma la transacción, ni si se deshace', function () {
    $alert = $this->createAlert();

    DB::transaction(function () use ($alert): void {
        ($this->notify)($alert->id);
        expect($this->sentNotifications)->toBe([]);
    });
    expect($this->sentNotifications)->toHaveCount(1);

    rescue(fn () => DB::transaction(function () use ($alert): void {
        ($this->notify)($alert->id);
        throw new RuntimeException('se deshace');
    }), report: false);
    expect($this->sentNotifications)->toHaveCount(1);
});
