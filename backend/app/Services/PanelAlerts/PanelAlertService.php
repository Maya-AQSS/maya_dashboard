<?php

declare(strict_types=1);

namespace App\Services\PanelAlerts;

use App\DTOs\AlertAudienceDto;
use App\DTOs\PanelAlertDto;
use App\Models\PanelAlert;
use App\Repositories\Contracts\PanelAlertRepositoryInterface;
use App\Services\Contracts\AlertAudienceServiceInterface;
use App\Services\Contracts\PanelAlertNotificationServiceInterface;
use App\Services\Contracts\PanelAlertServiceInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Maya\Http\Pagination\PaginatedDto;

final class PanelAlertService implements PanelAlertServiceInterface
{
    /**
     * Columnas cuyo cambio vuelve a avisar a los destinatarios: contenido, presentación, ventana y
     * audiencia. Cambiar solo el cron o la duración no avisa.
     */
    private const NOTIFY_ON_CHANGE = [
        'text', 'severity', 'action_label', 'action_url',
        'visible_from', 'visible_until', 'audience',
    ];

    public function __construct(
        private readonly PanelAlertRepositoryInterface $alerts,
        private readonly AlertAudienceServiceInterface $audience,
        private readonly PanelAlertNotificationServiceInterface $notifications,
    ) {}

    /**
     * @return PaginatedDto<PanelAlertDto>
     */
    public function paginate(
        int $perPage,
        ?string $severity,
        ?string $search,
        bool $includeExpired,
        string $sortBy,
        string $sortDir,
    ): PaginatedDto {
        $paginator = $this->alerts->paginate($perPage, $severity, $search, $includeExpired, $sortBy, $sortDir);

        return PaginatedDto::fromPaginator(
            $paginator,
            fn (PanelAlert $alert): PanelAlertDto => PanelAlertDto::fromModel($alert),
        );
    }

    /**
     * @return list<PanelAlertDto>
     */
    public function activeForWidget(int $limit, string $userId): array
    {
        return $this->alerts->activeNow($limit, $userId)
            ->map(fn (PanelAlert $alert): PanelAlertDto => PanelAlertDto::fromModel($alert))
            ->values()
            ->all();
    }

    public function find(int $id): PanelAlertDto
    {
        return PanelAlertDto::fromModel($this->alerts->findOrFail($id));
    }

    public function create(array $data, string $createdBy): PanelAlertDto
    {
        [$data, $textMap, $labelMap] = $this->extractTranslations($data);

        $attributes = $this->audience->attributesForPersist($createdBy, $data);
        $attributes = $this->applyVisibilityWindow($attributes);

        return DB::transaction(function () use ($attributes, $createdBy, $textMap, $labelMap): PanelAlertDto {
            $alert = $this->alerts->create(array_merge($attributes, ['created_by' => $createdBy]));
            $this->syncAlertTranslations($alert, $textMap, $labelMap);
            $this->notifications->notifyAfterCommit($alert->id, 'notified');

            return PanelAlertDto::fromModel($alert->fresh(['translations']));
        });
    }

