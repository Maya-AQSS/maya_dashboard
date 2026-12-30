<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\Access\Authorizable;

/**
 * Mapea la vista FDW 'users' → odoo.v_app_users (read-only).
 * PK = id: el `sub` de Keycloak, que en Odoo es `res_users.oauth_uid` (D26 R4; no
 * `keycloak_user_id`, que no existe en producción). Sin timestamps ni password local.
 *
 * `Hidden` lleva los campos PII que no deben salir en una serialización accidental
 * (toArray()/toJson()); los Resources que necesiten uno lo leen explícitamente.
 */
#[Table(keyType: 'string', incrementing: false, timestamps: false)]
#[Fillable([
    'id',
    'email',
    'name',
    'first_name',
    'last_name',
    'username',
    'employee_id',
    'dni',
    'employee_type',
    'is_active',
])]
#[Hidden([
    'dni',
    'employee_id',
    'employee_type',
])]
class User extends Model implements \Illuminate\Contracts\Auth\Access\Authorizable, AuthenticatableContract
{
    use Authenticatable, Authorizable, HasFactory;

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function favoriteApplications(): BelongsToMany
    {
        return $this->belongsToMany(Application::class, 'user_favorite_applications', 'user_id', 'application_id');
    }

    public function dashboardLayout(): HasOne
    {
        return $this->hasOne(UserDashboardLayout::class, 'user_id', 'id');
    }
}
