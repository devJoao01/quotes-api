<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Materials\Http\Requests\IndexMaterialRequest;
use App\Modules\Materials\Http\Requests\SharedMaterialsPdfRequest;
use App\Modules\Materials\Http\Requests\StoreMaterialRequest;
use App\Modules\Materials\Http\Requests\UpdateMaterialRequest;
use App\Modules\Materials\Http\Resources\MaterialResource;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Services\MaterialsService;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class MaterialsController extends Controller
{
    public function __construct(private readonly MaterialsService $materialsService) {}

    public function index(IndexMaterialRequest $request, Quote $quote): JsonResponse
    {
        $materials = $this->materialsService->index($quote, $request->validated());
        $materials->appends($request->safe()->only(['query', 'per_page']));

        return MaterialResource::collection($materials)
            ->additional(['message' => __('materials.listed')])->response()
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreMaterialRequest $request, Quote $quote): JsonResponse
    {
        return MaterialResource::make($this->materialsService->create($quote, $request->validated()))
            ->additional(['message' => __('materials.created')])->response()->setStatusCode(201)
            ->header('Cache-Control', 'private, no-store');
    }

    public function show(Quote $quote, QuoteMaterial $material): JsonResponse
    {
        return MaterialResource::make($material)->additional(['message' => __('materials.retrieved')])
            ->response()->header('Cache-Control', 'private, no-store');
    }

    public function update(UpdateMaterialRequest $request, Quote $quote, QuoteMaterial $material): JsonResponse
    {
        return MaterialResource::make($this->materialsService->update($quote, $material, $request->validated()))
            ->additional(['message' => __('materials.updated')])->response()
            ->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Quote $quote, QuoteMaterial $material): JsonResponse
    {
        $this->materialsService->destroy($quote, $material);

        return response()->json(['message' => __('materials.deleted')]);
    }

    public function pdfForQuote(Quote $quote): Response
    {
        return $this->materialsService->pdfForQuote($quote)
            ->download('materiais-orcamento-'.$quote->id.'.pdf');
    }

    public function sharedPdf(SharedMaterialsPdfRequest $request, Quote $quote): Response
    {
        return $this->materialsService->sharedPdf($quote, (int) $request->validated('version'))
            ->stream('materiais-orcamento-'.$quote->id.'.pdf');
    }
}
