<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;
use Maya\Auth\Middleware\JwtMiddleware;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->withoutMiddleware(JwtMiddleware::class);
    $this->user = User::factory()->create();
    $this->actingAs($this->user);

    DB::table('user_resolved_permissions')->insert([
        'user_id' => $this->user->id,
        'permission_slug' => 'profile.update',
    ]);

    $userId = $this->user->id;
    $this->app['events']->listen(RouteMatched::class, function ($event) use ($userId) {
        $event->request->attributes->set('jwt_user', [
            'id' => $userId,
            'sub' => $userId,
        ]);
    });
});

it('guarda un campo sin borrar los que no se envían', function () {
    $this->patchJson('/api/v1/me/employee', [
        'personal_email' => 'juan@casa.example',
        'car_registration_number_1' => '1234ABC',
    ])->assertOk();

    $this->patchJson('/api/v1/me/employee', ['personal_email' => 'otro@casa.example'])
        ->assertOk()
        ->assertExactJson(['data' => ['personal_email' => 'otro@casa.example']]);

    $this->assertDatabaseHas('employee_profile_overrides', [
        'user_id' => $this->user->id,
        'personal_email' => 'otro@casa.example',
        'car_registration_number_1' => '1234ABC',
    ]);
});

it('vacía el campo que se envía en blanco', function () {
    $this->patchJson('/api/v1/me/employee', ['iban' => 'ES9121000418450200051332'])->assertOk();
    $this->patchJson('/api/v1/me/employee', ['iban' => ''])
        ->assertOk()
        ->assertExactJson(['data' => ['iban' => null]]);

    // Vacío, no nulo: nulo sería «sin cambios propios» y volvería el de Odoo.
    $this->assertDatabaseHas('employee_profile_overrides', [
        'user_id' => $this->user->id,
        'iban' => '',
    ]);
});
