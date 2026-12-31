<?php

declare(strict_types=1);

use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Services\QuoteService;
use Illuminate\Console\Command;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

return static function (array $input): array {
    return match ($input['queueOperation'] ?? null) {
        'preflight' => whatsappQueuePreflight(),
        'dispatch' => whatsappQueueDispatch($input),
        'state' => whatsappQueueState($input),
        'process' => whatsappQueueProcess($input),
        'cleanup' => whatsappQueueCleanup($input),
        default => throw new InvalidArgumentException('Unsupported WhatsApp queue test operation.'),
    };
};

/** @return array{connection: string, enabled: bool, template_configured: bool, pending_jobs: int, worker_running: bool} */
function whatsappQueuePreflight(): array
{
    whatsappQueueAssertEnvironment();

    return [
        'connection' => (string) config('queue.default'),
        'enabled' => (bool) config('quotes.whatsapp.enabled'),
        'template_configured' => is_string(config('quotes.whatsapp.pdf_template'))
            && trim((string) config('quotes.whatsapp.pdf_template')) !== '',
        'template' => config('quotes.whatsapp.pdf_template'),
        'materials_template' => config('quotes.whatsapp.materials_template'),
        'pending_jobs' => array_sum(whatsappQueueMetrics()),
        'worker_running' => whatsappQueueWorkerRunning(),
    ];
}

/** @param array<string, mixed> $input
 * @return array{whatsapp_queued: bool, quote_number: string}
 */
function whatsappQueueDispatch(array $input): array
{
    whatsappQueueAssertEnvironment();

    $quoteId = $input['quoteId'] ?? null;
    $versionId = $input['quoteVersionId'] ?? null;
    $origin = $input['origin'] ?? null;
    if (! is_int($quoteId) || $quoteId < 1 || ! is_int($versionId) || $versionId < 1
        || ! is_string($origin) || ! preg_match('~^https://[a-z0-9-]+\.ngrok-free\.dev$~D', $origin)) {
        throw new InvalidArgumentException('An owned quote and the active HTTPS ngrok origin are required.');
    }

    $quote = Quote::query()->findOrFail($quoteId);
    $version = $quote->versions()->findOrFail($versionId);
    if ($version->status !== 'draft' || $version->sent_at !== null) {
        throw new LogicException('Refusing to dispatch a WhatsApp job for a version outside the draft workflow.');
    }

    URL::useOrigin($origin);
    URL::forceScheme('https');
    config(['quotes.approval_link_ttl_minutes' => -1]);
    $result = app(QuoteService::class)->send($quote, true);

    return ['whatsapp_queued' => $result['whatsapp_queued'], 'quote_number' => $quote->number];
}

/** @param array<string, mixed> $input
 * @return array{pending_jobs: int, ready_jobs: int, delayed_jobs: int, reserved_jobs: int, queued_job_class: string|null, encrypted_payload: bool}
 */
function whatsappQueueState(array $input): array
{
    whatsappQueueAssertEnvironment();

    $messages = whatsappQueueMessages();
    $payload = count($messages) === 1 ? json_decode($messages[0], true) : null;
    $jobClass = is_array($payload) && is_string($payload['displayName'] ?? null)
        ? $payload['displayName']
        : null;
    $command = is_array($payload) ? ($payload['data']['command'] ?? null) : null;
    $quoteNumber = $input['quoteNumber'] ?? null;
    $encryptedPayload = false;
    if (is_string($command) && is_string($quoteNumber)) {
        try {
            $decryptedCommand = Crypt::decryptString($command);
            $encryptedPayload = str_contains($decryptedCommand, $quoteNumber);
        } catch (Throwable) {
            $encryptedPayload = false;
        }
    }

    return [
        'pending_jobs' => array_sum(whatsappQueueMetrics()),
        'ready_jobs' => count($messages),
        'delayed_jobs' => whatsappQueueSortedCount('delayed'),
        'reserved_jobs' => whatsappQueueSortedCount('reserved'),
        'queued_job_class' => $jobClass,
        'encrypted_payload' => $encryptedPayload,
    ];
}

/** @param array<string, mixed> $input
 * @return array{processed: bool, failed_job_recorded: bool, failed_callback_logged: bool, error_type: string|null, queue_empty: bool}
 */
