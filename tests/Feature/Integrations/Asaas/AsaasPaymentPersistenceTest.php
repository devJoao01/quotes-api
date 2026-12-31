<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentPersistenceTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas payment tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
        } finally {
            parent::tearDown();
        }
    }

    public function test_schema_keeps_account_customer_and_operation_integrity(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'asaas_account_id', 'asaas_customer_id', 'external_reference', 'external_id',
            'amount_cents', 'due_date', 'description', 'creation_status', 'payment_status',
            'creation_started_at', 'created_at', 'updated_at',
        ], Schema::getColumnListing('asaas_payments'));
        $columns = collect(Schema::getColumns('asaas_payments'))->keyBy('name');
        $this->assertSame('int8', $columns['amount_cents']['type_name']);
        $this->assertSame('date', $columns['due_date']['type_name']);
        $this->assertFalse($columns['asaas_account_id']['nullable']);
        $this->assertFalse($columns['asaas_customer_id']['nullable']);
        $this->assertTrue($columns['external_id']['nullable']);
        $this->assertTrue($columns['payment_status']['nullable']);

        $unique = collect(Schema::getIndexes('asaas_payments'))->where('unique', true)->pluck('columns');
        $this->assertContains(['external_reference'], $unique);
        $this->assertContains(['asaas_account_id', 'external_id'], $unique);
        $this->assertContains(['asaas_customer_id', 'asaas_account_id'], collect(Schema::getIndexes('asaas_payments'))->pluck('columns'));
        $this->assertContains(['id', 'asaas_account_id'], collect(Schema::getIndexes('asaas_customers'))->where('unique', true)->pluck('columns'));

        $foreignKeys = collect(Schema::getForeignKeys('asaas_payments'))->keyBy('name');
        $accountKey = $foreignKeys['asaas_payments_asaas_account_id_foreign'];
        $this->assertSame(['asaas_account_id'], $accountKey['columns']);
        $this->assertSame('asaas_accounts', $accountKey['foreign_table']);
        $this->assertSame(['id'], $accountKey['foreign_columns']);
        $customerKey = $foreignKeys['asaas_payments_customer_account_foreign'];
        $this->assertSame(['asaas_customer_id', 'asaas_account_id'], $customerKey['columns']);
        $this->assertSame('asaas_customers', $customerKey['foreign_table']);
        $this->assertSame(['id', 'asaas_account_id'], $customerKey['foreign_columns']);
        foreach ($foreignKeys as $foreignKey) {
            $this->assertSame('restrict', $foreignKey['on_delete']);
            $this->assertSame('restrict', $foreignKey['on_update']);
        }
    }

    public function test_database_defaults_do_not_claim_creation_or_payment(): void
    {
        $customer = AsaasCustomer::factory()->create();
        $payment = new AsaasPayment([
            'external_reference' => (string) Str::uuid(),
            'amount_cents' => 2500000000,
            'due_date' => '2027-01-15',
        ]);
        $payment->customer()->associate($customer);
        $payment->account()->associate($customer->account);
        $payment->save();
        $payment->refresh();

        $this->assertModelExists($payment);
        $this->assertSame(2500000000, $payment->amount_cents);
        $this->assertInstanceOf(CarbonImmutable::class, $payment->due_date);
        $this->assertSame('2027-01-15', $payment->due_date->toDateString());
        $this->assertInstanceOf(CarbonImmutable::class, $payment->created_at);
        $this->assertInstanceOf(CarbonImmutable::class, $payment->updated_at);
        $this->assertSame('pending', $payment->creation_status);
        $this->assertNull($payment->external_id);
        $this->assertNull($payment->payment_status);
        $this->assertNull($payment->creation_started_at);
        $this->assertNull($payment->description);
    }

    public function test_factory_persists_consistent_relationships_without_receipts(): void
    {
        $receipts = DB::table('receipts')->count();
        $payment = AsaasPayment::factory()->create()->refresh();

        $this->assertModelExists($payment);
        $this->assertTrue(Str::isUuid($payment->external_reference));
        $this->assertGreaterThan(0, $payment->amount_cents);
        $this->assertSame('pending', $payment->creation_status);
        $this->assertNull($payment->payment_status);
        $this->assertSame('linked', $payment->customer->status);
        $this->assertTrue($payment->customer->account->is($payment->account));
        $this->assertTrue($payment->customer->client->user->is($payment->account->user));
        $this->assertTrue($payment->account->payments->sole()->is($payment));
        $this->assertTrue($payment->customer->payments->sole()->is($payment));
        $this->assertSame($receipts, DB::table('receipts')->count());
    }

    public function test_factory_accepts_an_existing_account(): void
    {
        $account = AsaasAccount::factory()->create();
        $payment = AsaasPayment::factory()->for($account, 'account')->create();

        $this->assertTrue($payment->account->is($account));
        $this->assertTrue($payment->customer->account->is($account));
    }

    public function test_factory_accepts_an_existing_customer_and_multiple_charges(): void
    {
        $customer = AsaasCustomer::factory()->create();
        $payments = AsaasPayment::factory()->count(2)->for($customer, 'customer')->create();

        $this->assertCount(2, $customer->payments);
        foreach ($payments as $payment) {
            $this->assertModelExists($payment);
            $this->assertTrue($payment->customer->is($customer));
            $this->assertTrue($payment->account->is($customer->account));
            $this->assertNull($payment->external_id);
        }
        $this->assertNotSame($payments[0]->external_reference, $payments[1]->external_reference);
    }

    public function test_parent_factories_create_consistent_payments(): void
    {
        $account = AsaasAccount::factory()->has(AsaasPayment::factory(), 'payments')->create();
        $customer = AsaasCustomer::factory()->has(AsaasPayment::factory(), 'payments')->create();

        $this->assertTrue($account->payments->sole()->customer->account->is($account));
        $this->assertTrue($customer->payments->sole()->account->is($customer->account));
    }

    #[DataProvider('creationStates')]
    public function test_factory_states_keep_creation_separate_from_payment(string $state): void
    {
        $this->freezeSecond();
        $payment = AsaasPayment::factory()->{$state}()->create()->refresh();

        $this->assertSame($state, $payment->creation_status);
        $this->assertInstanceOf(CarbonImmutable::class, $payment->creation_started_at);
        $this->assertTrue($payment->creation_started_at->equalTo(now()));
        if ($state === 'created') {
            $this->assertStringStartsWith('pay_', $payment->external_id);
            $this->assertSame('PENDING', $payment->payment_status);

            return;
        }

        $this->assertNull($payment->external_id);
        $this->assertNull($payment->payment_status);
    }

    /** @return array<string, array{string}> */
    public static function creationStates(): array
    {
        return ['creating' => ['creating'], 'uncertain' => ['uncertain'], 'created' => ['created']];
    }

    public function test_external_payment_id_may_repeat_between_accounts(): void
    {
        $first = AsaasPayment::factory()->created()->create(['external_id' => 'pay_same_id']);
        $second = AsaasPayment::factory()->created()->create(['external_id' => 'pay_same_id']);

        $this->assertNotSame($first->asaas_account_id, $second->asaas_account_id);
        $this->assertModelExists($first);
        $this->assertModelExists($second);
    }

    #[DataProvider('duplicateFields')]
    public function test_operation_and_remote_identifiers_cannot_be_duplicated(string $field): void
    {
        $existing = AsaasPayment::factory()->created()->create();
        $factory = AsaasPayment::factory()->created();
        if ($field === 'external_id') {
            $factory = $factory->for($existing->customer, 'customer');
        }

        $this->expectException(UniqueConstraintViolationException::class);

        $factory->create([$field => $existing->{$field}]);
    }

    /** @return array<string, array{string}> */
    public static function duplicateFields(): array
    {
        return ['operation UUID' => ['external_reference'], 'remote ID in account' => ['external_id']];
    }

    public function test_database_rejects_a_customer_from_another_account(): void
    {
        $customer = AsaasCustomer::factory()->create();
        $account = AsaasAccount::factory()->create();

        $this->expectException(QueryException::class);

        AsaasPayment::factory()->for($customer, 'customer')->for($account, 'account')->create();
    }

    #[DataProvider('protectedParents')]
    public function test_payment_parents_cannot_be_deleted(string $relationship): void
    {
        $payment = AsaasPayment::factory()->create();

        $this->expectException(QueryException::class);

        $payment->{$relationship}->delete();
    }

    /** @return array<string, array{string}> */
    public static function protectedParents(): array
    {
        return ['account' => ['account'], 'customer' => ['customer']];
    }

    public function test_a_customer_with_payments_cannot_be_moved_to_another_account(): void
    {
        $payment = AsaasPayment::factory()->create();
        $account = AsaasAccount::factory()->create();

        $this->expectException(QueryException::class);

        $payment->customer->account()->associate($account)->save();
    }

    public function test_database_rejects_an_unknown_creation_state(): void
    {
        $this->expectException(QueryException::class);

        AsaasPayment::factory()->create(['creation_status' => 'paid']);
    }
}
