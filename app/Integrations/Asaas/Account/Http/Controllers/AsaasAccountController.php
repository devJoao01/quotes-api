<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Account\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Account\Http\Requests\ConnectAsaasAccountRequest;
use App\Integrations\Asaas\Account\Http\Resources\AsaasAccountResource;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Account\Services\AsaasAccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AsaasAccountController extends Controller
{
    public function __construct(private readonly AsaasAccountService $service) {}

    public function index(Request $request): JsonResponse
    {
        return AsaasAccountResource::collection($request->user()->asaasAccounts()->orderBy('id')->get())
            ->additional(['message' => __('asaas.listed')])->response()
            ->header('Cache-Control', 'no-store, private');
    }

    public function store(ConnectAsaasAccountRequest $request): JsonResponse
    {
        $account = $this->service->connect($request->user(), $request->validated());

        return AsaasAccountResource::make($account)
            ->additional(['message' => __('asaas.connected')])->response()
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(AsaasAccount $asaasAccount): JsonResponse
    {
        Gate::authorize('delete', $asaasAccount);
        $this->service->disconnect($asaasAccount);

        return response()->json(['message' => __('asaas.disconnected')])
            ->header('Cache-Control', 'no-store, private');
    }
}