function whatsappQueueProcess(array $input): array
{
    whatsappQueueAssertEnvironment();

    $quoteVersionId = $input['quoteVersionId'] ?? null;
    $quoteNumber = $input['quoteNumber'] ?? null;
    if (! is_int($quoteVersionId) || $quoteVersionId < 1
        || ! is_string($quoteNumber) || ! preg_match('/^QUO-[A-Z0-9]+$/D', $quoteNumber)) {
        throw new InvalidArgumentException('An owned sent quote version is required to process the WhatsApp test job.');
    }

    $realSend = ($input['realSend'] ?? false) === true;
    if ($realSend) {
        $expectedRecipient = getenv('PLAYWRIGHT_WHATSAPP_TEST_RECIPIENT');
        $origin = $input['origin'] ?? null;
        if (getenv('PLAYWRIGHT_REAL_WHATSAPP_SEND') !== 'true'
            || ! is_string($expectedRecipient) || ! preg_match('/^55\d{10,11}$/D', $expectedRecipient)
            || ($input['recipient'] ?? null) !== $expectedRecipient
            || ! is_string($origin) || ! preg_match('~^https://[a-z0-9-]+\.ngrok-free\.dev$~D', $origin)) {
            throw new LogicException('Real WhatsApp sending requires explicit local opt-in, the confirmed recipient and active HTTPS ngrok origin.');
        }
    }

    if (whatsappQueueWorkerRunning()) {
        throw new LogicException('A queue worker is already running; refusing to race the WhatsApp E2E job.');
    }

    $version = QuoteVersion::query()->with('quote')->findOrFail($quoteVersionId);
    if ($version->quote->number !== $quoteNumber || $version->status !== 'sent' || $version->sent_at === null) {
        throw new LogicException('Refusing to process a WhatsApp job for a quote outside this sent workflow.');
    }

    $messages = whatsappQueueMessages();
    if (count($messages) !== 1 || whatsappQueueSortedCount('delayed') !== 0
        || whatsappQueueSortedCount('reserved') !== 0) {
        throw new LogicException('The WhatsApp queue must contain only the job created by this Playwright run.');
    }

    $payload = json_decode($messages[0], true);
    $jobUuid = is_array($payload) ? ($payload['uuid'] ?? null) : null;
    if (! is_string($jobUuid) || ! Str::isUuid($jobUuid)
        || ($payload['displayName'] ?? null) !== SendQuoteWhatsApp::class) {
        throw new LogicException('The pending Redis job is not the expected encrypted WhatsApp job.');
    }

    if ($realSend) {
        $command = $payload['data']['command'] ?? null;
        $serializedJob = is_string($command) ? Crypt::decryptString($command) : '';
        $job = $serializedJob === '' ? null : unserialize($serializedJob, ['allowed_classes' => [SendQuoteWhatsApp::class]]);
        if (is_string($job)
            && str_starts_with($job, 'O:'.strlen(SendQuoteWhatsApp::class).':"'.SendQuoteWhatsApp::class.'":')) {
            $job = unserialize($job, ['allowed_classes' => [SendQuoteWhatsApp::class]]);
        }
        $includeMaterials = ($input['includeMaterials'] ?? false) === true;
        $checks = [
            'job_type' => $job instanceof SendQuoteWhatsApp,
            'recipient' => $job instanceof SendQuoteWhatsApp && $job->recipient === $expectedRecipient,
            'template' => $job instanceof SendQuoteWhatsApp && $job->template === config($includeMaterials
                ? 'quotes.whatsapp.materials_template' : 'quotes.whatsapp.pdf_template'),
            'materials' => $job instanceof SendQuoteWhatsApp && ($includeMaterials
                ? is_string($job->materialsPdfUrl)
                    && parse_url($job->materialsPdfUrl, PHP_URL_SCHEME) === 'https'
                    && parse_url($job->materialsPdfUrl, PHP_URL_HOST) === parse_url($origin, PHP_URL_HOST)
                : $job->materialsPdfUrl === null),
            'approval_https' => $job instanceof SendQuoteWhatsApp && parse_url($job->approvalUrl, PHP_URL_SCHEME) === 'https',
            'approval_host' => $job instanceof SendQuoteWhatsApp
                && parse_url($job->approvalUrl, PHP_URL_HOST) === parse_url($origin, PHP_URL_HOST),
            'pdf_https' => $job instanceof SendQuoteWhatsApp && parse_url($job->pdfUrl, PHP_URL_SCHEME) === 'https',
            'pdf_host' => $job instanceof SendQuoteWhatsApp
                && parse_url($job->pdfUrl, PHP_URL_HOST) === parse_url($origin, PHP_URL_HOST),
        ];
        $failedChecks = collect($checks)->reject()->keys()->all();
        if ($failedChecks !== []) {
            throw new LogicException('Real-send job guard failed checks: '.implode(', ', $failedChecks).'.');
        }
    }

    $failedTable = (string) config('queue.failed.table');
    $failedBefore = DB::table($failedTable)->where('uuid', $jobUuid)->exists();
    if ($failedBefore) {
        throw new LogicException('The WhatsApp test job identifier already exists in failed jobs.');
    }

    $processed = false;
    $failedJobRecorded = false;
    $failedCallbackLogged = false;
    $errorType = null;

    try {
        // The default queue regression deliberately cannot call Meta. Only the separate, explicit real-send mode can.
        if (! $realSend) {
            config(['quotes.whatsapp.enabled' => false]);
        }
        $exitCode = Artisan::call('queue:work', [
            'connection' => 'redis',
            '--queue' => 'whatsapp',
            '--once' => true,
            '--tries' => 1,
            '--timeout' => 30,
            '--no-interaction' => true,
        ]);
        $processed = $exitCode === Command::SUCCESS;

        if ($realSend) {
            $providerMessageId = whatsappQueueAcceptedMessageId($quoteNumber);

            return [
                'processed' => $processed,
                'accepted' => $providerMessageId !== null,
                'provider_message_id' => $providerMessageId,
                'queue_empty' => array_sum(whatsappQueueMetrics()) === 0,
            ];
        }

        $failedJob = DB::table($failedTable)->where('uuid', $jobUuid)->first(['queue', 'exception']);
        $failedJobRecorded = $failedJob !== null && $failedJob->queue === 'whatsapp';
        if ($failedJobRecorded && is_string($failedJob->exception)
            && preg_match('/(?:^|\\\\)LogicException(?:\s|:)/', $failedJob->exception) === 1) {
            $errorType = 'LogicException';
        }

        $failedCallbackLogged = whatsappQueueFailureLogged($quoteNumber);

        return [
            'processed' => $processed,
            'failed_job_recorded' => $failedJobRecorded,
            'failed_callback_logged' => $failedCallbackLogged,
            'error_type' => $errorType,
            'queue_empty' => array_sum(whatsappQueueMetrics()) === 0,
        ];
    } finally {
        DB::table($failedTable)->where('uuid', $jobUuid)->delete();
        whatsappQueueRemoveOwnedPayload($jobUuid, $messages[0]);
    }
}

