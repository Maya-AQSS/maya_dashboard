<?php

use App\Models\User;
use App\Models\UserDashboardLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['cache.default' => 'array']);
    $this->withoutMiddleware(\Maya\Auth\Middleware\JwtMiddleware::class);
    $this->user = User::factory()->create();

    DB::table('user_resolved_permissions')->insert([
        'user_id'         => $this->user->id,
        'permission_slug' => 'dashboard.dashboard.update',
    ]);

    // Inject jwt_user attribute (normally set by JwtMiddleware) so that
    // EnsureRouteUserMatchesToken accepts the request and downstream code
    // that reads $request->attributes->get('jwt_user') sees the test user.
    $userId = $this->user->id;
    $this->app['events']->listen(RouteMatched::class, function ($event) use ($userId) {
        $event->request->attributes->set('jwt_user', [
            'id'  => $userId,
            'sub' => $userId,
        ]);
    });
});

it('returns default empty layout when none exists', function () {
    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout")
        ->assertOk()
        ->assertJson(['layout' => []]);
});

it('returns the stored layout', function () {
    $layout = [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]];
    UserDashboardLayout::create(['user_id' => $this->user->id, 'layout' => $layout]);

    $this->getJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout")
        ->assertOk()
        ->assertJson(['layout' => $layout]);
});

it('creates a layout when none exists', function () {
    $layout = [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]];

    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => $layout,
    ])->assertOk()->assertJson(['layout' => $layout]);

    expect(UserDashboardLayout::where('user_id', $this->user->id)->exists())->toBeTrue();
});

it('updates an existing layout', function () {
    $old = [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]];
    UserDashboardLayout::create(['user_id' => $this->user->id, 'layout' => $old]);

    $new = [['i' => 'widget-2', 'x' => 1, 'y' => 0, 'w' => 6, 'h' => 3]];

    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => $new,
    ])->assertOk()->assertJson(['layout' => $new]);

    expect(UserDashboardLayout::where('user_id', $this->user->id)->count())->toBe(1);
});

it('rejects layout without required fields', function () {
    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => [['i' => 'widget-1']],
    ])->assertUnprocessable();
});

it('rejects negative coordinates', function () {
    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => [['i' => 'widget-1', 'x' => -1, 'y' => 0, 'w' => 4, 'h' => 2]],
    ])->assertUnprocessable();
});

it('denies layout update without dashboard.dashboard.update', function () {
    DB::table('user_resolved_permissions')
        ->where('user_id', $this->user->id)
        ->where('permission_slug', 'dashboard.dashboard.update')
        ->delete();

    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]],
    ])->assertForbidden();
});

it('response contains updated_at timestamp', function () {
    $layout = [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]];

    $response = $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", [
        'layout' => $layout,
    ])->assertOk();

    expect($response->json('updated_at'))->not->toBeNull();
});

it('guarda un panel vacío', function () {
    $url = "/api/v1/dashboard/user/{$this->user->id}/dashboard-layout";
    $this->putJson($url, ['layout' => [['i' => 'widget-1', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 2]]])->assertOk();

    $this->putJson($url, ['layout' => []])->assertOk()->assertJsonPath('layout', []);

    expect(UserDashboardLayout::sole()->layout)->toBe([]);
    $this->putJson($url, [])->assertUnprocessable();
});

it('pone tope a lo que se guarda en el panel', function (array $layout) {
    $this->putJson("/api/v1/dashboard/user/{$this->user->id}/dashboard-layout", ['layout' => $layout])->assertUnprocessable();
})->with(function () {
    $widget = fn (string $id, int $x = 0): array => ['i' => $id, 'x' => $x, 'y' => 0, 'w' => 1, 'h' => 1];

    return [
        'demasiados widgets' => [array_map(fn (int $n) => $widget("w-{$n}"), range(1, 51))],
        'identificador larguísimo' => [[$widget(str_repeat('a', 65))]],
        'widget repetido' => [[$widget('w'), $widget('w')]],
        'coordenada absurda' => [[$widget('w', 100_000)]],
        'no es una lista' => [['a' => $widget('w')]],
    ];
});
