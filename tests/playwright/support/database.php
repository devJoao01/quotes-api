<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/../../../vendor/autoload.php';
$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$input = json_decode(stream_get_contents(STDIN, 8192), true, flags: JSON_THROW_ON_ERROR);
$connection = DB::connection();
$baseURL = $input['baseURL'] ?? '';

if (! $app->environment(['local', 'testing'])
    || $connection->getDriverName() !== 'pgsql'
    || $connection->getConfig('host') !== 'database'
    || $connection->getDatabaseName() !== 'service_quotes'
    || $connection->getConfig('port') != 5432
    || ! in_array(parse_url($baseURL, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
    || rtrim($baseURL, '/') !== rtrim(config('app.url'), '/')) {
    throw new LogicException('Test database support is restricted to this local Docker/PostgreSQL project.');
}

$result = match ($input['operation'] ?? null) {
    'provision-user' => provisionUser($input),
    'cleanup-user' => cleanupUser($input),
    'cleanup-quotes' => cleanupQuotes($input),
    'inventory' => inventory(),
    default => throw new InvalidArgumentException('Unsupported test database operation.'),
};

echo json_encode($result, JSON_THROW_ON_ERROR);

/** @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function provisionUser(array $input): array
{
    $runId = $input['runId'] ?? '';
    if (! is_string($runId) || ! Str::isUuid($runId)) {
        throw new InvalidArgumentException('A unique test run UUID is required.');
    }

    return DB::transaction(function () use ($runId): array {
        $user = User::query()->create([
            'name' => 'E2E Playwright '.$runId,
            'email' => 'playwright-'.$runId.'@example.test',
            'password' => Str::random(64),
        ]);

        return [
            'id' => $user->getKey(),
            'runId' => $runId,
            'created_at' => $user->created_at->toIso8601String(),
            'token' => $user->createToken('playwright-'.$runId, ['*'], now()->addHour())->plainTextToken,
        ];
    });
}

/** @param array<string, mixed> $input
 * @return array{deleted: bool}
 */
function cleanupUser(array $input): array
{
    $runId = $input['runId'] ?? '';
    if (! is_string($runId) || ! Str::isUuid($runId) || ! is_int($input['id'] ?? null) || $input['id'] < 1) {
        throw new InvalidArgumentException('An owned test user identity is required.');
    }

    return DB::transaction(function () use ($input, $runId): array {
        $user = User::query()->lockForUpdate()->findOrFail($input['id']);
        if ($user->name !== 'E2E Playwright '.$runId
            || $user->email !== 'playwright-'.$runId.'@example.test'
            || $user->created_at->toIso8601String() !== ($input['created_at'] ?? null)) {
            throw new LogicException('Refusing to delete an unowned user.');
        }

        $user->tokens()->delete();
        $user->delete();

        return ['deleted' => true];
    });
}

/** @param array<string, mixed> $input
 * @return array{quotes_deleted: int}
 */
function cleanupQuotes(array $input): array
{
    $identity = $input['client'] ?? [];
    if (! is_array($identity) || array_diff(array_keys($identity), ['id', 'name', 'document', 'created_at'])
        || ! is_int($identity['id'] ?? null) || $identity['id'] < 1
        || ! is_string($identity['name'] ?? null)
        || ! str_starts_with($identity['name'], 'E2E Quote ')
        || ! Str::isUuid(substr($identity['name'], strlen('E2E Quote ')))) {
        throw new InvalidArgumentException('An owned quote-test client identity is required.');
    }

    return DB::transaction(function () use ($identity): array {
        $client = Client::query()->lockForUpdate()->findOrFail($identity['id']);
        if ($client->name !== $identity['name']
            || $client->document !== ($identity['document'] ?? null)
            || $client->created_at->toIso8601String() !== ($identity['created_at'] ?? null)) {
            throw new LogicException('Refusing to clean quotes for an unowned client.');
        }

        $quotes = $client->quotes()
            ->withExists(['materials', 'receipts', 'expenses', 'cancellation'])
            ->orderBy('id')->lockForUpdate()->get();
        $quoteIds = $quotes->modelKeys();
        $versions = QuoteVersion::query()->whereIn('quote_id', $quoteIds)
            ->withExists('fiscalInvoices')
            ->orderBy('id')->lockForUpdate()->get();
        $versionIds = $versions->modelKeys();

        foreach ($quotes as $quote) {
            if ($quote->work_status !== 'open' || $quote->completed_at !== null || $quote->approved_version_id !== null
                || $versions->where('quote_id', $quote->id)->count() !== 1
                || $quote->materials_exists || $quote->receipts_exists
                || $quote->expenses_exists || $quote->cancellation_exists) {
                throw new LogicException('Refusing to clean quotes outside the draft creation workflow.');
            }
        }

        foreach ($versions as $version) {
            if ($version->version_number !== 1 || $version->status !== 'draft'
                || $version->approval_token_hash !== null || $version->sent_at !== null
                || $version->approved_at !== null || $version->client_feedback !== null
                || $version->fiscal_invoices_exists) {
                throw new LogicException('Refusing to clean an advanced quote version.');
            }
        }

        QuoteItem::query()->whereIn('quote_version_id', $versionIds)->delete();
        QuoteVersion::query()->whereIn('id', $versionIds)->delete();
        $deleted = Quote::query()->whereIn('id', $quoteIds)->delete();

        return ['quotes_deleted' => $deleted];
    });
}

/** @return array<string, array{count: int, digest: string}> */
function inventory(): array
{
    return DB::transaction(function (): array {
        DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $result = [];
        foreach (['users', 'personal_access_tokens', 'clients', 'quotes', 'quote_versions', 'quote_items',
            'quote_materials', 'quote_cancellations', 'receipts', 'expenses', 'fiscal_invoices'] as $table) {
            $rows = DB::table($table)->orderBy('id')->get();
            $result[$table] = [
                'count' => $rows->count(),
                'digest' => hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR)),
            ];
        }

        return $result;
    });
}