function whatsappQueueAcceptedMessageId(string $quoteNumber): ?string
{
    foreach (whatsappQueueLogFiles() as $path) {
        $file = new SplFileObject($path, 'r');
        while (! $file->eof()) {
            $line = $file->fgets();
            if (! str_contains($line, 'quotes.whatsapp.accepted') || ! str_contains($line, $quoteNumber)) {
                continue;
            }

            $jsonStart = strpos($line, '{');
            if ($jsonStart === false) {
                continue;
            }

            $context = json_decode(substr($line, $jsonStart), true);
            $messageId = is_array($context) ? ($context['provider_message_id'] ?? null) : null;
            if (is_string($messageId) && str_starts_with($messageId, 'wamid.')) {
                return $messageId;
            }
        }
    }

    return null;
}

/** @param array<string, mixed> $input
 * @return array{removed_jobs: int}
 */
function whatsappQueueCleanup(array $input): array
{
    whatsappQueueAssertEnvironment();

    $quoteNumber = $input['quoteNumber'] ?? null;
    if (! is_string($quoteNumber) || ! preg_match('/^QUO-[A-Z0-9]+$/D', $quoteNumber)) {
        throw new InvalidArgumentException('An exact test quote number is required for queue cleanup.');
    }

    $removedJobs = 0;
    $redis = Redis::connection('default');
    foreach (['ready', 'delayed', 'reserved'] as $state) {
        $key = $state === 'ready' ? 'queues:whatsapp' : 'queues:whatsapp:'.$state;
        $messages = $state === 'ready' ? $redis->lrange($key, 0, -1) : $redis->zrange($key, 0, -1);
        foreach ($messages as $message) {
            if (! is_string($message) || ! whatsappQueuePayloadBelongsToQuote($message, $quoteNumber)) {
                continue;
            }

            $payload = json_decode($message, true);
            $jobUuid = is_array($payload) ? ($payload['uuid'] ?? null) : null;
            whatsappQueueRemoveMessage($redis, $state, $key, $message);
            if (is_string($jobUuid) && Str::isUuid($jobUuid)) {
                DB::table((string) config('queue.failed.table'))->where('uuid', $jobUuid)->delete();
            }
            $removedJobs++;
        }
    }

    $failedTable = (string) config('queue.failed.table');
    foreach (DB::table($failedTable)->where('queue', 'whatsapp')->get(['uuid', 'payload']) as $failedJob) {
        if (whatsappQueuePayloadBelongsToQuote($failedJob->payload, $quoteNumber)) {
            DB::table($failedTable)->where('uuid', $failedJob->uuid)->delete();
            $removedJobs++;
        }
    }

    return ['removed_jobs' => $removedJobs];
}

function whatsappQueueRemoveMessage(Connection $redis, string $state, string $key, string $message): void
{
    if ($state === 'ready') {
        $redis->lrem($key, 1, $message);

        return;
    }

    $redis->zrem($key, $message);
}

