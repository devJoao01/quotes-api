<?php

namespace App\Providers;

use App\Modules\Auth\Repositories\Contracts\UserRepositoryContract;
use App\Modules\Auth\Repositories\UserRepository;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\ClientRepository;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use App\Modules\Quotes\Repositories\QuoteRepository;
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
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(UserRepositoryContract::class, UserRepository::class);
        $this->app->bind(ClientRepositoryContract::class, ClientRepository::class);
        $this->app->bind(QuoteRepositoryContract::class, QuoteRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Route::bind('client', function (string $value): Client {
            $identifier = ltrim($value, '0');
            $maximum = '9223372036854775807';

            if ($identifier === '' || ! ctype_digit($identifier)
                || strlen($identifier) > strlen($maximum)
                || (strlen($identifier) === strlen($maximum) && strcmp($identifier, $maximum) > 0)) {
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
