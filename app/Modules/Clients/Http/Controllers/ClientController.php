<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clients\Http\Requests\IndexClientQuoteRequest;
use App\Modules\Clients\Http\Requests\IndexClientRequest;
use App\Modules\Clients\Http\Requests\StoreClientRequest;
use App\Modules\Clients\Http\Requests\UpdateClientRequest;
use App\Modules\Clients\Http\Resources\ClientQuoteResource;
use App\Modules\Clients\Http\Resources\ClientResource;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Services\ClientService;
use Illuminate\Http\JsonResponse;

class ClientController extends Controller
{
    public function __construct(private readonly ClientService $clientService) {}

    public function index(IndexClientRequest $request): JsonResponse
    {
        $clients = $this->clientService->index($request->validated());
        $clients->appends($request->safe()->only(['search', 'per_page']));

        return ClientResource::collection($clients)
            ->additional(['message' => __('clients.listed')])
            ->response();
    }

    public function quotes(IndexClientQuoteRequest $request, Client $client): JsonResponse
    {
        $quotes = $this->clientService->quotes($client, $request->validated());
        $quotes->appends($request->safe()->only(['per_page']));

        return ClientQuoteResource::collection($quotes)
            ->additional(['message' => __('clients.quotes_listed')])
            ->response();
    }

    public function show(Client $client): JsonResponse
    {
        $client = $this->clientService->show($client->getKey());

        return ClientResource::make($client)
            ->additional(['message' => __('clients.retrieved')])
            ->response();
    }

    public function update(UpdateClientRequest $request, Client $client): JsonResponse
    {
        $client = $this->clientService->update($client->getKey(), $request->validated());

        return ClientResource::make($client)
            ->additional(['message' => __('clients.updated')])
            ->response();
    }

    public function destroy(Client $client): JsonResponse
    {
        $this->clientService->destroy($client->getKey());

        return response()->json(['message' => __('clients.deleted')]);
    }

    public function store(StoreClientRequest $request): JsonResponse
    {
        $client = $this->clientService->create($request->validated());

        return ClientResource::make($client)
            ->additional(['message' => __('clients.created')])
            ->response()
            ->setStatusCode(201);
    }
}
