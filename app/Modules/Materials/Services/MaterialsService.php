<?php

declare(strict_types=1);

namespace App\Modules\Materials\Services;

use App\Modules\Materials\Repositories\Contracts\MaterialsRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;

class MaterialsService
{
    public function __construct(private readonly MaterialsRepositoryContract $materialsRepository) {}

    public function pdfForQuote(Quote $quote): PdfDocument
    {
        return Pdf::loadView('materials.pdf', [
            'quote' => $quote,
            'materials' => $this->materialsRepository->forQuote($quote),
        ]);
    }
}
