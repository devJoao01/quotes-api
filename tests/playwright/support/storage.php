<?php

declare(strict_types=1);

use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Integrations\Storage\Exceptions\FileStorageException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__.'/../../../vendor/autoload.php';

try {
    $app = require __DIR__.'/../../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $input = json_decode(stream_get_contents(STDIN, 8192), true, flags: JSON_THROW_ON_ERROR);
    $baseURL = $input['baseURL'] ?? '';
    $runId = $input['runId'] ?? null;
    $disk = config('filesystems.disks.s3');
    $endpoint = is_array($disk) ? ($disk['endpoint'] ?? '') : '';

    if (! $app->environment(['local', 'testing'])
        || getenv('PLAYWRIGHT_REAL_R2') !== 'true'
        || ! is_string($baseURL)
        || ! in_array(parse_url($baseURL, PHP_URL_HOST), ['localhost', '127.0.0.1', '[::1]'], true)
        || rtrim($baseURL, '/') !== rtrim(config('app.url'), '/')
        || ! is_string($runId) || ! Str::isUuid($runId)
        || ! is_array($disk) || ($disk['driver'] ?? null) !== 's3'
        || ! is_string($endpoint) || parse_url($endpoint, PHP_URL_SCHEME) !== 'https'
        || ! preg_match('/^[a-f0-9]{32}\.r2\.cloudflarestorage\.com$/D', parse_url($endpoint, PHP_URL_HOST) ?: '')
        || ! is_string($disk['bucket'] ?? null)
        || ! preg_match('/^[a-z0-9][a-z0-9-]*-(dev|test)$/D', $disk['bucket'])
        || ! is_string($disk['key'] ?? null) || trim($disk['key']) === ''
        || ! is_string($disk['secret'] ?? null) || trim($disk['secret']) === '') {
        throw new LogicException('Real R2 tests require explicit opt-in, this local project and a configured R2 development bucket.');
    }

    config(['filesystems.disks.s3.http' => ['connect_timeout' => 5, 'timeout' => 15]]);
    $prefix = 'playwright/r2/'.$runId;
    $storage = app(FileStorageContract::class);
    $operation = $input['operation'] ?? null;

    $result = match ($operation) {
        'upload' => uploadStorageTestImage($input, $storage, $prefix),
        'read' => readStorageTestImage($input, $storage, $prefix),
        'delete' => deleteStorageTestImage($input, $storage, $prefix),
        'cleanup' => cleanupStorageTestImages($storage, $prefix),
        default => throw new InvalidArgumentException('Unsupported R2 test operation.'),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'error_type' => $exception::class,
        'storage_operation' => $exception instanceof FileStorageException ? $exception->operation : null,
    ], JSON_THROW_ON_ERROR));
    exit(1);
}

/** @param array<string, mixed> $input
 * @return array{key: string, signed_url: string}
 */
function uploadStorageTestImage(array $input, FileStorageContract $storage, string $prefix): array
{
    $encoded = $input['imageBase64'] ?? null;
    $contents = is_string($encoded) ? base64_decode($encoded, true) : false;
    if ($contents === false || strlen($contents) > 4096
        || ! str_starts_with($contents, "\x89PNG\r\n\x1a\n")) {
        throw new InvalidArgumentException('A small PNG fixture is required.');
    }

    $file = UploadedFile::fake()->createWithContent('product.png', $contents);
    $key = $storage->store($file, $prefix);

    return ['key' => $key, 'signed_url' => $storage->temporaryUrl($key, now()->addMinutes(5))];
}

/** @param array<string, mixed> $input
 * @return array{exists: bool, sha256: string}
 */
function readStorageTestImage(array $input, FileStorageContract $storage, string $prefix): array
{
    $key = ownedStorageTestKey($input, $prefix);

    return ['exists' => $storage->exists($key), 'sha256' => hash('sha256', $storage->read($key))];
}

/** @param array<string, mixed> $input
 * @return array{exists: bool}
 */
function deleteStorageTestImage(array $input, FileStorageContract $storage, string $prefix): array
{
    $key = ownedStorageTestKey($input, $prefix);
    $storage->delete($key);

    return ['exists' => $storage->exists($key)];
}

/** @return array{deleted: int, remaining: int} */
function cleanupStorageTestImages(FileStorageContract $storage, string $prefix): array
{
    $keys = Storage::disk('s3')->files($prefix);
    foreach ($keys as $key) {
        ownedStorageTestKey(['key' => $key], $prefix);
        $storage->delete($key);
    }

    return ['deleted' => count($keys), 'remaining' => count(Storage::disk('s3')->files($prefix))];
}

/** @param array<string, mixed> $input */
function ownedStorageTestKey(array $input, string $prefix): string
{
    $key = $input['key'] ?? null;
    if (! is_string($key) || ! preg_match('~^'.preg_quote($prefix, '~').'/[A-Za-z0-9]{40}\.png$~D', $key)) {
        throw new LogicException('Refusing to access an object outside this R2 test run.');
    }

    return $key;
}
