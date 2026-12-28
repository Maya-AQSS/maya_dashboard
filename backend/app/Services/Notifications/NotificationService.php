<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\DTOs\NotificationDto;
use App\DTOs\NotificationFilterDto;
use App\Models\Notification;
use App\Repositories\Contracts\NotificationRepositoryInterface;
use App\Services\Contracts\NotificationServiceInterface;
use Maya\Http\Pagination\PaginatedDto;
use Maya\Messaging\Publishers\AuditPublisher;

final class NotificationService implements NotificationServiceInterface
{
    public function __construct(
        private readonly NotificationRepositoryInterface $notifications,
        private readonly AuditPublisher $audit,
    ) {}

    /**
     * @return PaginatedDto<NotificationDto>
     */
    public function paginate(string $recipientId, NotificationFilterDto $filter): PaginatedDto
    {
        $paginator = $this->notifications->paginateForRecipient($recipientId, $filter);

        return PaginatedDto::fromPaginator(
            $paginator,
            fn (Notification $n): NotificationDto => NotificationDto::fromModel($n),
        );
    }

    /**
     * @return PaginatedDto<NotificationDto>
     */
    public function paginateShared(NotificationFilterDto $filter): PaginatedDto
    {
        return PaginatedDto::fromPaginator(
            $this->notifications->paginateShared($filter),
            fn (Notification $n): NotificationDto => NotificationDto::fromModel($n),
        );
    }

    public function find(string $recipientId, int $notificationId): NotificationDto
    {
        return NotificationDto::fromModel(
            $this->notifications->findForRecipientOrFail($recipientId, $notificationId),
        );
    }

    public function markRead(string $recipientId, int $notificationId): NotificationDto
    {
        return NotificationDto::fromModel($this->notifications->markRead(
            $this->notifications->findForRecipientOrFail($recipientId, $notificationId),
        ));
    }

    public function markAllRead(string $recipientId): int
    {
        $updated = $this->notifications->markAllReadForRecipient($recipientId);

        // Se actualizan de una vez, sin pasar por el observer: un solo evento para todas (F-08.1).
        if ($updated > 0) {
            $this->audit->publish(
                applicationSlug: 'maya-dashboard',
                entityType: 'notification',
                entityId: $recipientId,
                action: 'mark_all_read',
                userId: $recipientId,
                newValue: ['updated' => $updated],
            );
        }

        return $updated;
    }

    public function unreadCount(string $recipientId): int
    {
        return $this->notifications->unreadCountForRecipient($recipientId);
    }

    public function acknowledge(string $recipientId, int $notificationId, string $userId): NotificationDto
    {
        return NotificationDto::fromModel($this->notifications->acknowledge(
            $this->notifications->findForRecipientOrFail($recipientId, $notificationId),
            $userId,
        ));
    }

    public function resolve(string $recipientId, int $notificationId, string $userId): NotificationDto
    {
        return NotificationDto::fromModel($this->notifications->resolve(
            $this->notifications->findForRecipientOrFail($recipientId, $notificationId),
            $userId,
        ));
    }

    public function delete(string $recipientId, int $notificationId): void
    {
        $this->notifications->delete(
            $this->notifications->findForRecipientOrFail($recipientId, $notificationId),
        );
    }
}
