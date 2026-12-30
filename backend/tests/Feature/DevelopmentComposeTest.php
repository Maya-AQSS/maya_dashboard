<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
| El planificador de desarrollo esperaba una migración por su nombre; se borró y dejó de arrancar.
*/
it('el planificador de desarrollo espera a que no haya migraciones pendientes', function () {
    $compose = base_path('../docker-compose.yml');
    if (! is_file($compose)) {
        $this->markTestSkipped('Solo está el backend, sin el docker-compose.yml de la raíz.');
    }

    expect(file_get_contents($compose))->toContain('until php artisan migrate:status --pending=1 ');
    $this->artisan('migrate:status', ['--pending' => 1])->assertExitCode(0);

    DB::table('migrations')->where('migration', 'like', '%create_panel_alerts_tables')->delete();
    $this->artisan('migrate:status', ['--pending' => 1])->assertExitCode(1);
});

it('el consumidor de desarrollo espera una migración que existe', function () {
    $compose = base_path('../docker-compose.yml');
    if (! is_file($compose)) {
        $this->markTestSkipped('Solo está el backend, sin el docker-compose.yml de la raíz.');
    }

    preg_match('/WORKER_WAIT_MIGRATION: (\w+)/', file_get_contents($compose), $match);

    expect(glob(database_path("migrations/*_{$match[1]}.php")))->toHaveCount(1);
});
