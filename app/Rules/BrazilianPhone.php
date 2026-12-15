<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Propaganistas\LaravelPhone\PhoneNumber;

class BrazilianPhone implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! ctype_digit($value) || ! in_array(strlen($value), [10, 11], true)) {
            $fail('validation.brazilian_phone')->translate();

            return;
        }

        $phone = new PhoneNumber('+55'.$value, 'BR');

        if (! $phone->isValid() || ! $phone->isOfCountry('BR') || ! $phone->isOfType(['fixed_line', 'mobile'])
            || $phone->formatE164() !== '+55'.$value) {
            $fail('validation.brazilian_phone')->translate();
        }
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
