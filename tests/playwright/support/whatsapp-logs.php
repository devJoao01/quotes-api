<?php

declare(strict_types=1);

use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;

/** @return array{records: list<array<string, mixed>>, http_requests: int, error_type: string|null} */
return static function (array $input): array {
    $runId = $input['runId'] ?? '';
    $scenario = $input['scenario'] ?? '';
    if (! is_string($runId) || ! Str::isUuid($runId)
        || ! in_array($scenario, ['accepted', 'provider_failure', 'disabled', 'expired'], true)) {
        throw new InvalidArgumentException('A valid log test scenario and run UUID are required.');
    }

    Http::preventStrayRequests();
    config([
        'quotes.whatsapp.enabled' => $scenario !== 'disabled',
        'services.whatsapp' => [
            'access_token' => 'fake-private-token-'.$runId,
            'phone_number_id' => '123456789',
            'graph_version' => 'v23.0',
        ],
    ]);
    Http::fake(['https://graph.facebook.com/v23.0/123456789/messages' => $scenario === 'provider_failure'
        ? Http::response(['error' => ['code' => 130429, 'message' => 'fake-private-token-'.$runId]], 429)
        : Http::response(['messages' => [['id' => 'fake-message-'.$runId]]])]);

    $logger = Log::build(['driver' => 'monolog', 'handler' => TestHandler::class]);
    $handler = $logger->getLogger()->getHandlers()[0];
    Log::swap($logger);

    $job = new SendQuoteWhatsApp(
        '5541999991234', 'Private test client', 'QUO-LOGS-'.$runId,
        'https://example.test/approval?signature=fake-private-signature-'.$runId,
        ($scenario === 'expired' ? now()->subMinute() : now()->addHour())->toIso8601String(),
        'orcamento_disponivel_pdf', 'pt_BR', 123,
        'https://example.test/shared-pdf?signature=fake-private-pdf-signature-'.$runId,
    );
    $errorType = null;
    try {
        Queue::connection('sync')->push($job, '', 'whatsapp-log-test');
    } catch (Throwable $exception) {
        $errorType = $exception::class;
    }

    return [
        'records' => collect($handler->getRecords())->map(static fn (LogRecord $record): array => [
            'event' => $record->message,
            'level' => $record->level->getName(),
            'context' => $record->context,
            'timestamp' => $record->datetime->format(DATE_ATOM),
        ])->all(),
        'http_requests' => Http::recorded()->count(),
        'error_type' => $errorType,
    ];
};
