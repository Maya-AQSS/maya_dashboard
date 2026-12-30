<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Stringable;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Las dos tareas van en primer plano. En segundo plano su salida acaba en /dev/null y el cerrojo de
 * `withoutOverlapping` no se suelta si el pod se para a mitad (dura 24 h si no se le pone plazo).
 * No se estorban: `schedule:work` lanza cada minuto un `schedule:run` nuevo.
 *
 * Lo que imprimen va a un fichero que se reescribe cada minuto. Se pasa al registro del pod también si
 * acaban bien, porque `queue:work` sale con 0 aunque un trabajo agote sus intentos.
 */
$copyToPodLog = static function (Stringable $output): void {
    file_put_contents(config('logging.channels.stderr.handler_with.stream'), (string) $output, FILE_APPEND);
};
$logFailure = static fn (string $task): Closure => static function (Stringable $output) use ($task): void {
    Log::error("Scheduled task failed: {$task}", ['output' => (string) $output->trim()->limit(4000)]);
};

// Re-materialize recurring panel alerts whose cron is due (shifts the
// visibility window and re-notifies recipients).
Schedule::command('panel-alerts:materialize')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->sendOutputTo(sys_get_temp_dir().'/maya-dashboard-panel-alerts-materialize.log')
    ->onSuccess($copyToPodLog)
    ->onFailure($logFailure('panel-alerts:materialize'));

// Cola de Laravel (Redis): solo lleva los reintentos de publicación en RabbitMQ
// (RetryAmqpPublishJob de shared-messaging-laravel). El worker de esta app consume RabbitMQ,
// no esa cola, así que la vacía el scheduler; sin esto los reintentos se quedaban en Redis
// sin procesar (plan de las apps, § 4.4, defecto 9). Los que aún esperan su backoff se
// recogen al minuto siguiente.
Schedule::command('queue:work --stop-when-empty --max-time=50 --memory=96')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->sendOutputTo(sys_get_temp_dir().'/maya-dashboard-queue-work.log')
    ->onSuccess($copyToPodLog)
    ->onFailure($logFailure('queue:work'));

// Lo que agota sus intentos (sobre todo, auditoría que no se pudo publicar) espera en `failed_jobs` a
// que alguien lo repita con `queue:retry`. Se avisa cada día mientras quede algo, y no solo al fallar:
// en ese momento RabbitMQ suele estar caído y el aviso no llegaría a maya.logs.
Schedule::call(static function (): void {
    $failed = app('queue.failer')->count();

    if ($failed > 0) {
        Log::error('Failed jobs waiting for review: php artisan queue:failed', ['count' => $failed]);
    }
})->name('failed-jobs:report')->dailyAt('07:00');
