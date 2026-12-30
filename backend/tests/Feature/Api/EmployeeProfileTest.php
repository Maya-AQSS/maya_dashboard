<?php

declare(strict_types=1);

use App\Repositories\Readers\EmployeeProfileReader;
use Illuminate\Cache\ArrayStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| Datos de empleado: se leen de Odoo (employee_profiles) y los cambios propios se guardan aquí.
*/
const IBAN_VALIDO = 'ES9121000418450200051332';

beforeEach(function () {
    $this->signIn('profile.update');
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    DB::table('employee_profiles')->insert(['user_id' => $this->userId, 'personal_email' => 'casa@maya.test', 'iban' => 'DE89370400440532013000']);
});

// ─── Lectura ──────────────────────────────────────────────────────────────────

it('si no se pueden leer los datos, /me lo dice y queda registrado', function (string $table) {
    Exceptions::fake();
    DB::connection()->beforeExecuting(function (string $sql) use ($table): void {
        if (str_contains($sql, "\"{$table}\"")) {
            throw new RuntimeException('Odoo caído');
        }
    });

    $this->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.id', $this->userId)
        ->assertJsonPath('data.employee_status', 'unavailable')
        ->assertJsonPath('data.employee.personal_email', null);

    Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Odoo caído');
    expect(Cache::has("me_employee:v2:{$this->userId}"))->toBeFalse();
})->with(['Odoo' => 'employee_profiles', 'los cambios propios' => 'employee_profile_overrides']);

it('si falla la caché, los datos se leen igual', function () {
    Exceptions::fake();
    Cache::shouldReceive('get', 'put')->andThrow(new RuntimeException('Redis caído'));

    expect((new EmployeeProfileReader)->read($this->userId)['personal_email'])->toBe('casa@maya.test');

    Exceptions::assertReported(RuntimeException::class);
});

it('quien no tiene ficha de empleado no es un error', function () {
    DB::table('employee_profiles')->delete();

    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.employee_status', 'ok')->assertJsonPath('data.employee.iban', null);
});

it('la copia en caché no lleva el IBAN a la vista', function () {
    $reader = new EmployeeProfileReader;
    $first = $reader->read($this->userId);
    $cached = Cache::get("me_employee:v2:{$this->userId}");

    expect($cached)->toBeString()->not->toContain('DE8937')->not->toContain('casa@');

    DB::table('employee_profiles')->delete();
    expect($reader->read($this->userId))->toBe($first);
});

// ─── Escritura ────────────────────────────────────────────────────────────────

it('rechaza un IBAN que no es válido y no lo guarda', function (string $iban) {
    $this->patchJson('/api/v1/me/employee', ['iban' => $iban])
        ->assertUnprocessable()
        ->assertJsonPath('errors.iban.0', __('validation.iban'));

    $this->assertDatabaseCount('employee_profile_overrides', 0);
})->with([
    'no es un IBAN' => 'no-es-un-iban',
    'dígitos de control mal' => 'ES9221000418450200051332',
    'le falta una cifra' => 'ES912100041845020005133',
    'longitud de otro país' => 'FR9121000418450200051332',
    'país desconocido' => 'XX9121000418450200051332',
]);

it('admite IBAN europeos, también en grupos y en minúsculas', function (string $iban, string $saved) {
    $this->patchJson('/api/v1/me/employee', ['iban' => $iban])->assertOk()->assertJsonPath('data.iban', $saved);

    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.employee.iban', $saved);
})->with([
    'España' => ['es91 2100 0418 4502 0005 1332', IBAN_VALIDO],
    'Reino Unido' => ['GB29NWBK60161331926819', 'GB29NWBK60161331926819'],
    'Francia' => ['FR14 2004 1010 0505 0001 3M02 606', 'FR1420041010050500013M02606'],
    'Malta' => ['MT84MALT011000012345MTLCAST001S', 'MT84MALT011000012345MTLCAST001S'],
]);

it('vaciar un campo lo deja vacío y no recupera el de Odoo', function () {
    $this->patchJson('/api/v1/me/employee', ['iban' => ''])->assertOk()->assertJsonPath('data.iban', null);

    $this->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.employee.iban', null)
        ->assertJsonPath('data.employee.personal_email', 'casa@maya.test');
});

it('audita qué campos cambian, sin sus valores', function () {
    $this->patchJson('/api/v1/me/employee', ['iban' => IBAN_VALIDO, 'personal_email' => 'otra@maya.test'])->assertOk();
    $this->patchJson('/api/v1/me/employee', [])->assertOk();

    expect($this->audits)->toHaveCount(1)
        ->and($this->audits[0])->toMatchArray(['entityType' => 'employee_profile', 'action' => 'updated', 'userId' => $this->userId])
        ->and($this->audits[0]['newValue']['fields'])->toEqualCanonicalizing(['iban', 'personal_email'])
        ->and(json_encode($this->audits))->not->toContain(IBAN_VALIDO)->not->toContain('otra@');
});

it('guardar no falla si lo que falla es borrar la copia de la caché', function () {
    Exceptions::fake();
    Cache::extend('sin-borrado', fn () => Cache::repository(new class extends ArrayStore
    {
        public function forget($key): bool
        {
            throw new RuntimeException('Redis caído');
        }
    }));
    config(['cache.stores.sin-borrado' => ['driver' => 'sin-borrado'], 'cache.default' => 'sin-borrado']);

    $this->patchJson('/api/v1/me/employee', ['personal_email' => 'otra@maya.test'])->assertOk();

    $this->assertDatabaseHas('employee_profile_overrides', ['user_id' => $this->userId, 'personal_email' => 'otra@maya.test']);
    Exceptions::assertReported(RuntimeException::class);
});
