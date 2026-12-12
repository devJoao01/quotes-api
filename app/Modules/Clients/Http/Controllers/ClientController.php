<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Http\Controllers\Controller;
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

    public function show(string $id): JsonResponse
    {
        $clientId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $client = $clientId === false ? null : $this->clientService->show($clientId);

        if ($client === null) {
            return response()->json(['message' => __('clients.not_found')], 404);
        }

        return ClientResource::make($client)
            ->additional(['message' => __('clients.retrieved')])
            ->response();
    }

    public function update(UpdateClientRequest $request, string $id): JsonResponse
    {
        $clientId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $client = $clientId === false ? null : $this->clientService->update($clientId, $request->validated());

        if ($client === null) {
            return response()->json(['message' => __('clients.not_found')], 404);
        }

        return ClientResource::make($client)
            ->additional(['message' => __('clients.updated')])
            ->response();
    }

    public function destroy(string $id): JsonResponse
    {
        $clientId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($clientId === false || ! $this->clientService->destroy($clientId)) {
            return response()->json(['message' => __('clients.not_found')], 404);
        }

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
