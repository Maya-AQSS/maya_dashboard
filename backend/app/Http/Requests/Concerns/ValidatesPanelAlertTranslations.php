<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\PanelAlert;
use Closure;
use Illuminate\Contracts\Validation\Validator;

/**
 * Reglas de validación del contenido multiidioma de una alerta de panel.
 *
 * Formato de entrada:
 *   {
 *     "default_locale": "es",
 *     "translations": {
 *       "text":         { "es": "...", "va": "...", "en": "..." },
 *       "action_label": { "es": "...", "va": "..." }
 *     }
 *   }
 *
 * Solo el idioma por defecto es obligatorio (decisión de producto); el resto
 * son opcionales y caen al por defecto en lectura. Se mantiene compatibilidad
 * con el formato legacy (`text` string suelto) vía `required_without`.
 */
trait ValidatesPanelAlertTranslations
{
    /**
     * Forma de un código de idioma, no una lista: los que se ofrecen salen del catálogo de Odoo.
     * Doce caracteres como mucho, que es lo que admiten las columnas.
     */
    private const LOCALE_PATTERN = '/^[a-z]{2,3}([_-][A-Za-z0-9]{2,8})?$/';

    /** Con todos sus idiomas, el texto se envía una vez por destinatario. */
    private const MAX_TEXT = 5000;

    private const MAX_LOCALES = 10;

    /**
     * @return array<string, mixed>
     */
    protected function translationRules(bool $creating): array
    {
        $localeKeys = function (string $attribute, mixed $value, Closure $fail): void {
            foreach (is_array($value) ? array_keys($value) : [] as $locale) {
                if (preg_match(self::LOCALE_PATTERN, (string) $locale) !== 1) {
                    $fail(__('validation.panel_alert.locale_invalid'));

                    return;
                }
            }
        };

        return [
            'default_locale' => ['sometimes', 'nullable', 'string', 'regex:'.self::LOCALE_PATTERN],
            'translations' => ['sometimes', 'array'],
            'translations.text' => [$creating ? 'required_without:text' : 'sometimes', 'array', 'max:'.self::MAX_LOCALES, $localeKeys],
            'translations.text.*' => ['nullable', 'string', 'max:'.self::MAX_TEXT],
            'translations.action_label' => ['sometimes', 'nullable', 'array', 'max:'.self::MAX_LOCALES, $localeKeys],
            'translations.action_label.*' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Exige que el idioma por defecto tenga texto: el que llega en `translations` o, si solo se
     * cambia el idioma por defecto de una alerta, el que ya tenía guardado.
     */
    protected function assertDefaultLocaleTextPresent(Validator $validator, ?PanelAlert $current = null): void
    {
        $currentDefault = $current->default_locale ?? 'es';
        $default = $this->filled('default_locale') && is_string($this->input('default_locale'))
            ? $this->input('default_locale')
            : $currentDefault;

        $texts = $this->input('translations.text');

        if (is_array($texts)) {
            $value = $texts[$default] ?? null;
            if (! is_string($value) || trim($value) === '') {
                $validator->errors()->add("translations.text.$default", __('validation.panel_alert.default_text_required'));
            }

            return;
        }

        if ($current === null || $default === $currentDefault || $this->filled('text')) {
            return;
        }

        if ($current->translate('text', $default) === null) {
            $validator->errors()->add('default_locale', __('validation.panel_alert.default_text_required'));
        }
    }
}
