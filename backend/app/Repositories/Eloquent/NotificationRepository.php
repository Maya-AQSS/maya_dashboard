<?php

declare(strict_types=1);

namespace App\Repositories\Eloquent;

use App\DTOs\NotificationFilterDto;
use App\Models\Notification;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Repositories\Contracts\UserRepositoryInterface;
use App\Support\Search\AccentSearch;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

final class NotificationRepository implements NotificationRepositoryInterface
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    public function paginateForRecipient(string $recipientId, NotificationFilterDto $filter): LengthAwarePaginator
    {
        return $this->paginateFiltered(Notification::forRecipient($recipientId), $filter);
    }

    public function paginateShared(NotificationFilterDto $filter): LengthAwarePaginator
    {
        return $this->paginateFiltered(
            Notification::query()->whereNull('recipient_id')->where('scope', 'dashboard'),
            $filter,
        );
    }

    /**
     * @param  Builder<Notification>  $query
     * @return LengthAwarePaginator<Notification>
     */
    private function paginateFiltered(Builder $query, NotificationFilterDto $filter): LengthAwarePaginator
    {
        $allowedSortColumns = ['created_at', 'read_at'];
        $column = in_array($filter->sortBy, $allowedSortColumns, true) ? $filter->sortBy : 'created_at';
        $direction = $filter->sortDir === 'asc' ? 'asc' : 'desc';

        $query->orderBy($column, $direction)->orderBy('id', $direction);

        if ($filter->unreadOnly) {
            $query->unread();
        }

        if ($filter->type !== null && $filter->type !== '') {
            $query->where('type', $filter->type);
        }

        if ($filter->app !== null && $filter->app !== '') {
            $query->where('app', $filter->app);
        }

        if ($filter->search !== null && $filter->search !== '') {
            // Alertas manuales guardan texto libre en title/body; las notificaciones
            // de sistema lo guardan como claves i18n (title_key/body_key) + params,
            // por lo que también buscamos en esas columnas y en el JSON de params.
            // Búsqueda accent-insensitive — ver changes.md.
            AccentSearch::apply(
                $query,
                ['title', 'body', 'title_key', 'body_key', 'params::text'],
                $filter->search,
            );
        }

        if ($filter->dateFrom !== null) {
            $query->where('created_at', '>=', Carbon::parse($filter->dateFrom));
        }

        if ($filter->dateTo !== null) {
            $until = Carbon::parse($filter->dateTo);
            // Una fecha sin hora incluye todo ese día.
            $query->where('created_at', '<=', $until->isStartOfDay() ? $until->endOfDay() : $until);
        }

        if ($filter->scope !== null && $filter->scope !== '') {
            $query->where('scope', $filter->scope);
        }

        if ($filter->isCritical !== null) {
            $critical = ['critical', 'high'];
            if ($filter->isCritical) {
                $query->whereIn('severity', $critical);
            } else {
                $query->whereNotIn('severity', $critical);
            }
        }

        if ($filter->acknowledged !== null) {
            if ($filter->acknowledged) {
                $query->whereNotNull('acknowledged_at');
            } else {
                $query->whereNull('acknowledged_at');
            }
        }

        return $query->paginate($filter->perPage, page: $filter->page);
    }

    public function findForRecipientOrFail(string $recipientId, int $notificationId): Notification
    {
        return Notification::forRecipient($recipientId)->findOrFail($notificationId);
    }

    public function markRead(Notification $notification): Notification
    {
        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
        }

        return $notification->refresh();
    }

    public function markAllReadForRecipient(string $recipientId): int
    {
        return Notification::forRecipient($recipientId)
            ->unread()
            ->update(['read_at' => now()]);
    }

    public function unreadCountForRecipient(string $recipientId): int
    {
        return Notification::forRecipient($recipientId)->unread()->count();
    }

    public function delete(Notification $notification): void
    {
        $notification->delete();
    }

    public function existsByMessageId(string $messageId): bool
    {
        return Notification::query()->where('message_id', $messageId)->exists();
    }

    public function upsertByMessageId(string $messageId, array $attributes): Notification
    {
        $notification = Notification::firstOrCreate(['message_id' => $messageId], $attributes);

        if (! $notification->wasRecentlyCreated) {
            // Un mensaje reenviado no cambia cuándo llegó el aviso.
            $notification->fill(Arr::except($attributes, 'created_at'))->save();
        }

        return $notification;
    }

    public function userExists(string $keycloakId): bool
    {
        return $this->users->exists($keycloakId);
    }

    public function acknowledge(Notification $notification, string $userId): Notification
    {
        if ($notification->acknowledged_at === null) {
            $notification->update([
                'acknowledged_at' => now(),
                'acknowledged_by' => $userId,
            ]);
        }

        return $notification->refresh();
    }

    public function resolve(Notification $notification, string $userId): Notification
    {
        if ($notification->resolved_at === null) {
            $notification->update([
                'resolved_at' => now(),
                'resolved_by' => $userId,
            ]);
        }

        return $notification->refresh();
    }
}
