<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\PanelAlerts;

use App\Http\Requests\Concerns\AuthorizesByPermission;
use App\Http\Requests\Concerns\ValidatesAlertAudience;
use App\Http\Requests\Concerns\ValidatesPanelAlertTranslations;
use App\Models\PanelAlert;
use App\Rules\RunnableCron;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Throwable;

class UpdatePanelAlertRequest extends FormRequest
{
    use AuthorizesByPermission;
    use ValidatesAlertAudience;
    use ValidatesPanelAlertTranslations;

    /** La alerta guardada; null si no existe, y entonces responde el controlador con un 404. */
    private ?PanelAlert $current = null;

    public function authorize(): bool
    {
        return $this->userHasPermission('dashboard.panel_alerts.update');
    }

    protected function prepareForValidation(): void
    {
        $this->current = PanelAlert::with('translations')->find((int) $this->route('id'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $start = ['sometimes', 'date'];
        if (! $this->keepsStart()) {
            $start[] = 'after_or_equal:-1 minute';
        }

        $from = $this->has('visible_from') || $this->current === null
            ? 'visible_from'
            : $this->current->visible_from->toIso8601String();

        return array_merge([
            'text' => ['sometimes', 'string', 'max:'.self::MAX_TEXT],
            'severity' => ['sometimes', 'string', 'in:critical,high,medium,low,info'],
            'action_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'action_url' => ['sometimes', 'nullable', 'url:http,https', 'max:2048'],
            'visible_from' => $start,
            'visible_until' => ['sometimes', 'nullable', 'date', "after:{$from}"],
            'schedule_cron' => ['sometimes', 'nullable', 'string', 'max:64', new RunnableCron],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:525600'],
        ], $this->translationRules(creating: false), $this->alertAudienceRules());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'visible_from.after_or_equal' => __('validation.panel_alert.visible_from_past'),
            'visible_until.after' => __('validation.panel_alert.visible_until_before_from'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $this->assertDefaultLocaleTextPresent($v, $this->current);
            $this->assertRecurrenceEnds($v);
            $this->assertStartsBeforeStoredEnd($v);
        });
    }

    /**
     * Una alerta ya empezada se puede editar sin mover su inicio, que está en el pasado.
     */
    private function keepsStart(): bool
    {
        try {
            return $this->current?->visible_from->equalTo(Carbon::parse($this->input('visible_from'))) ?? false;
        } catch (Throwable) {
            return false; // no es una fecha: lo dice la regla `date`
        }
    }

    private function assertRecurrenceEnds(Validator $validator): void
    {
        if ($this->current === null || ! $this->hasAny(['schedule_cron', 'duration_minutes', 'visible_until'])) {
            return;
        }

        $value = fn (string $key): mixed => $this->has($key) ? $this->input($key) : $this->current->{$key};

        if ($value('schedule_cron') !== null && $value('duration_minutes') === null && $value('visible_until') === null) {
            $validator->errors()->add('duration_minutes', __('validation.panel_alert.duration_required'));
        }
    }

    /**
     * Mover solo el inicio más allá del fin guardado dejaría una alerta que no se ve nunca. Con
     * duración no pasa: el fin se recalcula.
     */
    private function assertStartsBeforeStoredEnd(Validator $validator): void
    {
        if ($this->current?->visible_until === null
            || $validator->errors()->isNotEmpty()
            || ! $this->has('visible_from')
            || $this->has('visible_until')
            || ($this->input('duration_minutes') ?? $this->current->duration_minutes) !== null) {
            return;
        }

        if ($this->current->visible_until->lessThanOrEqualTo(Carbon::parse($this->input('visible_from')))) {
            $validator->errors()->add('visible_from', __('validation.panel_alert.visible_until_before_from'));
        }
    }
}
