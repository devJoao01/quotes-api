<?php

declare(strict_types=1);

namespace Tests\Feature\Materials;

use App\Integrations\Sinpres\Exceptions\SinpresRequestException;
use App\Integrations\Sinpres\Services\SinpresCatalogService;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MaterialSuggestionTest extends TestCase
{
    private MockInterface $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->catalog = $this->mock(SinpresCatalogService::class);
    }

    #[DataProvider('catalogEndpoints')]
    public function test_catalog_endpoints_require_authentication(string $path): void
    {
        $this->catalog->shouldNotReceive('search', 'find', 'units');

        $this->getJson($path)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function catalogEndpoints(): array
    {
        return [
            'suggestions' => ['/api/v1/materials/suggestions'],
            'detail' => ['/api/v1/materials/suggestions/123'],
            'units' => ['/api/v1/materials/units'],
        ];
    }

    public function test_suggestions_normalize_filters_and_expose_only_catalog_fields(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $meta = ['page' => 2, 'per_page' => 2, 'total' => 5, 'total_pages' => 3, 'has_next_page' => true];
        $data = [
            ['code' => 123, 'name' => 'Cimento', 'unit' => 'KG', 'image_url' => null],
            ['code' => 456, 'name' => 'Areia', 'unit' => 'M3', 'image_url' => 'https://catalog.example.test/456.jpg'],
        ];
        $upstream = $data;
        $upstream[0]['price'] = 12.50;
        $upstream[0]['technical_data'] = ['internal' => 'not part of the public catalog'];
        $this->catalog->shouldReceive('search')->once()->with([
            'query' => 'cimento', 'unit' => 'KG/M3', 'per_page' => 2, 'page' => 2,
        ])->andReturn(['data' => $upstream, 'meta' => $meta]);

        $this->getJson('/api/v1/materials/suggestions?'.http_build_query([
            'query' => '  cimento  ', 'unit' => '  kg/m3  ', 'per_page' => 2, 'page' => 2,
            'price' => 100, 'unrelated' => 'ignored',
        ]))->assertOk()->assertExactJson([
            'data' => $data, 'meta' => $meta, 'message' => __('materials.catalog_listed'),
        ]);
    }

    public function test_empty_suggestions_use_default_pagination_and_preserve_unknown_totals(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $meta = ['page' => 1, 'per_page' => 15, 'total' => null, 'total_pages' => null, 'has_next_page' => false];
        $this->catalog->shouldReceive('search')->once()->with([
            'query' => null, 'unit' => null, 'per_page' => 15, 'page' => 1,
        ])->andReturn(['data' => [], 'meta' => $meta]);

        $this->getJson('/api/v1/materials/suggestions')->assertOk()->assertExactJson([
            'data' => [], 'meta' => $meta, 'message' => __('materials.catalog_listed'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected_before_calling_the_catalog(array $filters, string $field): void
    {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldNotReceive('search');

        $this->getJson('/api/v1/materials/suggestions?'.http_build_query($filters))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidFilters(): array
    {
        return [
            'long query' => [['query' => str_repeat('a', 256)], 'query'],
            'array query' => [['query' => ['cimento']], 'query'],
            'long unit' => [['unit' => str_repeat('M', 25)], 'unit'],
            'array unit' => [['unit' => ['M2']], 'unit'],
            'invalid unit characters' => [['unit' => 'M2<script>'], 'unit'],
            'spaces in unit' => [['unit' => 'KG M3'], 'unit'],
            'zero page size' => [['per_page' => 0], 'per_page'],
            'oversized page size' => [['per_page' => 101], 'per_page'],
            'decimal page size' => [['per_page' => '1.5'], 'per_page'],
            'array page size' => [['per_page' => [15]], 'per_page'],
            'zero page' => [['page' => 0], 'page'],
            'negative page' => [['page' => -1], 'page'],
            'oversized page' => [['page' => '2147483648'], 'page'],
            'overflowed page' => [['page' => str_repeat('9', 100)], 'page'],
            'decimal page' => [['page' => '1.5'], 'page'],
            'array page' => [['page' => [1]], 'page'],
        ];
    }

    public function test_filter_limits_and_supported_unit_punctuation_are_accepted(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $query = str_repeat('a', 255);
        $unit = str_repeat('M', 18).'/2.-KG';
        $meta = ['page' => 2147483647, 'per_page' => 100, 'total' => null, 'total_pages' => null, 'has_next_page' => false];
        $this->catalog->shouldReceive('search')->once()->with([
            'query' => $query, 'unit' => $unit, 'per_page' => 100, 'page' => 2147483647,
        ])->andReturn(['data' => [], 'meta' => $meta]);

        $this->getJson('/api/v1/materials/suggestions?'.http_build_query([
            'query' => $query, 'unit' => strtolower($unit), 'per_page' => 100, 'page' => 2147483647,
        ]))->assertOk()->assertJsonPath('meta', $meta);
    }

    public function test_detail_returns_catalog_fields_and_a_null_image(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $data = ['code' => 123, 'name' => 'Cimento', 'unit' => 'KG', 'image_url' => null];
        $this->catalog->shouldReceive('find')->once()->with(123)
            ->andReturn($data + ['price' => 12.50, 'technical_data' => ['private' => true]]);

        $this->getJson('/api/v1/materials/suggestions/123?code=456')->assertOk()->assertExactJson([
            'data' => $data, 'message' => __('materials.catalog_retrieved'),
        ]);
    }

    public function test_missing_material_returns_a_localized_404(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldReceive('find')->once()->with(123)->andReturnNull();

        $this->getJson('/api/v1/materials/suggestions/123')->assertNotFound()->assertExactJson([
            'message' => __('materials.catalog_not_found'),
        ]);
    }

    #[DataProvider('invalidCodes')]
    public function test_invalid_codes_are_rejected_before_casting_or_calling_the_catalog(string $code): void
    {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldNotReceive('find');

        $this->getJson('/api/v1/materials/suggestions/'.$code.'?code=123')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('code');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidCodes(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'decimal' => ['1.5'],
            'exponent' => ['1e3'],
            'non numeric' => ['material'],
            'overflow boundary' => ['9223372036854775808'],
            'overflow rounding boundary' => ['9223372036854775809'],
            'very large code' => [str_repeat('9', 100)],
        ];
    }

    public function test_the_largest_integer_code_is_preserved_exactly(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $data = ['code' => PHP_INT_MAX, 'name' => 'Material', 'unit' => 'UN', 'image_url' => null];
        $this->catalog->shouldReceive('find')->once()->with(PHP_INT_MAX)->andReturn($data);

        $this->getJson('/api/v1/materials/suggestions/'.PHP_INT_MAX)
            ->assertOk()->assertJsonPath('data.code', PHP_INT_MAX);
    }

    public function test_unauthenticated_invalid_code_returns_401_before_validation(): void
    {
        $this->catalog->shouldNotReceive('find');

        $this->getJson('/api/v1/materials/suggestions/9223372036854775808')
            ->assertUnauthorized()->assertJsonMissingPath('errors.code');
    }

    public function test_units_return_a_list_of_strings(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldReceive('units')->once()->andReturn(['KG', 'M2', 'UN']);

        $this->getJson('/api/v1/materials/units')->assertOk()->assertExactJson([
            'data' => ['KG', 'M2', 'UN'], 'message' => __('materials.units_listed'),
        ]);
    }

    public function test_units_allow_an_empty_catalog(): void
    {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldReceive('units')->once()->andReturn([]);

        $this->getJson('/api/v1/materials/units')->assertOk()->assertExactJson([
            'data' => [], 'message' => __('materials.units_listed'),
        ]);
    }

    public function test_the_complete_http_flow_reuses_cached_normalized_suggestions(): void
    {
        $this->forgetMock(SinpresCatalogService::class);
        Sanctum::actingAs(User::factory()->make());
        config(['cache.default' => 'array', 'services.sinpres.cache_ttl' => 300]);
        Http::fake(['api.sinpres.com.br/*' => Http::response([
            'data' => [['code' => 1379, 'description' => 'Cimento', 'unit' => 'KG', 'imageUrl' => null, 'unitPrice' => 1200]],
            'meta' => ['page' => 1, 'limit' => 2, 'total' => 1, 'totalPages' => 1, 'hasNextPage' => false],
        ])]);

        $first = $this->getJson('/api/v1/materials/suggestions?query=cimento&per_page=2')->assertOk();
        $second = $this->getJson('/api/v1/materials/suggestions?query=cimento&per_page=2')->assertOk();

        $first->assertJsonPath('data.0', ['code' => 1379, 'name' => 'Cimento', 'unit' => 'KG', 'image_url' => null]);
        $second->assertExactJson($first->json());
        Http::assertSentCount(1);
    }

    public function test_a_transport_exception_with_an_http_response_is_safely_rendered_as_503(): void
    {
        $this->forgetMock(SinpresCatalogService::class);
        Sanctum::actingAs(User::factory()->make());
        config(['services.sinpres.cache_ttl' => 0]);
        Http::fake(static fn () => throw Http::failedRequest(
            ['error' => 'private-upstream-diagnostic'], 429, ['Retry-After' => '30'],
        ));

        $this->getJson('/api/v1/materials/suggestions?query=cimento')
            ->assertServiceUnavailable()
            ->assertHeader('Retry-After', '30')
            ->assertExactJson(['message' => __('materials.catalog_unavailable')]);
    }

    #[DataProvider('catalogFailures')]
    public function test_catalog_failures_return_503_and_only_forward_indicated_retry_after(
        string $path,
        string $method,
        ?int $status,
        ?int $retryAfter,
    ): void {
        Sanctum::actingAs(User::factory()->make());
        $this->catalog->shouldReceive($method)->once()
            ->andThrow(new SinpresRequestException($status, $retryAfter));

        $response = $this->getJson($path)->assertServiceUnavailable()->assertExactJson([
            'message' => __('materials.catalog_unavailable'),
        ]);

        if ($retryAfter === null) {
            $response->assertHeaderMissing('Retry-After');

            return;
        }

        $response->assertHeader('Retry-After', (string) $retryAfter);
    }

    /**
     * @return array<string, array{string, string, int|null, int|null}>
     */
    public static function catalogFailures(): array
    {
        $cases = [];

        foreach ([
            'search' => '/api/v1/materials/suggestions',
            'find' => '/api/v1/materials/suggestions/123',
            'units' => '/api/v1/materials/units',
        ] as $method => $path) {
            $cases[$method.' connection failure'] = [$path, $method, null, null];
            $cases[$method.' upstream unavailable'] = [$path, $method, 503, null];
            $cases[$method.' rate limited'] = [$path, $method, 429, 60];
        }

        return $cases;
    }
}
