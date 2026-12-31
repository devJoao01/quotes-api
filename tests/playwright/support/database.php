<?php

declare(strict_types=1);

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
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
    'client-data' => clientData($input),
    'provision-user' => provisionUser($input),
    'cleanup-user' => cleanupUser($input),
    'cleanup-quotes' => cleanupQuotes($input),
    'cleanup-approval-quote' => cleanupApprovalQuote($input),
    'inventory' => inventory(),
    'whatsapp-send-prerequisites' => whatsappSendPrerequisites(),
    'whatsapp-webhook' => (require __DIR__.'/whatsapp-webhook.php')($input),
    'whatsapp-queue' => (require __DIR__.'/whatsapp-queue.php')($input),
    'pdf-state' => pdfState($input),
    'whatsapp-logs' => (require __DIR__.'/whatsapp-logs.php')($input),
    default => throw new InvalidArgumentException('Unsupported test database operation.'),
};

echo json_encode($result, JSON_THROW_ON_ERROR);

/**
 * @param  array<string, mixed>  $input
 * @return array{name: string, document: string, email: string, phone: string, address: string}
 */
function clientData(array $input): array
{
    $data = Validator::make($input, [
        'runId' => ['required', 'string', 'uuid'],
    ])->validate();
    $runId = $data['runId'];

    return Arr::only(Client::factory()->raw([
        'user_id' => null,
        'name' => 'E2E Client '.$runId,
        'email' => 'e2e-'.$runId.'@example.test',
        'phone' => '41999991234',
        'address' => 'Rua de Teste, 123, Curitiba - PR',
    ]), ['name', 'document', 'email', 'phone', 'address']);
}

/** @return array{enabled: bool, pdf_template_configured: bool} */
function whatsappSendPrerequisites(): array
{
    $template = config('quotes.whatsapp.pdf_template');

    return [
        'enabled' => (bool) config('quotes.whatsapp.enabled'),
        'pdf_template_configured' => is_string($template) && trim($template) !== '',
    ];
}

/** @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function provisionUser(array $input): array
{
    $data = Validator::make([
        'runId' => $input['runId'] ?? '',
        'password' => $input['password'] ?? Str::random(64),
    ], [
        'runId' => ['required', 'string', 'uuid'],
        'password' => ['required', 'string', 'min:32', 'max:255'],
    ])->validate();
    $runId = $data['runId'];
    $password = $data['password'];

    return DB::transaction(function () use ($runId, $password): array {
        $user = User::factory()->create([
            'name' => 'E2E Playwright '.$runId,
            'email' => 'playwright-'.$runId.'@example.test',
            'password' => $password,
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
    $data = Validator::make($input, [
        'runId' => ['required', 'string', 'uuid'],
        'id' => ['required', 'integer:strict', 'min:1'],
    ])->validate();
    $runId = $data['runId'];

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

/**
 * @param  array<string, mixed>  $input
 * @return array{deleted: bool}
 */
function cleanupApprovalQuote(array $input): array
{
    $identity = $input['client'] ?? [];
    $quoteIdentity = $input['quote'] ?? [];
    if (! is_array($identity) || ! is_array($quoteIdentity)
        || ! is_int($identity['id'] ?? null) || ! is_string($identity['name'] ?? null)
        || ! str_starts_with($identity['name'], 'E2E Quote ')
        || ! Str::isUuid(substr($identity['name'], strlen('E2E Quote ')))
        || ! is_int($quoteIdentity['id'] ?? null) || ! is_int($quoteIdentity['version_id'] ?? null)
        || ! is_string($quoteIdentity['created_at'] ?? null)
        || ! is_string($quoteIdentity['version_created_at'] ?? null)) {
        throw new InvalidArgumentException('Exact owned approval-test identities are required.');
    }

    return DB::transaction(function () use ($identity, $quoteIdentity, $input): array {
        $client = Client::query()->lockForUpdate()->findOrFail($identity['id']);
        if ($client->name !== $identity['name'] || $client->document !== ($identity['document'] ?? null)
            || $client->created_at->toIso8601String() !== ($identity['created_at'] ?? null)) {
            throw new LogicException('Refusing to clean an unowned approval-test client.');
        }

        $quote = $client->quotes()->withExists(['materials', 'receipts', 'expenses', 'cancellation'])
            ->lockForUpdate()->findOrFail($quoteIdentity['id']);
        $versions = $quote->versions()->withExists('fiscalInvoices')->lockForUpdate()->get();
        $version = $versions->first();
        $allowDecision = ($input['allowDecision'] ?? false) === true;
        $approved = $allowDecision && $versions->count() === 1 && $version->status === 'approved'
            && $quote->approved_version_id === $version->id && $version->approved_at !== null;
        if ($quote->created_at->toIso8601String() !== $quoteIdentity['created_at']
            || $quote->work_status !== 'open' || ($quote->approved_version_id !== null && ! $approved)
            || $quote->completed_at !== null || $quote->materials_exists || $quote->receipts_exists
            || $quote->expenses_exists || $quote->cancellation_exists || $versions->count() !== 1
            || $version->id !== $quoteIdentity['version_id'] || $version->version_number !== 1
            || $version->created_at->toIso8601String() !== $quoteIdentity['version_created_at']
            || ! in_array($version->status, $allowDecision ? ['draft', 'sent', 'approved', 'rejected'] : ['draft', 'sent'], true)
            || ($version->status === 'draft' && $version->sent_at !== null)
            || ($version->status !== 'draft' && $version->sent_at === null)
            || ($version->status === 'approved' && ! $approved)
            || $version->approval_token_hash !== null || ($version->approved_at !== null && ! $approved)
            || ($version->client_feedback !== null && (! $allowDecision || ! in_array($version->status, ['approved', 'rejected'], true)))
            || $version->fiscal_invoices_exists) {
            throw new LogicException('Refusing to clean outside the owned approval-link workflow.');
        }

        if ($approved) {
            $quote->update(['approved_version_id' => null]);
        }

        $version->items()->delete();
        $version->delete();
        $quote->delete();

        return ['deleted' => true];
    });
}

