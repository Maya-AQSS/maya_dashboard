<?php

declare(strict_types=1);

use App\Models\PanelAlert;
use App\Models\User;
use App\Models\UserDashboardLayout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Maya\Messaging\Publishers\AuditPublisher;

uses(RefreshDatabase::class);

/*
| Los dos lados del diff salen de la base de datos: si uno llevara el valor con cast (un array o
| un Carbon) y el otro sin él, la auditoría mostraría como cambio lo que solo es otro formato.
*/
it('publica los dos valores del diff en el mismo formato', function (string $model, string $key, Closure $make) {
    /** @var Model $record */
    $record = $make();
    $before = DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->value($key);

    $published = [];
    $this->partialMock(AuditPublisher::class, function ($mock) use (&$published) {
        $mock->shouldReceive('publish')->andReturnUsing(function (...$args) use (&$published) {
            // Mockery entrega los argumentos con nombre por posición.
            $published[] = ['action' => $args[3], 'previousValue' => $args[6], 'newValue' => $args[7]];
        });
    });

    $record->fresh()->update([$key => $model === PanelAlert::class ? now()->addDays(9) : ['widgets' => ['b']]]);

    $diff = collect($published)->firstWhere('action', 'updated');
    expect($diff['previousValue'][$key])->toBeString()->toBe($before)
        ->and($diff['newValue'][$key])->toBeString()->not->toBe($before);
})->with([
    'columna JSON' => [UserDashboardLayout::class, 'layout', fn () => UserDashboardLayout::forceCreate([
        'user_id' => User::factory()->create()->id, 'layout' => ['widgets' => ['a']],
    ])],
    'columna de fecha' => [PanelAlert::class, 'visible_until', fn () => PanelAlert::factory()->create([
        'visible_from' => now(), 'visible_until' => now()->addDay(),
    ])],
]);
