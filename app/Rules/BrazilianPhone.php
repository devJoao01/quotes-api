<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use LaravelLegends\PtBrValidator\Rules\CelularComDdd;
use LaravelLegends\PtBrValidator\Rules\TelefoneComDdd;

class BrazilianPhone implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/\A[1-9]{2}(?:[0-9]{8}|9[0-9]{8})\z/', $value) !== 1) {
            $fail('validation.brazilian_phone')->translate();

            return;
        }

        $formatted = sprintf('(%s) %s-%s', substr($value, 0, 2), substr($value, 2, -4), substr($value, -4));
        $rule = strlen($value) === 10 ? new TelefoneComDdd : new CelularComDdd;
        $rule->validate($attribute, $formatted, $fail);
    }

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (preg_match('/\A(?:\+?55 ?)?(?:\([0-9]{2}\) ?|[0-9]{2} ?)[0-9]{4,5}-?[0-9]{4}\z/', $value) !== 1) {
            return $value;
        }

        $digits = str_replace(['+', '(', ')', ' ', '-'], '', $value);

        return strlen($digits) > 11 ? substr($digits, 2) : $digits;
    }
}
