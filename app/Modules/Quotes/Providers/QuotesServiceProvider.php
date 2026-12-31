<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Providers;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Policies\QuotePolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class QuotesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Gate::policy(Quote::class, QuotePolicy::class);

        Route::bind('quote', function (string $value): Quote {
            $identifier = filter_var(ltrim($value, '0'), FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX],
            ]);

            if ($identifier === false) {
                throw (new ModelNotFoundException)->setModel(Quote::class, [$value]);
            }

            return Quote::query()->findOrFail($identifier);
        });
    }
}
