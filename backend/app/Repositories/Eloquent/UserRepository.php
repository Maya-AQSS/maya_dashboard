<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\Models\User;
use App\Repositories\Contracts\UserRepositoryInterface;

final class UserRepository implements UserRepositoryInterface
{
    public function exists(string $keycloakId): bool
    {
        return User::query()->where('id', $keycloakId)->exists();
    }

    public function firstActiveId(): ?string
    {
        $id = User::query()->where('is_active', true)->value('id');

        return $id === null ? null : (string) $id;
    }
}
