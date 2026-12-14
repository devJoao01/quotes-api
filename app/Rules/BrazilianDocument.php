<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use LaravelLegends\PtBrValidator\Rules\Cnpj;
use LaravelLegends\PtBrValidator\Rules\Cpf;

class BrazilianDocument implements ValidationRule
{
    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || preg_match('/\A(?:[0-9]{11}|[A-Z0-9]{12}[0-9]{2})\z/', $value) !== 1) {
            $fail('validation.regex')->translate();

            return;
        }

        $rule = strlen($value) === 11 ? new Cpf : new Cnpj;
        $rule->validate($attribute, $value, $fail);
    }

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = strtoupper(trim($value));

        if (preg_match('/\A(?:[0-9]{3}\.[0-9]{3}\.[0-9]{3}-[0-9]{2}|[A-Z0-9]{2}\.[A-Z0-9]{3}\.[A-Z0-9]{3}\/[A-Z0-9]{4}-[0-9]{2})\z/', $value) === 1) {
            $value = str_replace(['.', '/', '-'], '', $value);
        }

        return $value === '' ? null : $value;
    }
}
