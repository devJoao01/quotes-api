<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return function (array $input): array {
    return match ($input['webhookOperation'] ?? null) {
        'configuration' => webhookConfiguration(),
        'signature' => webhookSignature($input),
        'logs' => webhookLogs($input),
        default => throw new InvalidArgumentException('Unsupported WhatsApp webhook test operation.'),
    };
};

/** @return array{verification_token: string, phone_number_id: string} */
function webhookConfiguration(): array
{
    $verificationToken = config('services.whatsapp.webhook_verify_token');
    $phoneNumberId = config('services.whatsapp.phone_number_id');
    if (! is_string($verificationToken) || trim($verificationToken) === ''
        || ! is_string($phoneNumberId) || trim($phoneNumberId) === '') {
        throw new LogicException('WhatsApp webhook test configuration is incomplete.');
    }

    return ['verification_token' => $verificationToken, 'phone_number_id' => $phoneNumberId];
}

/** @param array<string, mixed> $input
 * @return array{signature: string}
 */
function webhookSignature(array $input): array
{
    $rawBody = $input['rawBody'] ?? null;
    $secret = config('services.whatsapp.app_secret');
    if (! is_string($rawBody) || $rawBody === '' || strlen($rawBody) > 65_536
        || ! is_string($secret) || trim($secret) === '') {
        throw new LogicException('A raw webhook payload and configured application secret are required.');
    }

    return ['signature' => 'sha256='.hash_hmac('sha256', $rawBody, $secret)];
}

/** @param array<string, mixed> $input
 * @return array{records: list<array{provider_message_id: string, status: string, provider_timestamp: string, level: string, error_codes?: list<int>}>, payload_marker_logged: bool, pricing_logged: bool}
 */
function webhookLogs(array $input): array
{
    $runId = $input['runId'] ?? null;
    $providerMessageId = $input['providerMessageId'] ?? null;
    if ((! is_string($runId) || ! Str::isUuid($runId))
        && (! is_string($providerMessageId) || ! preg_match('/^wamid\.[A-Za-z0-9=_-]+$/D', $providerMessageId))) {
        throw new InvalidArgumentException('A unique webhook test run ID is required.');
    }

    $prefix = is_string($runId) && Str::isUuid($runId) ? 'wamid.e2e.'.$runId.'.' : null;
    $privateMarker = is_string($runId) ? 'PRIVATE_WEBHOOK_PAYLOAD_'.$runId : null;
    $logFiles = webhookLogFiles();
    if ($logFiles === []) {
        throw new LogicException('The configured application logger has no readable local file channel.');
    }

    $records = [];
    $payloadMarkerLogged = false;
    $pricingLogged = false;

    foreach ($logFiles as $path) {
        $file = new SplFileObject($path, 'r');
        while (! $file->eof()) {
            $line = $file->fgets();
            if ($privateMarker !== null && str_contains($line, $privateMarker)) {
                $payloadMarkerLogged = true;
            }

            if (! str_contains($line, 'whatsapp.webhook.status ')) {
                continue;
            }

            $jsonStart = strpos($line, '{');
            if ($jsonStart === false) {
                continue;
            }

            $context = json_decode(substr($line, $jsonStart), true);
            $messageId = is_array($context) ? ($context['provider_message_id'] ?? null) : null;
            if (! is_string($messageId)
                || ($prefix !== null && ! str_starts_with($messageId, $prefix))
                || (is_string($providerMessageId) && $messageId !== $providerMessageId)) {
                continue;
            }

            if (array_key_exists('pricing', $context)) {
                $pricingLogged = true;
            }

            if (! is_string($context['status'] ?? null) || ! is_string($context['provider_timestamp'] ?? null)) {
                continue;
            }

            $record = [
                'provider_message_id' => $messageId,
                'status' => $context['status'],
                'provider_timestamp' => $context['provider_timestamp'],
                'level' => preg_match('/\]\s+\S+\.(INFO|WARNING):/', $line, $level) === 1 ? $level[1] : 'UNKNOWN',
            ];
            if (is_array($context['error_codes'] ?? null)) {
                $record['error_codes'] = collect($context['error_codes'])
                    ->filter(static fn (mixed $code): bool => is_int($code))->values()->all();
            }
            $records[] = $record;
        }
    }

    return ['records' => $records, 'payload_marker_logged' => $payloadMarkerLogged, 'pricing_logged' => $pricingLogged];
}

/** @return list<string> */
function webhookLogFiles(): array
{
    $paths = [];
    $channels = [(string) config('logging.default')];
    $visited = [];

    while ($channels !== []) {
        $channel = array_shift($channels);
        if (isset($visited[$channel])) {
            continue;
        }
        $visited[$channel] = true;
        $configuration = config('logging.channels.'.$channel, []);
        $driver = $configuration['driver'] ?? null;

        if ($driver === 'stack') {
            $stackChannels = $configuration['channels'] ?? [];
            if (is_string($stackChannels)) {
                $stackChannels = explode(',', $stackChannels);
            }
            if (is_array($stackChannels)) {
                array_push($channels, ...$stackChannels);
            }

            continue;
        }

        if (! in_array($driver, ['single', 'daily', 'monthly'], true)
            || ! is_string($configuration['path'] ?? null)) {
            continue;
        }

        $configuredPath = $configuration['path'];
        if (dirname($configuredPath) !== storage_path('logs')) {
            continue;
        }

        if ($driver === 'single') {
            if (is_file($configuredPath)) {
                $paths[] = $configuredPath;
            }

            continue;
        }

        $extension = pathinfo($configuredPath, PATHINFO_EXTENSION);
        $baseName = pathinfo($configuredPath, PATHINFO_FILENAME);
        $suffix = $driver === 'daily' ? '????-??-??' : '????-??';
        $paths = [...$paths, ...(glob(dirname($configuredPath).'/'.$baseName.'-'.$suffix.'.'.$extension) ?: [])];
    }

    return array_values(array_unique($paths));
}
