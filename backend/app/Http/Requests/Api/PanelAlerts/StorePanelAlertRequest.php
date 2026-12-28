<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\PanelAlerts;

use App\Http\Requests\Concerns\AuthorizesByPermission;
use App\Http\Requests\Concerns\ValidatesAlertAudience;
use App\Http\Requests\Concerns\ValidatesPanelAlertTranslations;
use App\Rules\RunnableCron;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePanelAlertRequest extends FormRequest
{
    use AuthorizesByPermission;
    use ValidatesAlertAudience;
    use ValidatesPanelAlertTranslations;

    public function authorize(): bool
    {
        return $this->userHasPermission('dashboard.panel_alerts.create');
    }

    protected function prepareForValidation(): void
    {
        $this->prepareAlertAudienceDefaults();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge([
            // `text` legacy: requerido solo si no se envía el mapa translations.text.
            'text' => ['required_without:translations.text', 'string', 'max:'.self::MAX_TEXT],
            'severity' => ['required', 'string', 'in:critical,high,medium,low,info'],
            'action_label' => ['nullable', 'string', 'max:255'],
            'action_url' => ['nullable', 'url:http,https', 'max:2048'],
            // El margen deja publicar «ahora» aunque el reloj avance mientras llega la petición.
            'visible_from' => ['required', 'date', 'after_or_equal:-1 minute'],
            'visible_until' => ['nullable', 'date', 'after:visible_from'],
            // Recurrencia opcional (decisión 1: alertas manuales con cron).
            'schedule_cron' => ['nullable', 'string', 'max:64', new RunnableCron],
            // Sin duración ni fin, cada repetición quedaría visible para siempre.
            'duration_minutes' => [
                Rule::requiredIf(fn (): bool => $this->filled('schedule_cron') && ! $this->filled('visible_until')),
                'nullable', 'integer', 'min:1', 'max:525600',
            ],
        ], $this->translationRules(creating: true), $this->alertAudienceRules());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'visible_from.after_or_equal' => __('validation.panel_alert.visible_from_past'),
            'visible_until.after' => __('validation.panel_alert.visible_until_before_from'),
            'duration_minutes.required' => __('validation.panel_alert.duration_required'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $v) => $this->assertDefaultLocaleTextPresent($v));
    }
}
