<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Maya\Auth\Http\AuthErrorResponse;
use Maya\Auth\Support\JwtSubject;
use Symfony\Component\HttpFoundation\Response;

/**
 * Verifies that the {user} route parameter matches the Keycloak UUID from the JWT.
 * Reads jwt_user from request attributes (set by JwtMiddleware) — no extra DB query.
 * Fails closed: without an authenticated user the request is rejected.
 */
class EnsureRouteUserMatchesToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $routeUser = $request->route('user');
        if ($routeUser === null) {
            return $next($request);
        }

        // `id` (claim normalizado por JwtMiddleware) con fallback a `sub` crudo.
        $authenticatedId = JwtSubject::fromRequest($request)
            ?? (JwtSubject::claims($request)['sub'] ?? null);

        // Sin identidad no hay a quién comparar: la ruta ha perdido auth.keycloak, y no se abre.
        if ($authenticatedId === null) {
            return AuthErrorResponse::unauthenticated();
        }

        if ($routeUser !== $authenticatedId) {
            abort(403, __('auth.user_mismatch'));
        }

        return $next($request);
    }
}
