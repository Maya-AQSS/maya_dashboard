<?php

declare(strict_types=1);

namespace App\Observers;

use App\Observers\Concerns\FormatsAuditValues;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Maya\Auth\Support\JwtSubject;
use Maya\Messaging\Publishers\AuditPublisher;

/**
 * Base CRUD audit Observer (events.md Caso A). Centraliza el patrón común de los
 * observers de auditoría del dashboard: publica created/updated/deleted vía
 * AuditPublisher tras el commit, atribuyéndolos al `sub` del token (o a 'system', sin petición): la
 * vista de personas de Odoo puede no responder o no tener aún a quien hace el cambio.
 * Las subclases solo declaran su entityType().
 */
abstract class BaseAuditObserver
{
    use FormatsAuditValues;

    private const APPLICATION_SLUG = 'maya-dashboard';

    public function __construct(private readonly AuditPublisher $publisher) {}

    /**
     * Tipo de entidad auditada tal como aparece en el bus de mensajería.
     */
    abstract protected function entityType(): string;

    public function created(Model $model): void
    {
        $new = $this->enrichNew('created', $model, $this->auditValues($model, $model->getAttributes()));
        DB::afterCommit(fn () => $this->publish('created', $model, null, $new));
    }

    public function updated(Model $model): void
    {
        $previous = array_intersect_key($model->getRawOriginal(), $model->getChanges());
        $new = $this->enrichNew('updated', $model, $this->auditValues($model, $model->getChanges()));
        $previous = $this->enrichPrevious('updated', $model, $this->auditValues($model, $previous));
        DB::afterCommit(fn () => $this->publish('updated', $model, $previous, $new));
    }

    public function deleted(Model $model): void
    {
        $previous = $this->enrichPrevious('deleted', $model, $this->auditValues($model, $model->getAttributes()));
        DB::afterCommit(fn () => $this->publish('deleted', $model, $previous, null));
    }

    /**
     * Hook para enriquecer new_value con contexto adicional legible por el auditor.
     * Las subclases pueden sobreescribir este método para añadir campos como _context.
     *
     * @param  array<string, mixed>|null  $new
     * @return array<string, mixed>|null
     */
    protected function enrichNew(string $action, Model $model, ?array $new): ?array
    {
        return $new;
    }

    /**
     * Hook para enriquecer previous_value con contexto adicional.
     *
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>|null
     */
    protected function enrichPrevious(string $action, Model $model, ?array $previous): ?array
    {
        return $previous;
    }

    /**
     * @param  array<string, mixed>|null  $previous
     * @param  array<string, mixed>|null  $new
     */
    private function publish(string $action, Model $model, ?array $previous, ?array $new): void
    {
        $request = request();
        $userId = JwtSubject::fromRequest($request);

        $this->publisher->publish(
            applicationSlug: self::APPLICATION_SLUG,
            entityType: $this->entityType(),
            entityId: (string) $model->getKey(),
            action: $action,
            userId: $userId ?? 'system',
            previousValue: $previous,
            newValue: $new,
            ipAddress: $userId === null ? null : $request->ip(),
            userAgent: $userId === null ? null : $request->userAgent(),
        );
    }
}
