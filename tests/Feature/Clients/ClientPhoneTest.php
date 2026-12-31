<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientPhoneTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Phone tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    #[DataProvider('validPhones')]
    public function test_create_normalizes_and_persists_valid_phones(string $input, string $normalized): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/clients', ['name' => 'Telefone válido', 'phone' => $input])
            ->assertCreated()->assertJsonPath('data.phone', $normalized);

        $this->assertDatabaseHas('clients', ['id' => $response->json('data.id'), 'phone' => $normalized]);
    }

    #[DataProvider('validPhones')]
    public function test_update_normalizes_and_persists_valid_phones(string $input, string $normalized): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['phone' => '2133335678']);

        $this->patchJson('/api/v1/clients/'.$client->id, ['phone' => $input])
            ->assertOk()->assertJsonPath('data.phone', $normalized);

        $this->assertSame($normalized, $client->fresh()->phone);
    }

    /** @return array<string, array{string, string}> */
    public static function validPhones(): array
    {
        return [
            'masked mobile' => ['(11) 99999-1234', '11999991234'],
            'compact mobile' => ['11999991234', '11999991234'],
            'masked landline' => ['(41) 3333-1234', '4133331234'],
            'compact landline' => ['4133331234', '4133331234'],
            'masked international mobile' => ['+55 (11) 99999-1234', '11999991234'],
            'compact international mobile with plus' => ['+5511999991234', '11999991234'],
            'compact international mobile' => ['5511999991234', '11999991234'],
            'masked international landline' => ['+55 (41) 3333-1234', '4133331234'],
            'compact international landline with plus' => ['+554133331234', '4133331234'],
            'compact international landline' => ['554133331234', '4133331234'],
            'national mobile with DDD 55' => ['55999991234', '55999991234'],
            'national landline with DDD 55' => ['5533331234', '5533331234'],
            'international mobile with DDD 55' => ['5555999991234', '55999991234'],
            'international landline with DDD 55' => ['555533331234', '5533331234'],
        ];
    }

    #[DataProvider('invalidPhones')]
    public function test_invalid_phones_are_rejected_without_inserts_or_updates(mixed $phone): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['phone' => '4133331234'])->refresh();
        $attributes = $client->getAttributes();
        $count = Client::query()->count();

        $this->postJson('/api/v1/clients', ['name' => 'Não criar', 'phone' => $phone])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Não alterar', 'phone' => $phone])
            ->assertUnprocessable()->assertJsonValidationErrors('phone');

        $this->assertSame($count, Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidPhones(): array
    {
        return [
            'letters only' => ['telefone'],
            'letter prefix' => ['abc11999991234'],
            'letter suffix' => ['11999991234abc'],
            'embedded letter' => ['119999A1234'],
            'trailing symbol' => ['11999991234!'],
            'slash' => ['11/99999/1234'],
            'at sign' => ['11@999991234'],
            'extension' => ['(11) 99999-1234 x123'],
            'unicode digits' => ['１１９９９９９１２３４'],
            'zero DDD mobile' => ['00999991234'],
            'compact leading zero must not change DDD' => ['01133331234'],
            'masked leading zero must not change DDD' => ['(01) 13333-1234'],
            'nonexistent DDD mobile' => ['20999991234'],
            'nonexistent DDD landline' => ['2033331234'],
            'international nonexistent DDD' => ['+55 (20) 99999-1234'],
            'invalid landline prefix' => ['1113331234'],
            'zero DDD landline' => ['0033331234'],
            'masked zero DDD' => ['(00) 99999-1234'],
            'international zero DDD' => ['+55 (00) 99999-1234'],
            'short' => ['123'],
            'landline without DDD' => ['33331234'],
            'mobile without DDD' => ['999991234'],
            'national too long' => ['119999991234'],
            'international too long' => ['55119999991234'],
            'overlong' => [str_repeat('9', 256)],
            'mobile without initial nine' => ['11899991234'],
            'masked mobile without initial nine' => ['(11) 89999-1234'],
            'international mobile without initial nine' => ['5511899991234'],
            'US international' => ['+1 (212) 555-1234'],
            'Portugal international' => ['+351 912 345 678'],
            'foreign compact twelve digits' => ['354133331234'],
            'foreign compact thirteen digits' => ['3511999991234'],
            'integer' => [11999991234],
            'float' => [11999991234.5],
            'array' => [['11999991234']],
            'object' => [(object) ['number' => '11999991234']],
            'true' => [true],
            'false' => [false],
        ];
    }

    public function test_phone_is_not_unique_on_create_or_update(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $existing = Client::factory()->for($user)->create(['phone' => '11999991234'])->refresh();
        $other = Client::factory()->for($user)->create(['phone' => '2133335678']);
        $original = $existing->getAttributes();

        $this->postJson('/api/v1/clients', ['name' => 'Mesmo telefone', 'phone' => '+55 (11) 99999-1234'])
            ->assertCreated()->assertJsonPath('data.phone', '11999991234');
        $this->patchJson('/api/v1/clients/'.$other->id, ['phone' => '+55 (11) 99999-1234'])
            ->assertOk()->assertJsonPath('data.phone', '11999991234');

        $this->assertSame($original, $existing->fresh()->getAttributes());
        $this->assertSame('11999991234', $other->fresh()->phone);
    }

    #[DataProvider('emptyPhones')]
    public function test_null_and_empty_phones_are_optional_and_can_clear_a_phone(?string $phone): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['phone' => '11999991234']);

        $response = $this->postJson('/api/v1/clients', ['name' => 'Telefone opcional', 'phone' => $phone])
            ->assertCreated()->assertJsonPath('data.phone', null);
        $this->assertDatabaseHas('clients', ['id' => $response->json('data.id'), 'phone' => null]);

        $this->patchJson('/api/v1/clients/'.$client->id, ['phone' => $phone])
            ->assertOk()->assertJsonPath('data.phone', null);
        $this->assertNull($client->fresh()->phone);
    }

    /** @return array<string, array{string|null}> */
    public static function emptyPhones(): array
    {
        return ['null' => [null], 'empty' => [''], 'whitespace' => ['   ']];
    }

    public function test_patch_without_phone_preserves_legacy_value(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['phone' => 'legacy-invalid-phone']);

        $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Atualizado'])
            ->assertOk()->assertJsonPath('data.phone', 'legacy-invalid-phone');

        $this->assertSame('legacy-invalid-phone', $client->fresh()->phone);
    }

    public function test_invalid_phone_has_a_portuguese_message(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/clients', ['name' => 'Inválido', 'phone' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.phone.0', 'O campo telefone deve ser um telefone fixo ou celular com DDD válido.');
    }
}
