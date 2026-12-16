<?php

namespace App\Providers;

use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Middleware\TrustProxies;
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
        if ($this->app->environment('local')) {
            TrustProxies::at(gethostbynamel('ngrok') ?: []);
        }

        foreach (['client' => Client::class, 'quote' => Quote::class] as $parameter => $model) {
            Route::bind($parameter, function (string $value) use ($model): Model {
                $identifier = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, [
                    'options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX],
                ]);

                if ($identifier === false) {
                    throw (new ModelNotFoundException)->setModel($model, [$value]);
                }

                return $model::query()->findOrFail($identifier);
            });
        }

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