    public function update(int $id, array $data, string $updatedBy): PanelAlertDto
    {
        $alert = $this->alerts->findOrFail($id);

        [$data, $textMap, $labelMap] = $this->extractTranslations($data, $alert);

        $attributes = $this->audience->attributesForUpdate(
            $updatedBy,
            $data,
            $alert->audience ?? AlertAudienceDto::nobody(),
        );
        $attributes = $this->applyVisibilityWindow($attributes, $alert);

        if (array_key_exists('schedule_cron', $attributes) && $attributes['schedule_cron'] !== $alert->schedule_cron) {
            $attributes['schedule_changed_at'] = now();
        }

        return DB::transaction(function () use ($alert, $attributes, $textMap, $labelMap): PanelAlertDto {
            $texts = $this->textsByLocale($alert);

            $alert = $this->alerts->update($alert, $attributes);
            $this->syncAlertTranslations($alert, $textMap, $labelMap);
            $updated = $alert->fresh(['translations']);

            // Un cambio solo en otro idioma no toca la fila, pero sí lo que leen los destinatarios.
            if ($alert->wasChanged(self::NOTIFY_ON_CHANGE) || $this->textsByLocale($updated) != $texts) {
                $this->notifications->notifyAfterCommit($alert->id, 'renotified');
            }

            return PanelAlertDto::fromModel($updated);
        });
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    private function textsByLocale(PanelAlert $alert): array
    {
        // Las alertas anteriores a las traducciones solo tienen el texto de la fila.
        return $alert->translationsMap() + [
            'text' => [$alert->default_locale => $alert->text],
            'action_label' => [$alert->default_locale => $alert->action_label],
        ];
    }

    /**
     * Normaliza la entrada multiidioma. Acepta dos formas:
     *   - Nueva: `translations` = { text: {locale: value}, action_label: {locale: value} }
     *     + `default_locale`.
     *   - Legacy: `text` (string) [+ `action_label`] en un solo idioma → se trata
     *     como traducción del locale por defecto, sin tocar los demás idiomas.
     *
     * Deriva el espejo escalar `text`/`action_label`/`default_locale` (que la
     * pipeline de audiencia y las columnas conservan) y devuelve los mapas por
     * campo. Un mapa null indica "no provisto" (no tocar en update); uno vacío, borrar.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<string, mixed>, 1: array<string,string>|null, 2: array<string,string>|null}
     */
    private function extractTranslations(array $data, ?PanelAlert $current = null): array
    {
        $default = is_string($data['default_locale'] ?? null) && $data['default_locale'] !== ''
            ? $data['default_locale']
            : ($current->default_locale ?? 'es');

        $stored = $current === null ? ['text' => [], 'action_label' => []] : $this->textsByLocale($current);
        $given = is_array($data['translations'] ?? null) ? $data['translations'] : [];

        $textMap = match (true) {
            is_array($given['text'] ?? null) => $this->cleanMap($given['text']),
            is_string($data['text'] ?? null) => $this->cleanMap([$default => $data['text']] + $stored['text']),
            default => null,
        };

        $labelMap = match (true) {
            array_key_exists('action_label', $given) => $this->cleanMap($given['action_label'] ?? []),
            ! array_key_exists('action_label', $data) => null,
            blank($data['action_label']) => [],
            default => $this->cleanMap([$default => $data['action_label']] + $stored['action_label']),
        };

        unset($data['translations']);
        $data['default_locale'] = $default;

        // Espejo escalar del idioma por defecto (fallback de lectura / email). Cambia también si
        // solo cambia el idioma por defecto: si no, el texto quedaría en el idioma anterior.
        $changesDefault = $current !== null && $default !== $current->default_locale;

        if ($textMap !== null || $changesDefault) {
            $texts = $textMap ?? $this->cleanMap($stored['text']);
            $data['text'] = $texts[$default] ?? (reset($texts) ?: '');
        }
        if ($labelMap !== null || $changesDefault) {
            $data['action_label'] = ($labelMap ?? $this->cleanMap($stored['action_label']))[$default] ?? null;
        }

        return [$data, $textMap, $labelMap];
    }

    /**
     * @param  array<array-key, mixed>  $map
     * @return array<string, string>
     */
    private function cleanMap(array $map): array
    {
        $out = [];
        foreach ($map as $locale => $value) {
            if (is_string($value) && trim($value) !== '') {
                $out[(string) $locale] = $value;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>|null  $textMap
     * @param  array<string, string>|null  $labelMap
     */
    private function syncAlertTranslations(PanelAlert $alert, ?array $textMap, ?array $labelMap): void
    {
        if ($textMap !== null) {
            $alert->syncTranslations('text', $textMap);
        }
        if ($labelMap !== null) {
            $alert->syncTranslations('action_label', $labelMap);
        }
    }

    /**
     * Fix B2: derive visible_until from duration_minutes when an explicit
     * visible_until is not provided. Works on both create and update (the
     * latter resolving visible_from from the existing row when unchanged).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applyVisibilityWindow(array $attributes, ?PanelAlert $current = null): array
    {
        $hasExplicitUntil = ($attributes['visible_until'] ?? null) !== null;
        $duration = array_key_exists('duration_minutes', $attributes)
            ? $attributes['duration_minutes']
            : $current?->duration_minutes;
        $from = $attributes['visible_from'] ?? $current?->visible_from;

        if ($hasExplicitUntil || $duration === null || $from === null) {
            return $attributes;
        }

        $from = Carbon::parse($from);

        // Una edición que no toca la ventana no puede cambiar cuándo caduca la alerta.
        if ($current !== null
            && ! array_key_exists('visible_until', $attributes)
            && $from->equalTo($current->visible_from)
            && (int) $duration === $current->duration_minutes) {
            return $attributes;
        }

        $attributes['visible_until'] = $from->addMinutes((int) $duration);

        return $attributes;
    }

    public function delete(int $id): void
    {
        $this->alerts->delete($this->alerts->findOrFail($id));
    }
}
