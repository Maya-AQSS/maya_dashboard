<?php

declare(strict_types=1);

use App\Broadcasting\CloseLongLivedConnections;
use Laravel\Reverb\Protocols\Pusher\EventDispatcher;
use Tests\Concerns\TalksToReverb;

uses(TalksToReverb::class);

beforeEach(fn () => $this->startReverb());

it('no reparte mensajes de quien escucha el canal común', function () {
    $sender = $this->connectToReverb('private-notifications.dashboard');
    $listener = $this->connectToReverb('private-notifications.dashboard');
    expect(array_column($listener->received, 'event'))->toBe(['pusher:connection_established', 'pusher_internal:subscription_succeeded']);

    $this->sendToReverb($sender, 'client-aviso', ['title' => 'Falso'], 'private-notifications.dashboard');

    expect($listener->received)->toHaveCount(2)
        ->and(end($sender->received)['event'])->toBe('pusher:error');
});

it('limita los mensajes de cada conexión', function () {
    $noisy = $this->connectToReverb('private-notifications.dashboard');
    $quiet = $this->connectToReverb('private-notifications.dashboard');

    foreach (range(1, 60) as $_) {
        $this->sendToReverb($noisy, 'pusher:ping');
    }
    $this->sendToReverb($quiet, 'pusher:ping');

    expect(array_count_values(array_column($noisy->received, 'event')))->toMatchArray(['pusher:pong' => 59, 'pusher:error' => 1])
        ->and(end($quiet->received)['event'])->toBe('pusher:pong');
});

it('cierra una conexión cuando pasa de su duración máxima, y deja las demás', function () {
    $close = $this->app->make(CloseLongLivedConnections::class);
    $old = $this->connectToReverb('private-notifications.persona-a');
    $close();

    $this->travel(899)->seconds();
    $recent = $this->connectToReverb('private-notifications.persona-a');
    $close();
    expect($old->open)->toBeTrue();

    $this->travel(1)->seconds();
    $close();

    expect($old->open)->toBeFalse()
        ->and($recent->open)->toBeTrue();
    EventDispatcher::dispatch($recent->app(), ['event' => 'notification.created', 'channel' => 'private-notifications.persona-a', 'data' => []]);
    expect(array_column($old->received, 'event'))->not->toContain('notification.created')
        ->and(array_column($recent->received, 'event'))->toContain('notification.created');
});
