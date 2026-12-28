<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

it('no está listo si Redis no responde', function () {
    Redis::shouldReceive('connection->ping')->andThrow(new RuntimeException('Connection refused'));

    $this->getJson('/api/v1/health/ready')
        ->assertServiceUnavailable()
        ->assertJsonPath('checks.database.status', 'ok')
        ->assertJsonPath('checks.redis.status', 'error');
    $this->getJson('/api/v1/health/live')->assertOk();
});

it('está listo con la base y Redis en marcha', function () {
    Redis::shouldReceive('connection->ping')->andReturn(true);

    $this->getJson('/api/v1/health/ready')->assertOk()->assertJsonPath('status', 'ok');
});
