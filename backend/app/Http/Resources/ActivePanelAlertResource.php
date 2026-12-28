<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DTOs\PanelAlertDto;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lo que ve de una alerta quien la recibe. Quién la creó, a quién va y cuándo se repite son datos de
 * gestión, y van en {@see PanelAlertResource}, que pide permiso.
 *
 * @property PanelAlertDto $resource
 */
class ActivePanelAlertResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $dto = $this->resource;

        return [
            'id' => $dto->id,
            'text' => $dto->text,
            'default_locale' => $dto->defaultLocale,
            'translations' => $dto->translations,
            'severity' => $dto->severity,
            'action_label' => $dto->actionLabel,
            'action_url' => $dto->actionUrl,
            'visible_from' => $dto->visibleFrom,
            'visible_until' => $dto->visibleUntil,
        ];
    }
}
