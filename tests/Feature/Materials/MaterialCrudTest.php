<?php

declare(strict_types=1);

namespace Tests\Feature\Materials;

use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Integrations\Storage\Exceptions\FileStorageException;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\Contracts\MaterialsRepositoryContract;
use App\Modules\Materials\Repositories\MaterialsRepository;
use App\Modules\Materials\Services\MaterialsService;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use DateTimeInterface;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class MaterialCrudTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('s3');
        Storage::disk('s3')->buildTemporaryUrlsUsing(
            fn (string $key, DateTimeInterface $expiresAt): string => 'https://storage.example.test/'.$key.'?expires='.$expiresAt->getTimestamp(),
        );
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Materials tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    private function authenticate(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    private function path(Quote $quote, ?QuoteMaterial $material = null): string
    {
        return '/api/v1/quotes/'.$quote->id.'/materials'.($material === null ? '' : '/'.$material->id);
    }

    public function test_all_crud_routes_require_authentication_and_preserve_the_material(): void
    {
        $material = QuoteMaterial::factory()->create()->refresh();
        $path = $this->path($material->quote, $material);
        $attributes = $material->getAttributes();

        $this->getJson($this->path($material->quote))->assertUnauthorized();
        $this->postJson($this->path($material->quote), ['name' => 'Pincel', 'quantity' => 1])->assertUnauthorized();
        $this->getJson($path)->assertUnauthorized();
        $this->patchJson($path, ['quantity' => 2])->assertUnauthorized();
        $this->deleteJson($path)->assertUnauthorized();
        $this->assertSame($attributes, $material->fresh()->getAttributes());
        Storage::disk('s3')->assertEmpty();
    }

    public function test_a_real_token_creates_and_reads_a_material_without_changing_the_quote_or_client(): void
    {
        $user = User::factory()->create();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create()->refresh();
        $quoteAttributes = $quote->getAttributes();
        $clientAttributes = $quote->client->getAttributes();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('materials-crud')->plainTextToken];
        $creation = $this->postJson($this->path($quote), ['name' => '  Pincel  ', 'quantity' => '2.50'], $headers)
            ->assertCreated()->assertJsonPath('message', __('materials.created'))
            ->assertJsonPath('data.name', 'Pincel')->assertJsonPath('data.quantity', '2.50')
            ->assertJsonPath('data.quote_id', $quote->id)->assertJsonPath('data.image_url', null);

        $this->assertSame(['id', 'quote_id', 'name', 'quantity', 'image_url', 'created_at', 'updated_at'], array_keys($creation->json('data')));
        $this->getJson($this->path($quote).'/'.$creation->json('data.id'), $headers)
            ->assertOk()->assertJsonPath('data', $creation->json('data'));
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($clientAttributes, $quote->client->fresh()->getAttributes());
        Storage::disk('s3')->assertEmpty();
    }

    public function test_listing_is_paginated_ordered_searchable_and_scoped_to_the_quote(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $first = QuoteMaterial::factory()->for($quote)->create(['name' => 'Pincel fino']);
        $second = QuoteMaterial::factory()->for($quote)->create(['name' => 'Pincel largo']);
        QuoteMaterial::factory()->for($quote)->create(['name' => 'Tinta']);
        QuoteMaterial::factory()->create(['name' => 'Pincel de outro cliente']);

        $this->getJson($this->path($quote).'?query=pincel&per_page=1&page=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
        $this->getJson($this->path($quote).'?query=pincel&per_page=1&page=2')
            ->assertOk()->assertJsonPath('data.0.id', $second->id);
    }

    public function test_a_quote_can_have_an_empty_optional_materials_list(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->getJson($this->path($quote))->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
    }

    public function test_search_treats_percent_and_underscore_as_literal_characters(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $literal = QuoteMaterial::factory()->for($quote)->create(['name' => 'Tinta 100%_A']);
        QuoteMaterial::factory()->for($quote)->create(['name' => 'Tinta 100XXA']);

        $this->getJson($this->path($quote).'?'.http_build_query(['query' => '100%_A']))
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $literal->id);
    }

    public function test_an_empty_patch_or_false_removal_flag_is_a_no_op(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $attributes = $material->getAttributes();
        $this->travel(1)->hours();

        $this->patchJson($this->path($material->quote, $material), [])->assertOk();
        $this->patchJson($this->path($material->quote, $material), ['remove_image' => false])->assertOk();
        $this->assertSame($attributes, $material->fresh()->getAttributes());
    }

    public function test_image_upload_is_private_and_only_its_key_is_persisted(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $file = UploadedFile::fake()->image('pincel.png');
        $response = $this->postJson($this->path($quote), ['name' => 'Pincel', 'quantity' => 1, 'image' => $file])->assertCreated();
        $material = QuoteMaterial::query()->findOrFail($response->json('data.id'));

        $this->assertStringStartsWith('materials/'.$quote->id.'/', $material->image_key);
        $this->assertNotSame('materials/'.$quote->id.'/pincel.png', $material->image_key);
        Storage::disk('s3')->assertExists($material->image_key);
        $this->assertSame('private', Storage::disk('s3')->getVisibility($material->image_key));
        $this->assertSame($file->getContent(), Storage::disk('s3')->get($material->image_key));
        $this->assertSame('https://storage.example.test/'.$material->image_key.'?expires='.now()->addMinutes(10)->getTimestamp(), $response->json('data.image_url'));
        $response->assertHeader('Cache-Control', 'no-store, private');
        $this->assertArrayNotHasKey('image_key', $response->json('data'));
    }

    public function test_patch_preserves_an_omitted_image_and_updates_only_the_allowed_fields(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create();
        Storage::disk('s3')->put($material->image_key, 'old image');
        $this->patchJson($this->path($material->quote, $material), ['quantity' => 3])
            ->assertOk()->assertJsonPath('data.quantity', '3.00')->assertJsonPath('data.name', $material->name);
        $this->assertSame($material->image_key, $material->fresh()->image_key);
        Storage::disk('s3')->assertExists($material->image_key);
    }

    public function test_image_replacement_commits_the_new_key_before_deleting_the_old_object(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create();
        $oldKey = $material->image_key;
        Storage::disk('s3')->put($oldKey, 'old image');
        $this->postJson($this->path($material->quote, $material), [
            '_method' => 'PATCH', 'image' => UploadedFile::fake()->image('new.png'),
        ])->assertOk();

        $material->refresh();
        $this->assertNotSame($oldKey, $material->image_key);
        Storage::disk('s3')->assertExists($material->image_key);
        Storage::disk('s3')->assertMissing($oldKey);
        $this->assertCount(1, Storage::disk('s3')->allFiles());
    }

    public function test_explicit_image_removal_keeps_the_material_and_deletes_the_object(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create();
        Storage::disk('s3')->put($material->image_key, 'old image');
        $this->patchJson($this->path($material->quote, $material), ['remove_image' => true])
            ->assertOk()->assertJsonPath('data.image_url', null);
        $this->assertNull($material->fresh()->image_key);
        Storage::disk('s3')->assertEmpty();
    }

    public function test_deleting_a_material_also_removes_its_image_without_deleting_the_quote(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create();
        Storage::disk('s3')->put($material->image_key, 'old image');
        $path = $this->path($material->quote, $material);

        $this->deleteJson($path)->assertOk()->assertExactJson(['message' => __('materials.deleted')]);
        $this->assertModelMissing($material);
        $this->assertModelExists($material->quote);
        $this->getJson($path)->assertNotFound()->assertExactJson(['message' => __('materials.not_found')]);
        $this->deleteJson($path)->assertNotFound();
        Storage::disk('s3')->assertEmpty();
    }

    public function test_another_quotes_material_cannot_be_read_updated_or_deleted(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $attributes = $material->getAttributes();
        $path = $this->path($quote, $material);
        $this->getJson($path)->assertNotFound();
        $this->patchJson($path, ['quantity' => 99])->assertNotFound();
        $this->deleteJson($path)->assertNotFound();
        $this->assertSame($attributes, $material->fresh()->getAttributes());
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_does_not_persist_a_material(array $data, string $field): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->postJson($this->path($quote), $data)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, $quote->materials()->count());
        Storage::disk('s3')->assertEmpty();
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidInputs(): array
    {
        return [
            'missing name' => [['quantity' => 1], 'name'],
            'blank name' => [['name' => '  ', 'quantity' => 1], 'name'],
            'long name' => [['name' => str_repeat('a', 256), 'quantity' => 1], 'name'],
            'missing quantity' => [['name' => 'Pincel'], 'quantity'],
            'null quantity' => [['name' => 'Pincel', 'quantity' => null], 'quantity'],
            'zero quantity' => [['name' => 'Pincel', 'quantity' => 0], 'quantity'],
            'negative quantity' => [['name' => 'Pincel', 'quantity' => -1], 'quantity'],
            'excess precision' => [['name' => 'Pincel', 'quantity' => '1.234'], 'quantity'],
            'quantity overflow' => [['name' => 'Pincel', 'quantity' => '100000000.00'], 'quantity'],
            'non numeric quantity' => [['name' => 'Pincel', 'quantity' => 'dois'], 'quantity'],
            'scientific quantity' => [['name' => 'Pincel', 'quantity' => '1e2'], 'quantity'],
            'external image URL' => [['name' => 'Pincel', 'quantity' => 1, 'image' => 'https://example.test/a.jpg'], 'image'],
            'client assigned key' => [['name' => 'Pincel', 'quantity' => 1, 'image_key' => 'someone-else.png'], 'image_key'],
            'reassigned quote' => [['name' => 'Pincel', 'quantity' => 1, 'quote_id' => 1], 'quote_id'],
        ];
    }

    #[DataProvider('validQuantities')]
    public function test_quantity_boundaries_are_persisted_without_rounding(string $quantity): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->postJson($this->path($quote), ['name' => 'Material', 'quantity' => $quantity])
            ->assertCreated()->assertJsonPath('data.quantity', $quantity);
        $this->assertSame($quantity, $quote->materials()->firstOrFail()->quantity);
    }

    public static function validQuantities(): array
    {
        return [['0.01'], ['1.00'], ['2.50'], ['99999999.99']];
    }

    public function test_image_validation_rejects_non_images_svg_excess_size_and_excess_dimensions(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        foreach ([
            UploadedFile::fake()->create('document.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->createWithContent('image.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            UploadedFile::fake()->image('large.png')->size(2049),
            UploadedFile::fake()->image('wide.png', 4097, 1),
        ] as $file) {
            $this->postJson($this->path($quote), ['name' => 'Pincel', 'quantity' => 1, 'image' => $file])
                ->assertUnprocessable()->assertJsonValidationErrors('image');
        }
        $this->assertSame(0, $quote->materials()->count());
        Storage::disk('s3')->assertEmpty();
    }

    public function test_patch_rejects_nulls_reassignment_and_conflicting_image_actions(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $path = $this->path($material->quote, $material);
        foreach (['name' => null, 'quantity' => null, 'quote_id' => 1, 'image_key' => 'foreign-key', 'remove_image' => 'yes'] as $field => $value) {
            $this->patchJson($path, [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->postJson($path, ['_method' => 'PATCH', 'image' => UploadedFile::fake()->image('a.png'), 'remove_image' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        Storage::disk('s3')->assertEmpty();
    }

    public function test_invalid_pagination_is_rejected_before_querying_materials(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        foreach (['per_page=0' => 'per_page', 'per_page=101' => 'per_page', 'page=0' => 'page', 'page=2147483648' => 'page', 'query[]=x' => 'query'] as $query => $field) {
            $this->getJson($this->path($quote).'?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_missing_and_overflow_identifiers_return_safe_not_found_responses(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        foreach (['0', '9223372036854775807', '9223372036854775808'] as $id) {
            $this->getJson($this->path($quote).'/'.$id)->assertNotFound()->assertExactJson(['message' => __('materials.not_found')]);
        }
        $this->postJson('/api/v1/quotes/9223372036854775808/materials', ['name' => 'Pincel', 'quantity' => 1])
            ->assertNotFound()->assertExactJson(['message' => __('quotes.not_found')]);
    }

    public function test_storage_failure_does_not_persist_a_row_or_expose_provider_details(): void
    {
        $user = $this->authenticate();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $storage = Mockery::mock(FileStorageContract::class);
        $storage->shouldReceive('store')->once()->andThrow(new FileStorageException('store'));
        $this->app->instance(FileStorageContract::class, $storage);

        $this->postJson($this->path($quote), ['name' => 'Pincel', 'quantity' => 1, 'image' => UploadedFile::fake()->image('a.png')])
            ->assertStatus(503)->assertExactJson(['message' => __('materials.storage_unavailable')]);
        $this->assertSame(0, $quote->materials()->count());
    }

    public function test_a_database_failure_after_upload_rolls_back_and_removes_the_new_object(): void
    {
        $quote = Quote::factory()->create();
        $repository = Mockery::mock(MaterialsRepository::class)->makePartial();
        $repository->shouldReceive('create')->once()->andReturnUsing(function (Quote $quote, array $data): never {
            $quote->materials()->create($data);
            throw new RuntimeException('Simulated database failure.');
        });
        $this->app->instance(MaterialsRepositoryContract::class, $repository);

        try {
            $this->app->make(MaterialsService::class)->create($quote, ['name' => 'Pincel', 'quantity' => 1, 'image' => UploadedFile::fake()->image('a.png')]);
            $this->fail('Expected the database failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated database failure.', $exception->getMessage());
        }
        $this->assertSame(0, $quote->materials()->count());
        Storage::disk('s3')->assertEmpty();
    }

    public function test_a_failed_upload_during_replacement_preserves_the_existing_material(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create()->refresh();
        $attributes = $material->getAttributes();
        Storage::disk('s3')->put($material->image_key, 'old image');
        $storage = Mockery::mock(FileStorageContract::class);
        $storage->shouldReceive('store')->once()->andThrow(new FileStorageException('store'));
        $this->app->instance(FileStorageContract::class, $storage);

        $this->postJson($this->path($material->quote, $material), [
            '_method' => 'PATCH', 'image' => UploadedFile::fake()->image('new.png'),
        ])->assertStatus(503);
        $this->assertSame($attributes, $material->fresh()->getAttributes());
        Storage::disk('s3')->assertExists($material->image_key);
    }

    public function test_a_database_failure_during_deletion_preserves_the_record_and_image(): void
    {
        $material = QuoteMaterial::factory()->withImage()->create();
        Storage::disk('s3')->put($material->image_key, 'old image');
        $repository = Mockery::mock(MaterialsRepository::class)->makePartial();
        $repository->shouldReceive('delete')->once()->andReturnUsing(function (QuoteMaterial $material): never {
            $material->delete();
            throw new RuntimeException('Simulated database failure.');
        });
        $this->app->instance(MaterialsRepositoryContract::class, $repository);

        try {
            $this->app->make(MaterialsService::class)->destroy($material->quote, $material);
            $this->fail('Expected the database failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated database failure.', $exception->getMessage());
        }
        $this->assertModelExists($material);
        Storage::disk('s3')->assertExists($material->image_key);
    }

    public function test_failed_image_replacement_preserves_the_old_record_and_object(): void
    {
        $material = QuoteMaterial::factory()->withImage()->create();
        $oldKey = $material->image_key;
        Storage::disk('s3')->put($oldKey, 'old image');
        $repository = Mockery::mock(MaterialsRepository::class)->makePartial();
        $repository->shouldReceive('update')->once()->andReturnUsing(function (QuoteMaterial $material, array $data): never {
            $material->update($data);
            throw new RuntimeException('Simulated database failure.');
        });
        $this->app->instance(MaterialsRepositoryContract::class, $repository);

        try {
            $this->app->make(MaterialsService::class)->update($material->quote, $material, ['image' => UploadedFile::fake()->image('new.png')]);
            $this->fail('Expected the database failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated database failure.', $exception->getMessage());
        }
        $this->assertSame($oldKey, $material->fresh()->image_key);
        $this->assertSame([$oldKey], Storage::disk('s3')->allFiles());
    }

    public function test_cleanup_failure_is_reported_without_turning_a_committed_deletion_into_an_error(): void
    {
        $user = $this->authenticate();
        $material = QuoteMaterial::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->withImage()->create();
        $storage = Mockery::mock(FileStorageContract::class);
        $storage->shouldReceive('delete')->with($material->image_key)->once()->andThrow(new FileStorageException('delete'));
        $this->app->instance(FileStorageContract::class, $storage);
        Exceptions::fake();
        Log::spy();

        $this->deleteJson($this->path($material->quote, $material))->assertOk();
        $this->assertModelMissing($material);
        Exceptions::assertReported(FileStorageException::class);
        Log::shouldHaveReceived('warning')->once()->with('materials.image_cleanup_failed', ['image_key' => $material->image_key]);
    }

    public function test_material_crud_does_not_change_the_approved_quote_workflow(): void
    {
        $user = $this->authenticate();
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->approved()->create()->refresh();
        $quote = $version->quote;
        $attributes = $version->getAttributes();
        $response = $this->postJson($this->path($quote), ['name' => 'Pincel', 'quantity' => 2])->assertCreated();
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->deleteJson($this->path($quote).'/'.$response->json('data.id'))->assertOk();
    }
}
