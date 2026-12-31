<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Http\Requests\IndexClientQuoteRequest;
use App\Modules\Quotes\Http\Resources\ClientQuoteResource;
use App\Modules\Quotes\Services\ClientQuoteQueryService;
use Illuminate\Http\JsonResponse;

class ClientQuoteController extends Controller
{
    public function __construct(private readonly ClientQuoteQueryService $clientQuoteQueryService) {}

    public function index(IndexClientQuoteRequest $request, Client $client): JsonResponse
    {
        $quotes = $this->clientQuoteQueryService->index($client->getKey(), $request->validated(), (int) $request->user()->getAuthIdentifier());
        $quotes->appends($request->safe()->only(['per_page']));

        return ClientQuoteResource::collection($quotes)
            ->additional(['message' => __('clients.quotes_listed')])
            ->response();
    }
}
