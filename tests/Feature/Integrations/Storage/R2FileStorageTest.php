<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Storage;

use App\Integrations\Storage\Adapters\R2FileStorage;
use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Integrations\Storage\Exceptions\FileStorageException;
use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class R2FileStorageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['filesystems.default' => 'local']);
        Storage::fake('local');
        Storage::fake('s3');
    }

    public function test_contract_uses_s3_for_private_upload_read_and_delete_without_using_the_default_disk(): void
    {
        $storage = $this->app->make(FileStorageContract::class);
        $file = UploadedFile::fake()->image('product.png');

        $this->assertInstanceOf(R2FileStorage::class, $storage);
        $key = $storage->store($file, 'materials/123');

        $this->assertStringStartsWith('materials/123/', $key);
        $this->assertStringEndsWith('.png', $key);
        $this->assertNotSame('materials/123/product.png', $key);
        $this->assertTrue($storage->exists($key));
        $this->assertSame($file->getContent(), $storage->read($key));
        $this->assertSame('private', Storage::disk('s3')->getVisibility($key));
        Storage::disk('local')->assertEmpty();

        $storage->delete($key);

        $this->assertFalse($storage->exists($key));
        Storage::disk('s3')->assertMissing($key);
    }

    public function test_uploads_with_the_same_original_filename_do_not_overwrite_each_other(): void
    {
        $storage = $this->app->make(FileStorageContract::class);
        $first = $storage->store(UploadedFile::fake()->createWithContent('product.txt', 'first'), 'materials/123');
        $second = $storage->store(UploadedFile::fake()->createWithContent('product.txt', 'second'), 'materials/123');

        $this->assertNotSame($first, $second);
        $this->assertSame('first', $storage->read($first));
        $this->assertSame('second', $storage->read($second));
    }

    public function test_storage_can_be_used_by_another_module(): void
    {
        $storage = $this->app->make(FileStorageContract::class);
        $key = $storage->store(UploadedFile::fake()->createWithContent('document.txt', 'document'), 'clients/456');

        $this->assertStringStartsWith('clients/456/', $key);
        $this->assertSame('document', $storage->read($key));
    }

    public function test_empty_file_is_read_without_being_mistaken_for_a_failure(): void
    {
        Storage::disk('s3')->put('materials/empty.txt', '');

        $this->assertSame('', $this->app->make(FileStorageContract::class)->read('materials/empty.txt'));
    }

    public function test_reading_a_missing_file_raises_an_integration_exception(): void
    {
        $this->expectException(FileStorageException::class);
        $this->expectExceptionMessage('File storage operation failed: read.');

        $this->app->make(FileStorageContract::class)->read('materials/missing.png');
    }

    public function test_deleting_an_already_missing_file_is_idempotent(): void
    {
        $storage = $this->app->make(FileStorageContract::class);
        $storage->delete('materials/missing.png');

        $this->assertFalse($storage->exists('materials/missing.png'));
    }

    public function test_temporary_url_preserves_the_requested_key_and_expiration(): void
    {
        $expiresAt = now()->addMinutes(5);
        $requestedKey = null;
        $requestedExpiration = null;
        Storage::disk('s3')->buildTemporaryUrlsUsing(function (string $key, DateTimeInterface $expiration) use (&$requestedKey, &$requestedExpiration): string {
            $requestedKey = $key;
            $requestedExpiration = $expiration;

            return 'https://storage.example.test/materials/product.png?signature=fake';
        });

        $url = $this->app->make(FileStorageContract::class)->temporaryUrl('materials/product.png', $expiresAt);

        $this->assertSame('materials/product.png', $requestedKey);
        $this->assertSame($expiresAt, $requestedExpiration);
        $this->assertSame('https://storage.example.test/materials/product.png?signature=fake', $url);
    }

    public function test_real_s3_driver_signs_an_r2_url_locally_with_fake_credentials(): void
    {
        config(['filesystems.disks.s3' => [
            'driver' => 's3',
            'key' => 'fake-r2-access-key',
            'secret' => 'fake-r2-secret',
            'region' => 'auto',
            'bucket' => 'test-bucket',
            'endpoint' => 'https://example-account.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => false,
            'throw' => false,
        ]]);
        Storage::forgetDisk('s3');

        $url = $this->app->make(FileStorageContract::class)->temporaryUrl('materials/product.png', now()->addMinutes(5));
        parse_str(parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('https', parse_url($url, PHP_URL_SCHEME));
        $this->assertSame('test-bucket.example-account.r2.cloudflarestorage.com', parse_url($url, PHP_URL_HOST));
        $this->assertSame('/materials/product.png', parse_url($url, PHP_URL_PATH));
        $this->assertSame('AWS4-HMAC-SHA256', $query['X-Amz-Algorithm']);
        $this->assertGreaterThanOrEqual(299, (int) $query['X-Amz-Expires']);
        $this->assertLessThanOrEqual(300, (int) $query['X-Amz-Expires']);
        $this->assertNotEmpty($query['X-Amz-Signature']);
        $this->assertStringNotContainsString('fake-r2-secret', $url);
    }

    #[DataProvider('failedReturnValues')]
    public function test_silent_disk_failures_are_reported(string $method, string $operation): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive($method)->once()->andReturn($method === 'get' ? null : false);
        $storage = new R2FileStorage($disk);

        $this->expectException(FileStorageException::class);
        $this->expectExceptionMessage('File storage operation failed: '.$operation.'.');

        match ($operation) {
            'store' => $storage->store(UploadedFile::fake()->createWithContent('test.txt', 'test'), 'materials'),
            'read' => $storage->read('materials/test.txt'),
            'delete' => $storage->delete('materials/test.txt'),
        };
    }

    /** @return array<string, array{string, string}> */
    public static function failedReturnValues(): array
    {
        return [
            'upload returns false' => ['putFile', 'store'],
            'read returns null' => ['get', 'read'],
            'delete returns false' => ['delete', 'delete'],
        ];
    }

    #[DataProvider('failedOperations')]
    public function test_provider_exceptions_are_translated_without_exposing_the_original_message(string $method, string $operation): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive($method)->once()->andThrow(new RuntimeException('fake-provider-secret'));
        $storage = new R2FileStorage($disk);

        try {
            match ($operation) {
                'store' => $storage->store(UploadedFile::fake()->createWithContent('test.txt', 'test'), 'materials'),
                'read' => $storage->read('materials/test.txt'),
                'exists' => $storage->exists('materials/test.txt'),
                'delete' => $storage->delete('materials/test.txt'),
                'temporary_url' => $storage->temporaryUrl('materials/test.txt', now()->addMinutes(5)),
            };
            $this->fail('Expected storage failure.');
        } catch (FileStorageException $exception) {
            $this->assertSame($operation, $exception->operation);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fake-provider-secret', $exception->getMessage());
        }
    }

    /** @return array<string, array{string, string}> */
    public static function failedOperations(): array
    {
        return [
            'upload throws' => ['putFile', 'store'],
            'read throws' => ['get', 'read'],
            'existence check throws' => ['exists', 'exists'],
            'delete throws' => ['delete', 'delete'],
            'temporary URL throws' => ['temporaryUrl', 'temporary_url'],
        ];
    }
}
