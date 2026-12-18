<?php

declare(strict_types=1);

namespace App\Integrations\Storage\Providers;

use App\Integrations\Storage\Adapters\R2FileStorage;
use App\Integrations\Storage\Contracts\FileStorageContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\ServiceProvider;

class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(FileStorageContract::class, fn (Application $app): R2FileStorage => new R2FileStorage(
            $app->make(FilesystemManager::class)->disk('s3'),
        ));
    }
}
