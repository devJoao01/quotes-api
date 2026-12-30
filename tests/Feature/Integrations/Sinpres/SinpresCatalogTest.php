<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Sinpres;

use App\Integrations\Sinpres\Adapters\SinpresClient;
use App\Integrations\Sinpres\Contracts\SinpresClientContract;
use App\Integrations\Sinpres\Exceptions\SinpresRequestException;
use App\Integrations\Sinpres\Services\SinpresCatalogService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SinpresCatalogTest extends TestCase
{
    private const string BASE_URL = 'https://api.sinpres.com.br';

    private const string ITEMS_URL = self::BASE_URL.'/api/v1/sectors/civil-construction/items';

    private const string UNITS_URL = self::BASE_URL.'/api/v1/sectors/civil-construction/units';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'services.sinpres.base_url' => self::BASE_URL,
            'services.sinpres.connect_timeout' => 5,
            'services.sinpres.timeout' => 15,
            'services.sinpres.cache_ttl' => 300,
        ]);
        Cache::store('array')->flush();
        Http::preventStrayRequests();
    }

    public function test_contract_resolves_adapter_and_search_maps_filters_pagination_and_items(): void
    {
        Http::fake([self::ITEMS_URL.'*' => Http::response($this->searchPayload())]);
        $client = $this->app->make(SinpresClientContract::class);

        $this->assertInstanceOf(SinpresClient::class, $client);
        $this->assertSame([
            'data' => [$this->normalizedItem()],
            'meta' => ['page' => 2, 'per_page' => 10, 'total' => 25, 'total_pages' => 3, 'has_next_page' => true],
        ], $client->search(['query' => 'cimento', 'unit' => 'KG', 'page' => 2, 'per_page' => 10]));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::ITEMS_URL.'?search=cimento&unit=KG&page=2&limit=10'
            && $request->hasHeader('Accept', 'application/json'));
        Http::assertSentCount(1);
    }

    public function test_search_defaults_and_canonical_filters_share_cache_and_preserve_zero_query(): void
    {
        Http::fake([self::ITEMS_URL.'*' => Http::response($this->searchPayload())]);
        $catalog = $this->app->make(SinpresCatalogService::class);

        $defaults = $catalog->search([]);
        $this->assertSame($defaults, $catalog->search(['query' => '  ', 'unit' => null, 'page' => '1', 'per_page' => '15']));
        $canonical = $catalog->search(['query' => ' 0 ', 'unit' => ' kg ', 'page' => '2', 'per_page' => '10']);
        $this->assertSame($canonical, $catalog->search(['per_page' => 10, 'page' => 2, 'unit' => 'KG', 'query' => '0']));

        Http::assertSent(fn (Request $request): bool => $request->url() === self::ITEMS_URL.'?page=1&limit=15');
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ITEMS_URL.'?search=0&unit=KG&page=2&limit=10');
        Http::assertSentCount(2);
    }

    public function test_detail_uses_exact_url_and_excludes_upstream_price_fields(): void
    {
        Http::fake([self::ITEMS_URL.'/123' => Http::response(['data' => $this->upstreamItem()])]);

        $this->assertSame($this->normalizedItem(), $this->app->make(SinpresClientContract::class)->find(123));

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === self::ITEMS_URL.'/123');
        Http::assertSentCount(1);
    }

    /** @param list<string> $upstream @param list<string> $expected */
    #[DataProvider('unitLists')]
    public function test_units_use_exact_url_and_return_a_deduplicated_list(array $upstream, array $expected): void
    {
        Http::fake([self::UNITS_URL => Http::response(['data' => $upstream])]);

        $this->assertSame($expected, $this->app->make(SinpresClientContract::class)->units());

        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->url() === self::UNITS_URL);
        Http::assertSentCount(1);
    }

    /** @return array<string, array{list<string>, list<string>}> */
    public static function unitLists(): array
    {
        return [
            'empty list' => [[], []],
            'unique units' => [['KG', 'M2', 'UN', 'M3/H', 'KG.M', 'UN-DIA'], ['KG', 'M2', 'UN', 'M3/H', 'KG.M', 'UN-DIA']],
            'duplicates' => [['KG', 'M2', 'KG'], ['KG', 'M2']],
            'numeric strings remain distinct' => [['0', '00', '0'], ['0', '00']],
        ];
    }

    #[DataProvider('imageUrls')]
    public function test_image_urls_are_normalized_in_search_and_detail(mixed $url, ?string $expected): void
    {
        $item = array_replace($this->upstreamItem(), ['imageUrl' => $url]);
        $search = $this->searchPayload();
        $search['data'] = [$item];
        Http::fake([
            self::ITEMS_URL.'/123' => Http::response(['data' => $item]),
            self::ITEMS_URL.'?*' => Http::response($search),
        ]);
        $client = $this->app->make(SinpresClientContract::class);

        $this->assertSame($expected, $client->search([])['data'][0]['image_url']);
        $this->assertSame($expected, $client->find(123)['image_url']);
        Http::assertSentCount(2);
    }

    /** @return array<string, array{mixed, string|null}> */
    public static function imageUrls(): array
    {
        return [
            'https image' => ['https://images.example.test/cimento.png', 'https://images.example.test/cimento.png'],
            'missing image' => [null, null],
            'http image' => ['http://images.example.test/cimento.png', null],
            'relative image' => ['/cimento.png', null],
            'userinfo' => ['https://user:password@images.example.test/cimento.png', null],
            'username only' => ['https://user@images.example.test/cimento.png', null],
            'invalid string' => ['not a URL', null],
            'wrong type' => [42, null],
        ];
    }

    public function test_detail_not_found_returns_null_and_is_not_cached(): void
    {
        Http::fake([self::ITEMS_URL.'/123' => Http::sequence()
            ->push(['message' => 'not found'], 404)
            ->push(['data' => $this->upstreamItem()])]);
        $catalog = $this->app->make(SinpresCatalogService::class);

        $this->assertNull($catalog->find(123));
        $this->assertSame($this->normalizedItem(), $catalog->find(123));
        $this->assertSame($this->normalizedItem(), $catalog->find(123));
        Http::assertSentCount(2);
    }

    #[DataProvider('failedResponses')]
    public function test_http_errors_are_safe_and_retry_after_is_only_a_bounded_integer_on_429(string $operation, int $status, ?string $retryHeader, ?int $expectedRetry): void
    {
        $headers = $retryHeader === null ? [] : ['Retry-After' => $retryHeader];
        Http::fake([self::BASE_URL.'/*' => Http::response(['message' => 'fake-upstream-sensitive-message'], $status, $headers)]);

        try {
            $this->callCatalog($operation);
            $this->fail('Expected a SINPRES integration exception.');
        } catch (SinpresRequestException $exception) {
            $this->assertSafeException($exception, $status, $expectedRetry);
        }

        Http::assertSentCount(1);
    }

    /** @return array<string, array{string, int, string|null, int|null}> */
    public static function failedResponses(): array
    {
        return [
            'search 404 is a failure' => ['search', 404, null, null],
            'units 404 is a failure' => ['units', 404, null, null],
            'search server failure' => ['search', 500, '30', null],
            'detail server failure' => ['find', 500, null, null],
            'units server failure' => ['units', 500, null, null],
            'redirect' => ['search', 302, null, null],
            'rate limit' => ['search', 429, '30', 30],
            'minimum retry' => ['find', 429, '1', 1],
            'maximum retry' => ['units', 429, '3600', 3600],
            'missing retry' => ['search', 429, null, null],
            'zero retry' => ['search', 429, '0', null],
            'negative retry' => ['search', 429, '-1', null],
            'excessive retry' => ['search', 429, '3601', null],
            'fractional retry' => ['search', 429, '1.5', null],
            'HTTP date retry' => ['search', 429, 'Wed, 21 Oct 2015 07:28:00 GMT', null],
        ];
    }

    #[DataProvider('operations')]
    public function test_connection_failures_are_safe_and_not_retried(string $operation): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection('fake-upstream-sensitive-message');
        });

        try {
            $this->callCatalog($operation);
            $this->fail('Expected a SINPRES connection exception.');
        } catch (SinpresRequestException $exception) {
            $this->assertSafeException($exception, null);
        }

        $this->assertSame(1, $attempts);
    }

    #[DataProvider('invalidPayloads')]
    public function test_malformed_json_and_invalid_schemas_raise_safe_exceptions(string $operation, mixed $body, ?int $expectedStatus): void
    {
        Http::fake([self::BASE_URL.'/*' => Http::response($body, 200, ['Content-Type' => 'application/json'])]);

        try {
            $this->callCatalog($operation);
            $this->fail('Expected an invalid SINPRES response exception.');
        } catch (SinpresRequestException $exception) {
            $this->assertSafeException($exception, $expectedStatus);
        }

        Http::assertSentCount(1);
    }

    /** @return array<string, array{string, mixed, int|null}> */
    public static function invalidPayloads(): array
    {
        $meta = ['page' => 1, 'limit' => 15, 'total' => 1, 'totalPages' => 1, 'hasNextPage' => false];

        return [
            'search malformed JSON' => ['search', '{invalid-json', 200],
            'detail malformed JSON' => ['find', '{invalid-json', null],
            'units malformed JSON' => ['units', '{invalid-json', 200],
            'missing pagination' => ['search', ['data' => []], 200],
            'invalid page type' => ['search', ['data' => [], 'meta' => array_replace($meta, ['page' => '1'])], 200],
            'non-list items' => ['search', ['data' => ['item' => []], 'meta' => $meta], 200],
            'zero page' => ['search', ['data' => [], 'meta' => array_replace($meta, ['page' => 0])], 200],
            'excessive limit' => ['search', ['data' => [], 'meta' => array_replace($meta, ['limit' => 101])], 200],
            'string total' => ['search', ['data' => [], 'meta' => array_replace($meta, ['total' => '1'])], 200],
            'negative total' => ['search', ['data' => [], 'meta' => array_replace($meta, ['total' => -1])], 200],
            'missing total' => ['search', ['data' => [], 'meta' => array_diff_key($meta, ['total' => true])], 200],
            'missing total pages' => ['search', ['data' => [], 'meta' => array_diff_key($meta, ['totalPages' => true])], 200],
            'invalid next page type' => ['search', ['data' => [], 'meta' => array_replace($meta, ['hasNextPage' => 'false'])], 200],
            'invalid item' => ['search', ['data' => [['code' => '123']], 'meta' => $meta], null],
            'invalid detail' => ['find', ['data' => ['code' => 123, 'description' => '', 'unit' => 'KG']], null],
            'whitespace description' => ['find', ['data' => ['code' => 123, 'description' => '   ', 'unit' => 'KG']], null],
            'zero item code' => ['find', ['data' => ['code' => 0, 'description' => 'Cimento', 'unit' => 'KG']], null],
            'mismatched detail code' => ['find', ['data' => ['code' => 456, 'description' => 'Cimento', 'unit' => 'KG']], 200],
            'units not a list' => ['units', ['data' => ['unit' => 'KG']], 200],
            'non-string unit' => ['units', ['data' => [123]], 200],
            'invalid unit characters' => ['units', ['data' => ['<script>']], 200],
        ];
    }

    public function test_empty_results_accept_nullable_counts_and_false_next_page(): void
    {
        Http::fake([self::ITEMS_URL.'*' => Http::response([
            'data' => [],
            'meta' => ['page' => 1, 'limit' => 15, 'total' => null, 'totalPages' => null, 'hasNextPage' => false],
        ])]);

        $this->assertSame([
            'data' => [],
            'meta' => ['page' => 1, 'per_page' => 15, 'total' => null, 'total_pages' => null, 'has_next_page' => false],
        ], $this->app->make(SinpresClientContract::class)->search([]));
        Http::assertSentCount(1);
    }

    #[DataProvider('operations')]
    public function test_successful_operations_are_cached_until_the_300_second_ttl_expires(string $operation): void
    {
        $this->freezeTime();
        Http::fake([self::BASE_URL.'/*' => Http::response($this->payloadFor($operation))]);

        $first = $this->callCatalog($operation);
        $this->assertSame($first, $this->callCatalog($operation));
        $this->travel(299)->seconds();
        $this->assertSame($first, $this->callCatalog($operation));
        Http::assertSentCount(1);

        $this->travel(2)->seconds();
        $this->assertSame($first, $this->callCatalog($operation));
        Http::assertSentCount(2);
    }

    public function test_search_cache_separates_each_filter_and_detail_codes(): void
    {
        Http::fake([
            self::ITEMS_URL.'/123' => Http::response(['data' => $this->upstreamItem()]),
            self::ITEMS_URL.'/456' => Http::response(['data' => array_replace($this->upstreamItem(), ['code' => 456])]),
            self::ITEMS_URL.'?*' => Http::response($this->searchPayload()),
        ]);
        $catalog = $this->app->make(SinpresCatalogService::class);
        $filters = [[], ['query' => 'cimento'], ['unit' => 'KG'], ['page' => 2], ['per_page' => 10]];

        foreach ($filters as $filter) {
            $this->assertSame($catalog->search($filter), $catalog->search($filter));
        }

        $this->assertSame(123, $catalog->find(123)['code']);
        $this->assertSame(456, $catalog->find(456)['code']);
        $this->assertSame(123, $catalog->find(123)['code']);
        Http::assertSentCount(7);
    }

    #[DataProvider('operations')]
    public function test_cache_is_scoped_to_the_configured_base_url(string $operation): void
    {
        Http::fake([
            self::BASE_URL.'/*' => Http::response($this->payloadFor($operation)),
            'https://mirror.example.test/*' => Http::response($this->payloadFor($operation)),
        ]);

        $first = $this->callCatalog($operation);
        config(['services.sinpres.base_url' => 'https://mirror.example.test']);
        $this->assertSame($first, $this->callCatalog($operation));
        config(['services.sinpres.base_url' => self::BASE_URL]);
        $this->assertSame($first, $this->callCatalog($operation));

        $suffix = match ($operation) {
            'search' => '/items?page=1&limit=15',
            'find' => '/items/123',
            'units' => '/units',
        };
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://mirror.example.test/api/v1/sectors/civil-construction'.$suffix);
        Http::assertSentCount(2);
    }

    #[DataProvider('operations')]
    public function test_zero_cache_ttl_bypasses_cache(string $operation): void
    {
        config(['services.sinpres.cache_ttl' => 0]);
        Http::fake([self::BASE_URL.'/*' => Http::response($this->payloadFor($operation))]);

        $this->assertSame($this->callCatalog($operation), $this->callCatalog($operation));
        Http::assertSentCount(2);
    }

    #[DataProvider('operations')]
    public function test_failed_operations_are_not_cached_and_recovery_is_cached(string $operation): void
    {
        Http::fake([self::BASE_URL.'/*' => Http::sequence()
            ->push(['message' => 'fake-upstream-sensitive-message'], 500)
            ->push($this->payloadFor($operation))]);

        try {
            $this->callCatalog($operation);
            $this->fail('Expected a SINPRES failure before recovery.');
        } catch (SinpresRequestException $exception) {
            $this->assertSafeException($exception, 500);
        }

        $this->assertSame($this->callCatalog($operation), $this->callCatalog($operation));
        Http::assertSentCount(2);
    }

    /** @return array<string, array{string}> */
    public static function operations(): array
    {
        return ['search' => ['search'], 'detail' => ['find'], 'units' => ['units']];
    }

    private function assertSafeException(SinpresRequestException $exception, ?int $status, ?int $retryAfter = null): void
    {
        $this->assertSame($status, $exception->httpStatus);
        $this->assertSame($retryAfter, $exception->retryAfter);
        $this->assertSame('Não foi possível consultar o catálogo de materiais. Tente novamente mais tarde.', $exception->getMessage());
        $this->assertNull($exception->getPrevious());
    }

    private function callCatalog(string $operation): mixed
    {
        $catalog = $this->app->make(SinpresCatalogService::class);

        return match ($operation) {
            'search' => $catalog->search([]),
            'find' => $catalog->find(123),
            'units' => $catalog->units(),
        };
    }

    /** @return array<string, mixed> */
    private function payloadFor(string $operation): array
    {
        return match ($operation) {
            'search' => $this->searchPayload(),
            'find' => ['data' => $this->upstreamItem()],
            'units' => ['data' => ['KG', 'M2']],
        };
    }

    /** @return array{data: list<array<string, mixed>>, meta: array<string, int|bool>} */
    private function searchPayload(): array
    {
        return [
            'data' => [$this->upstreamItem()],
            'meta' => ['page' => 2, 'limit' => 10, 'total' => 25, 'totalPages' => 3, 'hasNextPage' => true],
        ];
    }

    /** @return array<string, mixed> */
    private function upstreamItem(): array
    {
        return [
            'code' => 123, 'description' => ' Cimento Portland ', 'unit' => ' KG ',
            'imageUrl' => 'https://images.example.test/cimento.png',
            'price' => 42.50, 'prices' => [['value' => 42.50]], 'extra' => 'ignored',
        ];
    }

    /** @return array{code: int, name: string, unit: string, image_url: string} */
    private function normalizedItem(): array
    {
        return ['code' => 123, 'name' => 'Cimento Portland', 'unit' => 'KG', 'image_url' => 'https://images.example.test/cimento.png'];
    }
}
