<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\AnyOf;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LocalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::post('/_tests/localization', function (Request $request): array {
            return $request->validate([
                'email' => ['required', 'email'],
                'password' => ['required', 'string'],
            ]);
        });
    }

    public function test_application_uses_brazilian_portuguese(): void
    {
        $this->assertSame('pt_BR', $this->app->getLocale());
        $this->assertSame(
            'Essas credenciais não foram encontradas em nossos registros.',
            __('auth.failed'),
        );
    }

    public function test_required_fields_return_portuguese_json_validation_messages(): void
    {
        $this->postJson('/_tests/localization', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email', 'password'])
            ->assertJsonPath('errors.email.0', 'O campo email é obrigatório.')
            ->assertJsonPath('errors.password.0', 'O campo senha é obrigatório.');
    }

    public function test_invalid_email_returns_a_portuguese_validation_message(): void
    {
        $this->postJson('/_tests/localization', [
            'email' => 'invalid-email',
            'password' => 'test-password',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', 'O campo email deve ser um endereço de e-mail válido.');
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string|AnyOf>  $rules
     */
    #[DataProvider('additionalValidationMessages')]
    public function test_additional_validation_rules_return_portuguese_messages(
        array $data,
        array $rules,
        string $expectedMessage,
    ): void {
        $validator = Validator::make($data, ['value' => $rules], [], [
            'value' => 'valor',
            'consent' => 'consentimento',
        ]);

        $this->assertTrue($validator->fails());
        $this->assertSame($expectedMessage, $validator->errors()->first('value'));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, string|AnyOf>, string}>
     */
    public static function additionalValidationMessages(): array
    {
        return [
            'any_of' => [
                ['value' => 'invalid-value'],
                [Rule::anyOf([['integer'], ['email']])],
                'O campo valor é inválido.',
            ],
            'array_keys' => [
                ['value' => ['unexpected' => true]],
                ['array_keys:allowed,another'],
                'O campo valor deve conter apenas as seguintes chaves: allowed, another.',
            ],
            'base64' => [
                ['value' => 'not-base64!'],
                ['base64'],
                'O campo valor deve ser uma string Base64 válida.',
            ],
            'doesnt_contain' => [
                ['value' => ['blocked']],
                ['doesnt_contain:blocked,forbidden'],
                'O campo valor não deve conter nenhum dos seguintes valores: blocked, forbidden.',
            ],
            'encoding' => [
                ['value' => 'ação'],
                ['encoding:ASCII'],
                'O campo valor deve estar codificado em ASCII.',
            ],
            'in_array_keys' => [
                ['value' => ['unexpected' => true]],
                ['in_array_keys:allowed,another'],
                'O campo valor deve conter pelo menos uma das seguintes chaves: allowed, another.',
            ],
            'prohibited_if_accepted' => [
                ['value' => 'filled', 'consent' => 'yes'],
                ['prohibited_if_accepted:consent'],
                'O campo valor é proibido quando consentimento for aceito.',
            ],
            'prohibited_if_declined' => [
                ['value' => 'filled', 'consent' => 'no'],
                ['prohibited_if_declined:consent'],
                'O campo valor é proibido quando consentimento for recusado.',
            ],
        ];
    }

    public function test_all_builtin_validation_messages_have_brazilian_translations(): void
    {
        $metadata = ['custom', 'attributes', 'values'];
        $english = Arr::dot(Arr::except(Lang::get('validation', [], 'en'), $metadata));
        $portuguese = Arr::dot(Arr::except(Lang::get('validation', [], 'pt_BR'), $metadata));

        $this->assertSame([], collect($english)->diffKeys($portuguese)->keys()->all());
    }
}
