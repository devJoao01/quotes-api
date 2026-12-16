<?php

namespace App\Modules\Clients\Providers;

use App\Modules\Clients\Models\Client;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class ClientsServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Route::bind('client', function (string $value): Client {
            $identifier = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX],
            ]);

            if ($identifier === false) {
                throw (new ModelNotFoundException)->setModel(Client::class, [$value]);
            }

            return Client::query()->findOrFail($identifier);
        });
    }
}
