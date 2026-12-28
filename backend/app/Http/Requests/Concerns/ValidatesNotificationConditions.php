<?php

declare(strict_types=1);

namespace App\Http\Requests\Concerns;

use Closure;
use Illuminate\Validation\Rule;

/**
 * Shared validation rules for the `conditions` payload in notification rules.
 *
 * Condition shape:
 *   { "logic": "AND"|"OR", "items": [{ "table", "field", "op", "value" }] }
 *
 * - `table` and `field` are validated server-side; the GenericConditionEvaluator
 *   in each owning service enforces a whitelist on execution.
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
            'conditions.items.*.table' => ['required', 'string', 'max:64', 'regex:/^[a-z_][a-z0-9_]*$/'],
            'conditions.items.*.field' => ['required', 'string', 'max:64', 'regex:/^[a-z_][a-z0-9_]*$/'],
            'conditions.items.*.op' => ['required', 'string', Rule::in(self::CONDITION_OPERATORS)],
            // En la condición entera, no en `value`: una regla sobre un campo que falta no se ejecuta.
            'conditions.items.*' => ['array', function (string $attribute, mixed $item, Closure $fail): void {
                $this->assertConditionValue($attribute.'.value', is_array($item) ? $item : [], $fail);
            }],
            'conditions.items.*.value' => ['nullable'],
        ];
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
