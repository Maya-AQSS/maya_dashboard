<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\Application;
use App\Models\User;
use App\Models\UserFavoriteApplication;
use App\Repositories\Contracts\UserFavoriteApplicationRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Maya\Profile\Database\ViewPermissionGateQuery;

/**
 * Los favoritos se crean y se borran con su modelo, no con attach()/detach(): escribir en la tabla
 * pivote no lanza eventos y dejaba sin auditar el marcado (UserFavoriteApplicationObserver).
 */
final class UserFavoriteApplicationRepository implements UserFavoriteApplicationRepositoryInterface
{
    public function paginateForUser(string $userId, int $perPage = 100): LengthAwarePaginator
    {
        $favorites = User::query()->findOrFail($userId)->favoriteApplications();
        $this->onlyVisible($favorites->getQuery(), $userId);

        return $favorites->orderBy('applications.name')->orderBy('applications.id')->paginate($perPage);
    }

    public function attach(string $userId, int $applicationId): Application
    {
        $applications = Application::query();
        $this->onlyVisible($applications, $userId);
        $application = $applications->findOrFail($applicationId);

        // Si otra petición la marca a la vez, vale la suya.
        UserFavoriteApplication::firstOrCreate(['user_id' => $userId, 'application_id' => $applicationId]);

        return $application;
    }

    public function detach(string $userId, int $applicationId): int
    {
        return UserFavoriteApplication::query()
            ->where('user_id', $userId)
            ->where('application_id', $applicationId)
            ->get()
            ->each(fn (UserFavoriteApplication $favorite) => $favorite->delete())
            ->count();
    }

    /**
     * Las mismas que enseña el catálogo: activas y con el permiso de verlas. Marcar una aplicación
     * oculta devolvía su dirección.
     *
     * @param  Builder<Application>  $applications
     */
    private function onlyVisible(Builder $applications, string $userId): void
    {
        $applications->where('applications.is_active', true);
        ViewPermissionGateQuery::apply($applications, $userId);
    }
}
