<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * IBAN europeo: longitud de su país y dígitos de control (docs/src/backlog/F-07.3). Se espera sin
 * espacios y en mayúsculas, como lo deja la petición antes de validar.
 */
final class Iban implements ValidationRule
{
    /** Longitudes del registro de IBAN de SWIFT para los países europeos. */
    private const LENGTHS = [
        'AD' => 24, 'AL' => 28, 'AT' => 20, 'BA' => 20, 'BE' => 16, 'BG' => 22, 'BY' => 28, 'CH' => 21, 'CY' => 28,
        'CZ' => 24, 'DE' => 22, 'DK' => 18, 'EE' => 20, 'ES' => 24, 'FI' => 18, 'FO' => 18, 'FR' => 27, 'GB' => 22,
        'GI' => 23, 'GL' => 18, 'GR' => 27, 'HR' => 21, 'HU' => 28, 'IE' => 22, 'IS' => 26, 'IT' => 27, 'LI' => 21,
        'LT' => 20, 'LU' => 20, 'LV' => 21, 'MC' => 27, 'MD' => 24, 'ME' => 22, 'MK' => 19, 'MT' => 31, 'NL' => 18,
        'NO' => 15, 'PL' => 28, 'PT' => 25, 'RO' => 24, 'RS' => 22, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27,
        'TR' => 26, 'UA' => 29, 'VA' => 22, 'XK' => 20,
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->isValid($value)) {
            $fail('validation.iban')->translate();
        }
    }

    private function isValid(string $iban): bool
    {
        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]+$/', $iban) !== 1
            || strlen($iban) !== (self::LENGTHS[substr($iban, 0, 2)] ?? null)) {
            return false;
        }

        // Los cuatro primeros caracteres pasan al final, las letras valen de 10 a 35 y el resto de
        // dividir entre 97 tiene que ser 1. Cifra a cifra, porque el número no cabe en un entero.
        $remainder = 0;
        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $value = ctype_digit($character) ? (int) $character : ord($character) - 55;
            $remainder = ($remainder * ($value > 9 ? 100 : 10) + $value) % 97;
        }

        return $remainder === 1;
    }
}
