<?php

declare(strict_types=1);

namespace App\Integrations\Storage\Adapters;

use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Integrations\Storage\Exceptions\FileStorageException;
use DateTimeInterface;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Throwable;

class R2FileStorage implements FileStorageContract
{
    public function __construct(private readonly FilesystemAdapter $disk) {}

    public function store(File|UploadedFile $file, string $directory): string
    {
        try {
            $key = $this->disk->putFile($directory, $file, ['visibility' => 'private']);
        } catch (Throwable) {
            throw new FileStorageException('store');
        }

        throw_if($key === false, FileStorageException::class, 'store');

        return $key;
    }

    public function read(string $key): string
    {
        try {
            $contents = $this->disk->get($key);
        } catch (Throwable) {
            throw new FileStorageException('read');
        }

        throw_if($contents === null, FileStorageException::class, 'read');

        return $contents;
    }

    public function exists(string $key): bool
    {
        try {
            return $this->disk->exists($key);
        } catch (Throwable) {
            throw new FileStorageException('exists');
        }
    }

    public function delete(string $key): void
    {
        try {
            $deleted = $this->disk->delete($key);
        } catch (Throwable) {
            throw new FileStorageException('delete');
        }

        throw_unless($deleted, FileStorageException::class, 'delete');
    }

    public function temporaryUrl(string $key, DateTimeInterface $expiresAt): string
    {
        try {
            return $this->disk->temporaryUrl($key, $expiresAt);
        } catch (Throwable) {
            throw new FileStorageException('temporary_url');
        }
    }
}
