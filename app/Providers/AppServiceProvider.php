<?php

namespace App\Providers;

use App\Modules\Clients\Models\Client;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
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

        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(5)
                ->by($request->ip())
                ->response(function (Request $request, array $headers): JsonResponse {
                    return response()->json([
                        'message' => __('auth.throttle', ['seconds' => $headers['Retry-After']]),
                    ], 429, $headers);
                });
        });
    }
}
