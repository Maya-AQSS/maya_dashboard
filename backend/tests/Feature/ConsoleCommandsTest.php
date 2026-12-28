<?php

declare(strict_types=1);

use App\Models\Notification;
use App\Models\NotificationDefinition;
use App\Services\Contracts\NotificationIngestionServiceInterface;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maya\Messaging\Support\AmqpConsumer;
use PhpAmqpLib\Message\AMQPMessage;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

beforeEach(fn () => $this->signIn());

/*
| El nombre de cada comando y sus opciones los usan docker-compose, Helm y el planificador.
*/
it('el consumidor lee su cola y pasa el message_id a la ingesta', function (array $arguments, string $queue) {
    $handler = null;
    $read = null;
    $this->mock(AmqpConsumer::class)->shouldReceive('consume')->once()->andReturnUsing(function (string $name, Closure $callback) use (&$read, &$handler): void {
        [$read, $handler] = [$name, $callback];
    });
    $ingestion = $this->mock(NotificationIngestionServiceInterface::class);

    $this->artisan('notifications:consume', $arguments)->assertSuccessful();
    expect($read)->toBe($queue);

    $ingestion->shouldReceive('ingest')->once()->with(['a' => 1], 'id-1')->andReturn(true);
    $handler(['a' => 1], new AMQPMessage('{}', ['message_id' => 'id-1']));

    // Sin message_id decide la ingesta, que lo descarta y lo registra.
    $ingestion->shouldReceive('ingest')->once()->with(['b' => 1], '')->andReturn(false);
    $handler(['b' => 1], new AMQPMessage('{}'));
})->with([
    'la suya' => [[], 'notifications.ingest'],
    'la que se le diga' => [['--queue' => 'otra'], 'otra'],
]);

it('el consumidor reintenta solo los fallos de la base de datos', function () {
    $handler = null;
    $this->mock(AmqpConsumer::class)->shouldReceive('consume')->andReturnUsing(function (string $name, Closure $callback) use (&$handler): void {
        $handler = $callback;
    });
    $ingestion = $this->mock(NotificationIngestionServiceInterface::class);
    $this->artisan('notifications:consume')->assertSuccessful();
    $message = new AMQPMessage('{}', ['message_id' => 'id-1']);

    $ingestion->shouldReceive('ingest')->once()->andThrow(new RuntimeException('raro'));
    $handler([], $message); // se confirma y se descarta

    $ingestion->shouldReceive('ingest')->once()->andThrow(new QueryException('pgsql', 'select 1', [], new Exception('caída')));
    expect(fn () => $handler([], $message))->toThrow(QueryException::class);
});

it('el comando de muestras envía al destinatario indicado', function () {
    NotificationDefinition::factory()->create(['key' => 'document.published']);
    NotificationDefinition::factory()->scheduled()->create(['key' => 'logs.error_spike']);

    $this->artisan('notifications:fire-samples', ['--recipient' => $this->userId])->assertSuccessful();
    expect(Notification::pluck('recipient_id')->all())->toBe([$this->userId, $this->userId]);

    $this->artisan('notifications:fire-samples', ['--recipient' => $this->userId, '--only' => 'document.published'])->assertSuccessful();
    expect(Notification::where('type', 'document.published')->count())->toBe(2);
});

it('el comando de muestras se niega en producción', function () {
    $this->app->detectEnvironment(fn () => 'production');

    try {
        $this->artisan('notifications:fire-samples', ['--recipient' => $this->userId])->assertFailed();
    } finally {
        $this->app->detectEnvironment(fn () => 'testing');
    }

    $this->assertDatabaseCount('notifications', 0);
});
