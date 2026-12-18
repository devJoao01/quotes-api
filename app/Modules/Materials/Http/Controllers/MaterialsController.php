<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Materials\Services\MaterialsService;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Http\Response;

class MaterialsController extends Controller
{
    public function __construct(private readonly MaterialsService $materialsService) {}

    public function pdfForQuote(Quote $quote): Response
    {
        return $this->materialsService->pdfForQuote($quote)
            ->download('materiais-orcamento-'.$quote->id.'.pdf');
    }
}
