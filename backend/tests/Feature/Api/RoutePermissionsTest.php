<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Maya\Auth\Middleware\JwtMiddleware;
use Maya\Auth\Middleware\RequirePermissionMiddleware;
use Tests\Concerns\ActsAsDashboardUser;

uses(RefreshDatabase::class, ActsAsDashboardUser::class);

/*
| Qué permiso pide cada ruta. Una ruta nueva con permiso se añade aquí.
*/
beforeEach(fn () => $this->signIn());

dataset('rutas con permiso', [
    ['GET', 'notifications', 'dashboard.notifications.index'],
    ['GET', 'notifications/unread-count', 'dashboard.notifications.index'],
    ['GET', 'notifications/999', 'dashboard.notifications.show'],
    ['POST', 'notifications/mark-all-read', 'dashboard.notifications.update'],
    ['POST', 'notifications/999/read', 'dashboard.notifications.update'],
    ['POST', 'notifications/999/acknowledge', 'dashboard.notifications.update'],
    ['POST', 'notifications/999/resolve', 'dashboard.notifications.update'],
    ['DELETE', 'notifications/999', 'dashboard.notifications.update'],
    ['POST', 'notifications/attendance-reminder', 'dashboard.notifications.index'],
    ['POST', 'notifications/fire-sample', 'dashboard.panel_alerts.update'],
    ['GET', 'notification-definitions', 'dashboard.panel_alerts.index'],
    ['PUT', 'notification-definitions/999', 'dashboard.panel_alerts.update'],
    ['GET', 'notification-rules', 'dashboard.panel_alert_rules.index'],
    ['POST', 'notification-rules', 'dashboard.panel_alert_rules.create'],
    ['GET', 'notification-rules/999', 'dashboard.panel_alert_rules.show'],
    ['PUT', 'notification-rules/999', 'dashboard.panel_alert_rules.update'],
    ['DELETE', 'notification-rules/999', 'dashboard.panel_alert_rules.delete'],
    ['GET', 'panel-alerts', 'dashboard.panel_alerts.index'],
    ['POST', 'panel-alerts', 'dashboard.panel_alerts.create'],
    ['GET', 'panel-alerts/999', 'dashboard.panel_alerts.show'],
    ['PUT', 'panel-alerts/999', 'dashboard.panel_alerts.update'],
    ['DELETE', 'panel-alerts/999', 'dashboard.panel_alerts.delete'],
    ['PATCH', 'me/employee', 'profile.update'],
    ['PUT', 'me/locale', 'profile.update'],
    ['PUT', 'dashboard/user/{user}/dashboard-layout', 'dashboard.dashboard.update'],
    ['GET', 'dashboard/user/{user}/bookings', 'dashboard.bookings'],
]);

it('exige el permiso de cada ruta', function (string $verb, string $path, string $permission) {
    $url = '/api/v1/'.str_replace('{user}', $this->userId, $path);

    // Con todos los demás permisos y sin el suyo.
    $all = collect(Route::getRoutes()->getRoutes())
        ->flatMap(fn (RoutingRoute $route): array => $route->gatherMiddleware())
        ->filter(fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'permission:'))
        ->map(fn (string $name): string => substr($name, strlen('permission:')))
        ->unique();
    expect($all)->toContain($permission);
    $this->grant(...$all->reject(fn (string $slug): bool => $slug === $permission));
    $this->json($verb, $url)->assertForbidden();

    $this->grant($permission);
    expect($this->json($verb, $url)->status())->not->toBe(403)->not->toBe(401);
})->with('rutas con permiso');

it('exige token en cada ruta con permiso', function (string $verb, string $path) {
    $this->withMiddleware(JwtMiddleware::class);

    $this->json($verb, '/api/v1/'.str_replace('{user}', $this->userId, $path))->assertUnauthorized();
})->with('rutas con permiso');

it('ninguna ruta de la API queda sin autenticar, salvo la salud del servicio', function () {
    $open = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RoutingRoute $route): bool => str_starts_with($route->uri(), 'api/'))
        ->reject(fn (RoutingRoute $route): bool => in_array('auth.keycloak', $route->gatherMiddleware(), true))
        ->map(fn (RoutingRoute $route): string => $route->uri())
        ->values()
        ->all();

    expect($open)->toEqualCanonicalizing(['api/v1/health', 'api/v1/health/live', 'api/v1/health/ready']);
});

it('la petición deniega por sí misma si la ruta pierde su permiso', function (string $verb, string $path) {
    $this->withoutMiddleware(RequirePermissionMiddleware::class);

    $this->json($verb, '/api/v1/'.str_replace('{user}', $this->userId, $path))->assertForbidden();
})->with([
    ['POST', 'notification-rules'], ['PUT', 'notification-rules/999'], ['PUT', 'notification-definitions/999'],
    ['POST', 'panel-alerts'], ['PUT', 'panel-alerts/999'], ['POST', 'notifications/fire-sample'],
    ['PATCH', 'me/employee'], ['PUT', 'dashboard/user/{user}/dashboard-layout'], ['GET', 'dashboard/user/{user}/bookings'],
]);

it('nadie entra en las rutas de otro usuario', function (string $verb, string $path) {
    $this->grant('dashboard.dashboard.update', 'dashboard.bookings');
    Cache::flush();

    $this->json($verb, "/api/v1/dashboard/user/{$this->createUser()}/{$path}")->assertForbidden();
})->with([
    ['GET', 'favorites'], ['POST', 'favorites'], ['DELETE', 'favorites/1'], ['GET', 'applications'],
    ['GET', 'dashboard-layout'], ['PUT', 'dashboard-layout'], ['GET', 'attendances'], ['POST', 'attendances'],
    ['POST', 'attendances/check-out'], ['GET', 'bookings'],
]);
