<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Sinpres\Services\SinpresCatalogService;
use App\Modules\Materials\Http\Requests\IndexMaterialSuggestionRequest;
use App\Modules\Materials\Http\Requests\ShowMaterialSuggestionRequest;
use App\Modules\Materials\Http\Resources\MaterialSuggestionResource;
use Illuminate\Http\JsonResponse;

class MaterialSuggestionController extends Controller
{
    public function __construct(private readonly SinpresCatalogService $catalogService) {}

    public function index(IndexMaterialSuggestionRequest $request): JsonResponse
    {
        $catalog = $this->catalogService->search($request->filters());

        return MaterialSuggestionResource::collection($catalog['data'])
            ->additional([
                'meta' => $catalog['meta'],
                'message' => __('materials.catalog_listed'),
            ])
            ->response();
    }

    public function show(ShowMaterialSuggestionRequest $request): JsonResponse
    {
        $material = $this->catalogService->find((int) $request->validated('code'));

        if ($material === null) {
            return response()->json(['message' => __('materials.catalog_not_found')], 404);
        }

        return MaterialSuggestionResource::make($material)
            ->additional(['message' => __('materials.catalog_retrieved')])
            ->response();
    }

    public function units(): JsonResponse
    {
        return response()->json([
            'data' => $this->catalogService->units(),
            'message' => __('materials.units_listed'),
        ]);
    }
}
