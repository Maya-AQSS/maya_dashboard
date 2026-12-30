<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Health\JwtConfigHealthCheck;
use Maya\Http\Controllers\AbstractHealthCheckController;
use Maya\Http\Health\DatabaseHealthCheck;
use Maya\Http\Health\RedisHealthCheck;

class HealthCheckController extends AbstractHealthCheckController
{
    protected function checks(): array
    {
        return [
            new DatabaseHealthCheck,
            new JwtConfigHealthCheck,
            // Sin Redis no se pueden comprobar los permisos: casi todas las rutas dan 500.
            new RedisHealthCheck,
        ];
    }
}
