<?php

use App\Models\User;
use App\DTOs\BookingDto;
use App\Models\Booking;
use App\Repositories\Contracts\BookingRepositoryInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->withoutMiddleware(\Maya\Auth\Middleware\JwtMiddleware::class);
    $this->user = User::factory()->create();

    // D27: las reservas solo se ven con dashboard.bookings (en producción no lo tiene nadie).
    DB::table('user_resolved_permissions')->insert([
        'user_id' => $this->user->id,
        'permission_slug' => 'dashboard.bookings',
    ]);

    $userId = $this->user->id;
    $this->app['events']->listen(RouteMatched::class, function ($event) use ($userId) {
        $event->request->attributes->set('jwt_user', [
            'id' => $userId,
            'sub' => $userId,
        ]);
    });
});

function insertBooking(string $userId, string $startAt, string $endAt, array $overrides = []): void
{
    DB::table('bookings')->insert(array_merge([
        'id' => uniqid('bk_', true),
        'user_id' => $userId,
        'title' => 'Reserva',
        'resource_id' => 'room-1',
        'resource_name' => 'Sala 1',
        'start_at' => $startAt,
        'end_at' => $endAt,
        'all_day' => false,
        'status' => 'confirmed',
    ], $overrides));
}

it('returns empty list when no bookings overlap the range', function () {
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21")
        ->assertOk()
        ->assertJson(['data' => [], 'meta' => ['from' => '2026-05-21', 'to' => '2026-05-21', 'count' => 0]]);
});

it('returns bookings overlapping the requested range', function () {
    insertBooking($this->user->id, '2026-05-21 09:00:00', '2026-05-21 11:00:00');
    insertBooking($this->user->id, '2026-05-22 14:00:00', '2026-05-22 16:00:00');
    insertBooking($this->user->id, '2026-05-25 09:00:00', '2026-05-25 11:00:00'); // fuera

    $response = $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-22");

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);
    expect($response->json('meta.count'))->toBe(2);
});

it('includes bookings that straddle the range boundaries', function () {
    insertBooking($this->user->id, '2026-05-20 22:00:00', '2026-05-21 02:00:00');
    insertBooking($this->user->id, '2026-05-21 23:00:00', '2026-05-22 03:00:00');

    $response = $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21");

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(2);
});

it('does not return bookings of other users', function () {
    $other = User::factory()->create();
    insertBooking($other->id, '2026-05-21 09:00:00', '2026-05-21 11:00:00');

    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21")
        ->assertOk()
        ->assertJson(['data' => []]);
});

it('rejects requests missing the from or to params', function () {
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21")
        ->assertStatus(422);
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?to=2026-05-21")
        ->assertStatus(422);
});

it('rejects when to is before from', function () {
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-22&to=2026-05-21")
        ->assertStatus(422);
});

it('rejects unknown view value', function () {
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21&view=year")
        ->assertStatus(422);
});

it('orders results by start_at ascending', function () {
    insertBooking($this->user->id, '2026-05-21 14:00:00', '2026-05-21 16:00:00', ['title' => 'tarde']);
    insertBooking($this->user->id, '2026-05-21 09:00:00', '2026-05-21 11:00:00', ['title' => 'manana']);

    $response = $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21");

    $response->assertOk();
    expect($response->json('data.0.title'))->toBe('manana');
    expect($response->json('data.1.title'))->toBe('tarde');
});

it('denies bookings without dashboard.bookings (D27)', function () {
    DB::table('user_resolved_permissions')
        ->where('user_id', $this->user->id)
        ->where('permission_slug', 'dashboard.bookings')
        ->delete();
    insertBooking($this->user->id, '2026-05-21 09:00:00', '2026-05-21 11:00:00');

    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/bookings?from=2026-05-21&to=2026-05-21")
        ->assertForbidden();
});

it('una reserva sin estado sale como pendiente y queda registrada', function () {
    Log::spy();
    $row = (new Booking)->forceFill(['id' => 'b-1', 'title' => 'Aula 3', 'start_at' => '2026-05-10 09:00', 'end_at' => '2026-05-10 10:00', 'status' => null]);

    expect(BookingDto::fromRow($row)->status)->toBe('pending');

    // La vista de Odoo admite nulos; la tabla de las pruebas, no.
    DB::statement('ALTER TABLE bookings ALTER COLUMN status DROP NOT NULL');
    DB::table('bookings')->insert(['id' => 'b-1', 'user_id' => 'u-1', 'title' => 'Aula 3', 'start_at' => '2026-05-10 09:00', 'end_at' => '2026-05-10 10:00', 'status' => null]);

    expect(app(BookingRepositoryInterface::class)->findForUserInRange('u-1', '2026-05-10', '2026-05-10')[0]->status)->toBe('pending');
    Log::shouldHaveReceived('warning')->once();
});
