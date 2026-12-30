<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/*
| Tareas programadas (routes/console.php): panel-alerts:materialize y queue:work.
*/
function scheduledTask(string $command): Event
{
    return collect(app(Schedule::class)->events())->sole(fn (Event $e): bool => str_contains((string) $e->command, $command));
}

it('se lanza cada minuto, sin solaparse y sin dejar el cerrojo un día entero', function (string $command) {
    $task = scheduledTask($command);

    expect($task->expression)->toBe('* * * * *')
        ->and($task->withoutOverlapping)->toBeTrue()
        ->and($task->expiresAt)->toBeLessThanOrEqual(10)
        // En segundo plano, Laravel no suelta el cerrojo al recibir la señal de parada.
        ->and($task->runInBackground)->toBeFalse();
})->with(['panel-alerts:materialize', 'queue:work --stop-when-empty']);

it('si falla, su salida llega al log', function (string $command) {
    Log::spy();
    $task = scheduledTask($command);
    file_put_contents($task->output, "SQLSTATE[08006] conexión rechazada\n");

    $task->finish($this->app, 1);

    Log::shouldHaveReceived('error')->once()->withArgs(
        fn (string $message, array $context): bool => str_contains($message, strtok($command, ' ')) && $context['output'] === 'SQLSTATE[08006] conexión rechazada',
    );
    unlink($task->output);
})->with(['panel-alerts:materialize', 'queue:work --stop-when-empty']);

it('si acaba bien, no registra nada', function () {
    Log::spy();

    scheduledTask('panel-alerts:materialize')->finish($this->app, 0);

    Log::shouldNotHaveReceived('error');
});

it('copia al registro del pod lo que imprime, también si acaba bien', function (string $command) {
    $podLog = tempnam(sys_get_temp_dir(), 'pod');
    config(['logging.channels.stderr.handler_with.stream' => $podLog]);
    $task = scheduledTask($command);
    file_put_contents($task->output, "amqp.retry_exhausted\n");

    $task->finish($this->app, 0);

    expect(file_get_contents($podLog))->toBe("amqp.retry_exhausted\n");
    unlink($task->output);
    unlink($podLog);
})->with(['panel-alerts:materialize', 'queue:work --stop-when-empty']);

it('avisa cada día de los trabajos fallidos que quedan por revisar', function () {
    $report = collect(app(Schedule::class)->events())->sole(fn (Event $e): bool => $e->description === 'failed-jobs:report');
    expect($report->expression)->toBe('0 7 * * *');

    Log::spy();
    $report->run($this->app);
    Log::shouldNotHaveReceived('error');

    app('queue.failer')->log('redis', 'default', json_encode(['uuid' => (string) Str::uuid()]), new RuntimeException('sin RabbitMQ'));
    $report->run($this->app);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context === ['count' => 1]);
});
