<?php

namespace Tests\Feature\Database;

use App\Modules\Clients\Models\Client;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Fiscal\Models\FiscalInvoice;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteCancellation;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceQuotesSchemaTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Schema tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_user_table_keeps_the_default_laravel_columns(): void
    {
        $this->assertSame([
            'id', 'name', 'email', 'email_verified_at', 'password',
            'remember_token', 'created_at', 'updated_at',
        ], Schema::getColumnListing('users'));
    }

    public function test_removed_fields_and_refunds_are_not_created(): void
    {
        $this->assertFalse(Schema::hasTable('refunds'));
        $this->assertFalse(Schema::hasColumn('clients', 'notes'));
        $this->assertFalse(Schema::hasColumn('quote_versions', 'deadline'));
        $this->assertEqualsCanonicalizing([
            'id', 'quote_version_id', 'description', 'position', 'created_at', 'updated_at',
        ], Schema::getColumnListing('quote_items'));
        $this->assertEqualsCanonicalizing([
            'id', 'quote_id', 'name', 'description', 'image_key', 'created_at', 'updated_at',
        ], Schema::getColumnListing('quote_materials'));
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    #[DataProvider('moduleModels')]
    public function test_module_factories_create_persisted_models(string $modelClass): void
    {
        $model = $modelClass::factory()->create();

        $this->assertInstanceOf($modelClass, $model);
        $this->assertTrue($model->exists);
        $this->assertNotNull($model->fresh());
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function moduleModels(): array
    {
        return [
            'client' => [Client::class],
            'quote' => [Quote::class],
            'quote version' => [QuoteVersion::class],
            'quote item' => [QuoteItem::class],
            'quote material' => [QuoteMaterial::class],
            'quote cancellation' => [QuoteCancellation::class],
            'receipt' => [Receipt::class],
            'expense' => [Expense::class],
            'fiscal invoice' => [FiscalInvoice::class],
        ];
    }

    public function test_models_persist_relations_and_casts_without_external_services(): void
    {
        $client = Client::factory()->create();
        $quote = Quote::factory()->for($client, 'client')->create();
        $version = QuoteVersion::factory()->for($quote, 'quote')->create([
            'total_cents' => 150000,
            'client_snapshot' => ['name' => $client->name, 'email' => $client->email],
            'approval_token_hash' => hash('sha256', 'test-approval-link'),
        ]);
        $item = QuoteItem::factory()->for($version, 'quoteVersion')->create();
        $material = QuoteMaterial::factory()->for($quote, 'quote')->create([
            'image_key' => 'materials/test-material.jpg',
        ]);
        $receipt = Receipt::factory()->for($quote, 'quote')->create(['amount_cents' => 100000]);
        $expense = Expense::factory()->for($quote, 'quote')->create(['amount_cents' => 25000]);
        $cancellation = QuoteCancellation::factory()->for($quote, 'quote')->create();
        $invoice = FiscalInvoice::factory()->for($version, 'quoteVersion')->create([
            'amount_cents' => 150000,
            'request_snapshot' => ['description' => 'Test service', 'servicesAmount' => 1500],
        ]);

        $quote->approvedVersion()->associate($version);
        $quote->save();

        $this->assertTrue($client->quotes->first()->is($quote));
        $this->assertTrue($quote->fresh()->approvedVersion->is($version));
        $this->assertTrue($quote->versions->first()->is($version));
        $this->assertTrue($version->items->first()->is($item));
        $this->assertTrue($quote->materials->first()->is($material));
        $this->assertTrue($quote->receipts->first()->is($receipt));
        $this->assertTrue($quote->expenses->first()->is($expense));
        $this->assertTrue($quote->cancellation->is($cancellation));
        $this->assertTrue($version->fiscalInvoices->first()->is($invoice));
        $this->assertTrue($item->quoteVersion->is($version));
        $this->assertTrue($material->quote->is($quote));
        $this->assertTrue($receipt->quote->is($quote));
        $this->assertTrue($expense->quote->is($quote));
        $this->assertTrue($cancellation->quote->is($quote));
        $this->assertTrue($invoice->quoteVersion->is($version));
        $this->assertSame(150000, $version->fresh()->total_cents);
        $this->assertSame(100000, $receipt->fresh()->amount_cents);
        $clientSnapshot = $version->fresh()->client_snapshot;
        $requestSnapshot = $invoice->fresh()->request_snapshot;

        $this->assertCount(2, $clientSnapshot);
        $this->assertSame($client->name, $clientSnapshot['name']);
        $this->assertSame($client->email, $clientSnapshot['email']);
        $this->assertCount(2, $requestSnapshot);
        $this->assertSame('Test service', $requestSnapshot['description']);
        $this->assertSame(1500, $requestSnapshot['servicesAmount']);
        $this->assertSame('materials/test-material.jpg', $material->fresh()->image_key);
        $this->assertInstanceOf(CarbonInterface::class, $receipt->fresh()->received_at);
        $this->assertInstanceOf(CarbonInterface::class, $expense->fresh()->paid_at);
        $this->assertArrayNotHasKey('approval_token_hash', $version->toArray());
    }

    public function test_a_new_quote_version_keeps_existing_receipts(): void
    {
        $quote = Quote::factory()->create();
        $original = QuoteVersion::factory()->for($quote, 'quote')->create([
            'version_number' => 1,
            'total_cents' => 150000,
        ]);
        $quote->approvedVersion()->associate($original);
        $quote->save();
        $receipt = Receipt::factory()->for($quote, 'quote')->create(['amount_cents' => 100000]);
        $revision = QuoteVersion::factory()->for($quote, 'quote')->create([
            'version_number' => 2,
            'total_cents' => 200000,
            'change_reason' => 'Additional services requested.',
        ]);

        $this->assertTrue($quote->fresh()->approvedVersion->is($original));

        $quote->approvedVersion()->associate($revision);
        $quote->save();

        $this->assertSame(2, $quote->versions()->count());
        $this->assertSame(1, $quote->receipts()->count());
        $this->assertTrue($quote->receipts->first()->is($receipt));
        $this->assertSame(100000, $receipt->fresh()->amount_cents);
        $this->assertSame(200000, $quote->fresh()->approvedVersion->total_cents);
    }

    public function test_approved_version_must_belong_to_the_same_quote(): void
    {
        $quote = Quote::factory()->create();
        $otherVersion = QuoteVersion::factory()->create();

        $this->expectException(QueryException::class);

        $quote->approvedVersion()->associate($otherVersion);
        $quote->save();
    }

    public function test_version_number_is_unique_within_each_quote(): void
    {
        $version = QuoteVersion::factory()->create(['version_number' => 1]);

        $this->expectException(QueryException::class);

        QuoteVersion::factory()->create(['quote_id' => $version->quote_id, 'version_number' => 1]);
    }

    public function test_clients_with_quotes_cannot_be_deleted(): void
    {
        $quote = Quote::factory()->create();

        $this->expectException(QueryException::class);

        $quote->client->delete();
    }

    public function test_quotes_with_receipts_cannot_be_deleted(): void
    {
        $receipt = Receipt::factory()->create();

        $this->expectException(QueryException::class);

        $receipt->quote->delete();
    }

    public function test_an_expense_can_exist_without_a_quote(): void
    {
        $expense = Expense::factory()->create(['quote_id' => null]);

        $this->assertNull($expense->fresh()->quote);
    }

    public function test_each_quote_has_at_most_one_cancellation(): void
    {
        $cancellation = QuoteCancellation::factory()->create();

        $this->expectException(QueryException::class);

        QuoteCancellation::factory()->create(['quote_id' => $cancellation->quote_id]);
    }

    public function test_fiscal_request_keys_cannot_be_duplicated(): void
    {
        $invoice = FiscalInvoice::factory()->create();

        $this->expectException(QueryException::class);

        FiscalInvoice::factory()->create(['request_key' => $invoice->request_key]);
    }

    public function test_external_invoice_ids_are_unique_per_provider_and_environment(): void
    {
        FiscalInvoice::factory()->create([
            'provider' => 'nfe_io', 'environment' => 'development', 'external_id' => 'test-invoice-id',
        ]);
        FiscalInvoice::factory()->create([
            'provider' => 'nfe_io', 'environment' => 'production', 'external_id' => 'test-invoice-id',
        ]);

        $this->expectException(QueryException::class);

        FiscalInvoice::factory()->create([
            'provider' => 'nfe_io', 'environment' => 'development', 'external_id' => 'test-invoice-id',
        ]);
    }
}
