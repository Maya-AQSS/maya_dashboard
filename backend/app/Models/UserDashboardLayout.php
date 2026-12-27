<?php

declare(strict_types=1);

namespace App\Models;

use App\Observers\UserDashboardLayoutObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[ObservedBy([UserDashboardLayoutObserver::class])]
#[WithoutTimestamps]
#[Fillable(['user_id', 'layout', 'updated_at'])]
class UserDashboardLayout extends Model
{
    protected function casts(): array
    {
        return [
            'layout' => 'array',
            'updated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
