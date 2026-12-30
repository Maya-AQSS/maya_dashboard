<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureRouteUserMatchesToken;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Maya\Auth\Middleware\JwtMiddleware;
use Maya\Auth\Middleware\RequirePermissionMiddleware;
use Maya\Auth\Middleware\RequireRoleMiddleware;
use Maya\Http\Exceptions\JsonExceptionRenderer;
use Maya\Http\Support\CommonMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Con `channels:` en withRouting habría otra /broadcasting/auth, fuera de la API y con sesión.
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['prefix' => 'api/v1', 'middleware' => ['api', 'auth.keycloak']])
    ->withMiddleware(function (Middleware $middleware): void {
        // Config común Maya (CORS prepend + trustProxies) + aliases propios de dashboard.
        // trustProxies por defecto: TRUSTED_PROXIES (el pod CIDR, desde el ConfigMap de
        // maya-common). Tras Traefik, sin él la IP de cliente (auditoría de alertas) sería la
        // de Traefik y las URLs generadas, http.
        CommonMiddleware::register($middleware, [
            'auth.keycloak' => JwtMiddleware::class,
            'user.owns.resource' => EnsureRouteUserMatchesToken::class,
            'permission' => RequirePermissionMiddleware::class,
            'role' => RequireRoleMiddleware::class,
        ], [
            'apiPrepend' => [
                \App\Http\Middleware\SetLocaleFromAcceptLanguage::class,
            ],
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Render JSON uniforme para rutas api/* (shared-http-laravel).
        // CAMBIO FUNCIONAL respecto al render por defecto de Laravel — ver changes.md.
        JsonExceptionRenderer::register($exceptions);
    })->create();
