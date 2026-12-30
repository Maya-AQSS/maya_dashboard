<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['auth.jwks_url' => 'https://keycloak.test/certs', 'auth.jwt_issuer' => 'https://keycloak.test', 'auth.jwt_audience' => 'maya-dashboard']);
});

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

it('no está listo si falta una variable de JWT: nadie podría entrar', function (string $key) {
    Redis::shouldReceive('connection->ping')->andReturn(true);
    config([$key => '']);

    $this->getJson('/api/v1/health/ready')
        ->assertStatus(503)
        ->assertJsonPath('checks.jwt.status', 'error')
        ->assertJsonPath('checks.database.status', 'ok');
})->with(['auth.jwks_url', 'auth.jwt_issuer', 'auth.jwt_audience']);
