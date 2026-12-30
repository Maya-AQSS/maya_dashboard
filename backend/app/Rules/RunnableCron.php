<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Cron\CronExpression;
use Illuminate\Contracts\Validation\ValidationRule;
use RuntimeException;

/**
 * Expresión cron que se entiende y que llega a dispararse alguna vez: `0 0 30 2 *` es una sintaxis
 * válida, pero el 30 de febrero no existe y calcular su próxima fecha lanza una excepción.
 */
final class RunnableCron implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! CronExpression::isValidExpression($value)) {
            $fail('validation.cron.invalid')->translate();

            return;
        }

        try {
            (new CronExpression($value))->getNextRunDate();
        } catch (RuntimeException) {
            $fail('validation.cron.never_runs')->translate();
        }
    }
}
