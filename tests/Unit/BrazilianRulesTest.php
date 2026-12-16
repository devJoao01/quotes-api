<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Clients\Http\Requests\Concerns\NormalizesBrazilianInputs;
use App\Rules\BrazilianDocument;
use App\Rules\BrazilianPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BrazilianRulesTest extends TestCase
{
    /** @param class-string<ValidationRule> $rule */
    #[DataProvider('values')]
    public function test_rules_are_reusable_for_other_field_names_and_normalization_is_idempotent(string $rule, mixed $input, mixed $normalized, bool $valid): void
    {
        $actual = $rule::normalize($input);
        $this->assertSame($normalized, $actual);
        $this->assertSame($actual, $rule::normalize($actual));

        $validator = Validator::make(['another_field' => $actual], ['another_field' => ['nullable', 'string', new $rule]]);
        $this->assertSame($valid, $validator->passes());
    }

    /** @return array<string, array{class-string<ValidationRule>, mixed, mixed, bool}> */
    public static function values(): array
    {
        return [
            'CPF' => [BrazilianDocument::class, '529.982.247-25', '52998224725', true],
            'CNPJ' => [BrazilianDocument::class, '12.abc.345/01de-35', '12ABC34501DE35', true],
            'CPF letter bypass' => [BrazilianDocument::class, 'ABC52998224725', 'ABC52998224725', false],
            'CPF symbol' => [BrazilianDocument::class, '52998224725!', '52998224725!', false],
            'CNPJ checksum' => [BrazilianDocument::class, '12ABC34501DE36', '12ABC34501DE36', false],
            'null document' => [BrazilianDocument::class, null, null, true],
            'array document' => [BrazilianDocument::class, ['a'], ['a'], false],
            'mobile' => [BrazilianPhone::class, '+55 (11) 99999-1234', '11999991234', true],
            'landline' => [BrazilianPhone::class, '(41) 3333-1234', '4133331234', true],
            'DDD 55' => [BrazilianPhone::class, '55999991234', '55999991234', true],
            'international DDD 55' => [BrazilianPhone::class, '+55 (55) 99999-1234', '55999991234', true],
            'nonexistent DDD' => [BrazilianPhone::class, '(20) 99999-1234', '20999991234', false],
            'invalid mobile prefix' => [BrazilianPhone::class, '(11) 89999-1234', '11899991234', false],
            'invalid landline prefix' => [BrazilianPhone::class, '(11) 1333-1234', '1113331234', false],
            'compact leading zero must not change DDD' => [BrazilianPhone::class, '01133331234', '01133331234', false],
            'masked leading zero must not change DDD' => [BrazilianPhone::class, '(01) 13333-1234', '01133331234', false],
            'phone letter bypass' => [BrazilianPhone::class, 'abc11999991234', 'abc11999991234', false],
            'phone extension' => [BrazilianPhone::class, '(11) 99999-1234 x123', '(11) 99999-1234 x123', false],
            'empty phone' => [BrazilianPhone::class, '   ', null, true],
            'integer phone' => [BrazilianPhone::class, 11999991234, 11999991234, false],
            'foreign' => [BrazilianPhone::class, '+1 (212) 555-1234', '+1 (212) 555-1234', false],
            'phone symbol' => [BrazilianPhone::class, '11999991234!', '11999991234!', false],
            'null phone' => [BrazilianPhone::class, null, null, true],
            'array phone' => [BrazilianPhone::class, ['a'], ['a'], false],
        ];
    }

    public function test_shared_request_concern_does_not_invent_missing_fields_or_cast_invalid_types(): void
    {
        $request = new class extends FormRequest
        {
            use NormalizesBrazilianInputs;

            public function prepareInput(): void
            {
                $this->prepareForValidation();
            }
        };

        $request->merge(['name' => 'Preservar']);
        $request->prepareInput();
        $this->assertSame(['name' => 'Preservar'], $request->all());

        $request->merge(['phone' => null, 'document' => ['invalid']]);
        $request->prepareInput();
        $this->assertSame(['name' => 'Preservar', 'phone' => null, 'document' => ['invalid']], $request->all());
    }
}
