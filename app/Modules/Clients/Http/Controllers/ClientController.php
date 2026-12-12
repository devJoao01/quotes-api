<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clients\Http\Requests\ClientIdentifierRequest;
use App\Modules\Clients\Http\Requests\IndexClientRequest;
use App\Modules\Clients\Http\Requests\StoreClientRequest;
use App\Modules\Clients\Http\Requests\UpdateClientRequest;
use App\Modules\Clients\Http\Resources\ClientResource;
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

    public function show(ClientIdentifierRequest $request): JsonResponse
    {
        $client = $this->clientService->show($request->clientId());

        return ClientResource::make($client)
            ->additional(['message' => __('clients.retrieved')])
            ->response();
    }

    public function update(UpdateClientRequest $request): JsonResponse
    {
        $client = $this->clientService->update($request->clientId(), $request->validated());

        return ClientResource::make($client)
            ->additional(['message' => __('clients.updated')])
            ->response();
    }

    public function destroy(ClientIdentifierRequest $request): JsonResponse
    {
        $this->clientService->destroy($request->clientId());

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