/**
 * @param  array<string, mixed>  $input
 * @return array<string, mixed>
 */
function pdfState(array $input): array
{
    $clientIdentity = $input['client'] ?? [];
    $identity = $input['quote'] ?? [];
    if (! is_string($clientIdentity['name'] ?? null)
        || ! str_starts_with($clientIdentity['name'], 'E2E Quote ')
        || ! Str::isUuid(substr($clientIdentity['name'], strlen('E2E Quote ')))
        || ! is_int($clientIdentity['id'] ?? null) || ! is_int($identity['id'] ?? null)
        || ! is_int($identity['version_id'] ?? null)) {
        throw new InvalidArgumentException('Exact owned PDF-test identities are required.');
    }

    return DB::transaction(function () use ($input, $identity, $clientIdentity): array {
        $client = Client::query()->lockForUpdate()->findOrFail($clientIdentity['id']);
        $quote = $client->quotes()->withExists(['materials', 'receipts', 'expenses'])->lockForUpdate()->findOrFail($identity['id']);
        $version = $quote->versions()->withExists('fiscalInvoices')->lockForUpdate()->findOrFail($identity['version_id']);
        if ($client->name !== $clientIdentity['name'] || $client->document !== ($clientIdentity['document'] ?? null)
            || $client->created_at->toIso8601String() !== ($clientIdentity['created_at'] ?? null)
            || $quote->created_at->toIso8601String() !== ($identity['created_at'] ?? null)
            || $version->created_at->toIso8601String() !== ($identity['version_created_at'] ?? null)
            || $quote->work_status !== 'open' || $quote->approved_version_id !== null || $quote->completed_at !== null
            || $quote->materials_exists || $quote->receipts_exists || $quote->expenses_exists
            || $version->status !== 'sent' || $version->sent_at === null || $version->fiscal_invoices_exists) {
            throw new LogicException('Refusing to modify an unowned or advanced PDF-test quote.');
        }

        $marker = 'E2E PDF '.$clientIdentity['name'];
        $parameters = ['quote' => $quote->id, 'version' => $version->id];
        switch ($input['action'] ?? null) {
            case 'short-link':
                return ['url' => URL::temporarySignedRoute('quotes.shared-pdf', now()->addSeconds(4), $parameters)];
            case 'public-link':
                $origin = $input['origin'] ?? '';
                if (! is_string($origin) || ! preg_match('~^https://[a-z0-9-]+\.ngrok-free\.(dev|app)$~D', $origin)) {
                    throw new InvalidArgumentException('An explicit HTTPS ngrok development origin is required.');
                }
                URL::useOrigin($origin);
                URL::forceScheme('https');

                return ['url' => URL::temporarySignedRoute('quotes.shared-pdf', now()->addMinutes(5), $parameters)];
            case 'newer-draft':
                if ($quote->versions()->count() !== 1 || $quote->cancellation()->exists()) {
                    throw new LogicException('Expected one published test version.');
                }
                $draft = $version->replicate(['sent_at', 'approved_at', 'approval_token_hash', 'client_feedback', 'fiscal_invoices_exists']);
                $draft->fill(['version_number' => 2, 'status' => 'draft', 'description' => $marker, 'total_cents' => 999]);
                $draft->save();

                return ['created' => true];
            case 'cancel':
                if ($quote->cancellation()->exists()) {
                    throw new LogicException('Refusing to overwrite a cancellation.');
                }
                $quote->cancellation()->create(['reason' => $marker, 'cancelled_at' => now()]);

                return ['created' => true];
            case 'restore':
                $draft = $quote->versions()->where('version_number', 2)->withExists(['items', 'fiscalInvoices'])->lockForUpdate()->first();
                if ($draft !== null) {
                    if ($draft->description !== $marker || $draft->status !== 'draft' || $draft->sent_at !== null
                        || $draft->items_exists || $draft->fiscal_invoices_exists || $draft->total_cents !== 999) {
                        throw new LogicException('Refusing to delete an unrelated draft.');
                    }
                    $draft->delete();
                }
                $cancellation = $quote->cancellation()->lockForUpdate()->first();
                if ($cancellation !== null) {
                    if ($cancellation->reason !== $marker || $cancellation->agreed_amount_cents !== null || $cancellation->settled_at !== null) {
                        throw new LogicException('Refusing to delete an unrelated cancellation.');
                    }
                    $cancellation->delete();
                }

                return ['restored' => true];
            default:
                throw new InvalidArgumentException('Unsupported PDF test state.');
        }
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
