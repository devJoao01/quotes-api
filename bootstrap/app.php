<?php

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Sinpres\Exceptions\SinpresRequestException;
use App\Integrations\Storage\Exceptions\FileStorageException;
use App\Modules\Auth\Exceptions\InvalidCredentialsException;
use App\Modules\Clients\Models\Client;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        apiPrefix: 'api/v1',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trimStrings(except: ['api_key']);
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_PROTO);

        $middleware->redirectGuestsTo(
            fn (Request $request): ?string => $request->is('api/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([InvalidCredentialsException::class, AsaasRequestException::class]);
        $exceptions->dontFlash(['api_key']);

        $exceptions->render(function (AsaasRequestException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            $authentication = $exception->category === 'authentication';
            $headers = $exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter];

            return response()->json([
                'message' => __($authentication ? 'asaas.invalid_credentials' : 'asaas.unavailable'),
            ], $authentication ? 422 : 503, $headers)->header('Cache-Control', 'no-store, private');
        });

        $exceptions->render(function (FileStorageException $exception, Request $request): ?JsonResponse {
            return $request->is('api/*')
                ? response()->json(['message' => __('materials.storage_unavailable')], 503)
                : null;
        });

        $exceptions->render(function (SinpresRequestException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            $headers = $exception->retryAfter === null ? [] : ['Retry-After' => (string) $exception->retryAfter];

            return response()->json(['message' => __('materials.catalog_unavailable')], 503, $headers);
        });

        $exceptions->render(function (InvalidCredentialsException $exception, Request $request): ?JsonResponse {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json(['message' => __('auth.failed')], 401);
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request): ?JsonResponse {
            $previous = $exception->getPrevious();

            if (! $request->is('api/*') || ! $previous instanceof ModelNotFoundException) {
                return null;
            }

            $message = match ($previous->getModel()) {
                Client::class => 'clients.not_found',
                Quote::class => 'quotes.not_found',
                QuoteMaterial::class => 'materials.not_found',
                default => null,
            };

            return $message === null ? null : response()->json(['message' => __($message)], 404);
        });

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
