<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use App\Models\NotificationRule;
use App\Support\NotificationConditionCatalog;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * Shared validation rules for `conditions`, and for the `params` that go with them, in
 * notification rules.
 *
 * Condition shape:
 *   { "logic": "AND"|"OR", "items": [{ "table", "field", "op", "value" }] }
 *
 * - `table` and `field` must be in NotificationConditionCatalog; the owning service
 *   enforces the same list on execution.
 * - `params.recipient_column` must be a recipient column of the table in the conditions.
 * - `value` is absent for is_null/is_not_null, an array for in/not_in,
 *   a non-negative integer for older_than_days/within_days, or a scalar otherwise.
 */
trait ValidatesNotificationConditions
{
    public const CONDITION_OPERATORS = [
        'eq', 'ne', 'gt', 'lt', 'gte', 'lte',
        'contains', 'starts_with', 'ends_with',
        'in', 'not_in',
        'is_null', 'is_not_null',
        'older_than_days', 'within_days',
    ];

    /** @return array<string, mixed> */
    protected function conditionsRules(): array
    {
        return [
            'conditions' => ['nullable', 'array'],
            'conditions.logic' => ['required_with:conditions', 'string', Rule::in(['AND', 'OR'])],
            'conditions.items' => ['required_with:conditions', 'array', 'min:1'],
            'conditions.items.*.table' => ['required', 'string', Rule::in(array_keys(NotificationConditionCatalog::TABLES))],
            'conditions.items.*.field' => ['required', 'string', function (string $attribute, mixed $field, Closure $fail): void {
                $table = $this->input(substr($attribute, 0, -strlen('field')).'table');
                if (! in_array($field, $this->catalogOf($table)['fields'], true)) {
                    $fail(__('validation.in', ['attribute' => $attribute]));
                }
            }],
            'conditions.items.*.op' => ['required', 'string', Rule::in(self::CONDITION_OPERATORS)],
            // En la condición entera, no en `value`: una regla sobre un campo que falta no se ejecuta.
            'conditions.items.*' => ['array', function (string $attribute, mixed $item, Closure $fail): void {
                $this->assertConditionValue($attribute.'.value', is_array($item) ? $item : [], $fail);
            }],
            'conditions.items.*.value' => ['nullable'],
        ];
    }

    /**
     * Lo que `params` dice al motor de condiciones. No va en `rules()`: con una regla para un parámetro,
     * Laravel quita los demás (umbral, días...) de lo validado. Se mira con la regla guardada porque al
     * editar puede llegar solo una de las dos partes.
     */
    protected function assertConditionParams(Validator $validator, ?NotificationRule $current = null): void
    {
        if ($validator->errors()->isNotEmpty() || ! $this->hasAny(['params', 'conditions'])) {
            return;
        }

        $params = $this->has('params') ? $this->input('params') : $current?->params;
        $conditions = $this->has('conditions') ? $this->input('conditions') : $current?->conditions;

        // maya_logs no evalúa una regla con un parámetro que no conoce.
        if ($this->input('evaluator_key', $current?->evaluator_key) === 'logs.error_spike') {
            foreach (array_diff(array_keys((array) $params), ['threshold', 'window_seconds']) as $unknown) {
                $validator->errors()->add("params.{$unknown}", __('validation.prohibited', ['attribute' => $unknown]));
            }
        }

        // Los números de los evaluadores: mal escritos, la regla no avisaría nunca o avisaría siempre.
        foreach (array_intersect(['threshold', 'window_seconds', 'days'], array_keys((array) $params)) as $name) {
            if (filter_var($params[$name], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) === false) {
                $validator->errors()->add("params.{$name}", __('validation.integer', ['attribute' => $name]));
            }
        }

        $rows = $params['max_rows'] ?? null;
        if ($rows !== null && (! is_int($rows) || $rows < 1 || $rows > NotificationConditionCatalog::MAX_ROWS)) {
            $validator->errors()->add('params.max_rows', __('validation.between.numeric', [
                'attribute' => 'max_rows', 'min' => 1, 'max' => NotificationConditionCatalog::MAX_ROWS,
            ]));
        }

        $column = $params['recipient_column'] ?? null;
        if ($column !== null && ! in_array($column, $this->catalogOf($conditions['items'][0]['table'] ?? null)['recipients'], true)) {
            $validator->errors()->add('params.recipient_column', __('validation.in', ['attribute' => 'recipient_column']));
        }
    }

    /**
     * @return array{fields: list<string>, recipients: list<string>}
     */
    private function catalogOf(mixed $table): array
    {
        return (is_string($table) ? NotificationConditionCatalog::TABLES[$table] ?? null : null) ?? ['fields' => [], 'recipients' => []];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function assertConditionValue(string $attribute, array $item, Closure $fail): void
    {
        $op = $item['op'] ?? null;
        $value = $item['value'] ?? null;

        if (in_array($op, ['is_null', 'is_not_null'], true)) {
            return;
        }

        if ($value === null || $value === []) {
            $fail($attribute, __('validation.required', ['attribute' => $attribute]));

            return;
        }

        if (in_array($op, ['in', 'not_in'], true) !== is_array($value)) {
            $fail($attribute, __(is_array($value) ? 'validation.string' : 'validation.array', ['attribute' => $attribute]));

            return;
        }

        if (in_array($op, ['older_than_days', 'within_days'], true) && (! is_int($value) || $value < 0)) {
            $fail($attribute, __('validation.notification_rule.condition_days_value'));
        }
    }
}
