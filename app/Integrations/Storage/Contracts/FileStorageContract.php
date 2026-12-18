<?php

declare(strict_types=1);

namespace App\Integrations\Storage\Contracts;

use DateTimeInterface;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;

interface FileStorageContract
{
    /** Return the stored object key, suitable for persistence in the database. */
    public function store(File|UploadedFile $file, string $directory): string;

    public function read(string $key): string;

    public function exists(string $key): bool;

    public function delete(string $key): void;

    public function temporaryUrl(string $key, DateTimeInterface $expiresAt): string;
}
