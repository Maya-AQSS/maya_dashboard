<?php

declare(strict_types=1);

namespace App\Repositories\Contracts;

use App\DTOs\AlertAudienceDto;
use App\Models\PanelAlert;
use Generator;
use Illuminate\Database\Eloquent\Builder;

interface AlertAudienceRepositoryInterface
{
    /**
     * IDs Keycloak de usuarios activos que pertenecen a la audiencia.
     *
     * @return Generator<string>
     */
    public function cursorRecipientIdsForAudience(AlertAudienceDto $audience): Generator;

    /**
     * Deja en la consulta solo las alertas cuya audiencia incluye al usuario.
     *
     * @param  Builder<PanelAlert>  $alerts
     */
    public function constrainToUser(Builder $alerts, string $userId): void;
}
