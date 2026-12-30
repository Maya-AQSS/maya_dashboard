<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\Models\User;

interface UserRepositoryInterface
{
    public function exists(string $keycloakId): bool;

    /**
     * Returns the id of the first active user, or null when none exists.
     */
    public function firstActiveId(): ?string;
}