function whatsappQueueAssertEnvironment(): void
{
    if (! app()->environment('local')
        || DB::connection()->getDriverName() !== 'pgsql'
        || DB::connection()->getConfig('host') !== 'database'
        || DB::connection()->getDatabaseName() !== 'service_quotes'
        || config('queue.default') !== 'redis'
        || config('queue.connections.redis.driver') !== 'redis'
        || config('queue.connections.redis.connection') !== 'default'
        || config('queue.failed.driver') !== 'database-uuids'
        || ! Schema::hasTable(config('queue.failed.table'))) {
        throw new LogicException('WhatsApp queue tests require the local PostgreSQL and Redis Docker services.');
    }
}

/** @return list<string> */
function whatsappQueueMessages(): array
{
    $messages = Redis::connection('default')->lrange('queues:whatsapp', 0, -1);

    return collect($messages)->filter(static fn (mixed $message): bool => is_string($message))->values()->all();
}

function whatsappQueuePendingCount(): int
{
    return count(whatsappQueueMessages());
}

/** @return array{0: int, 1: int, 2: int} */
function whatsappQueueMetrics(): array
{
    return [
        whatsappQueuePendingCount(),
        whatsappQueueSortedCount('delayed'),
        whatsappQueueSortedCount('reserved'),
    ];
}

function whatsappQueueSortedCount(string $state): int
{
    if (! in_array($state, ['delayed', 'reserved'], true)) {
        throw new InvalidArgumentException('Unsupported Redis queue state.');
    }

    return (int) Redis::connection('default')->zcard('queues:whatsapp:'.$state);
}

function whatsappQueueWorkerRunning(): bool
{
    foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $path) {
        $command = @file_get_contents($path);
        if (is_string($command) && str_contains(str_replace("\0", ' ', $command), 'artisan queue:work')) {
            return true;
        }
    }

    return false;
}

function whatsappQueueRemoveOwnedPayload(string $jobUuid, string $payload): void
{
    $decoded = json_decode($payload, true);
    if (! is_array($decoded) || ($decoded['uuid'] ?? null) !== $jobUuid) {
        return;
    }

    $redis = Redis::connection('default');
    $redis->lrem('queues:whatsapp', 1, $payload);

    foreach (['delayed', 'reserved'] as $state) {
        $key = 'queues:whatsapp:'.$state;
        foreach ($redis->zrange($key, 0, -1) as $queuedPayload) {
            $queuedJob = json_decode($queuedPayload, true);
            if (is_array($queuedJob) && ($queuedJob['uuid'] ?? null) === $jobUuid) {
                $redis->zrem($key, $queuedPayload);
            }
        }
    }
}

function whatsappQueuePayloadBelongsToQuote(string $payload, string $quoteNumber): bool
{
    $decoded = json_decode($payload, true);
    $command = is_array($decoded) ? ($decoded['data']['command'] ?? null) : null;
    if (($decoded['displayName'] ?? null) !== SendQuoteWhatsApp::class || ! is_string($command)) {
        return false;
    }

    try {
        return str_contains(Crypt::decryptString($command), $quoteNumber);
    } catch (Throwable) {
        return false;
    }
}

function whatsappQueueFailureLogged(string $quoteNumber): bool
{
    foreach (whatsappQueueLogFiles() as $path) {
        $file = new SplFileObject($path, 'r');
        while (! $file->eof()) {
            $line = $file->fgets();
            if (str_contains($line, 'quotes.whatsapp.failed')
                && str_contains($line, $quoteNumber)
                && str_contains($line, 'LogicException')) {
                return true;
            }
        }
    }

    return false;
}

/** @return list<string> */
function whatsappQueueLogFiles(): array
{
    $pending = [(string) config('logging.default')];
    $visited = [];
    $paths = [];

    while ($pending !== []) {
        $channel = array_shift($pending);
        if (! is_string($channel) || isset($visited[$channel])) {
            continue;
        }
        $visited[$channel] = true;
        $configuration = config('logging.channels.'.$channel, []);
        $driver = $configuration['driver'] ?? null;

        if ($driver === 'stack') {
            $children = $configuration['channels'] ?? [];
            if (is_string($children)) {
                $children = explode(',', $children);
            }
            if (is_array($children)) {
                array_push($pending, ...$children);
            }

            continue;
        }

        if (! in_array($driver, ['single', 'daily'], true)) {
            continue;
        }

        $logPath = $configuration['path'] ?? null;
        if (! is_string($logPath) || ! str_starts_with($logPath, storage_path('logs/'))) {
            continue;
        }

        if ($driver === 'daily') {
            $paths = [...$paths, ...(glob(preg_replace('/\.log$/', '-*.log', $logPath) ?: $logPath) ?: [])];

            continue;
        }

        if (is_file($logPath)) {
            $paths[] = $logPath;
        }
    }

    return array_values(array_unique($paths));
}
