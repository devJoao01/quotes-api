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

        if ($key === false) {
            throw new FileStorageException('store');
        }

        return $key;
    }

    public function read(string $key): string
    {
        try {
            $contents = $this->disk->get($key);
        } catch (Throwable) {
            throw new FileStorageException('read');
        }

        if ($contents === null) {
            throw new FileStorageException('read');
        }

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

        if (! $deleted) {
            throw new FileStorageException('delete');
        }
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
