<?php

declare(strict_types=1);

namespace App\Modules\Materials\Services;

use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Integrations\Storage\Exceptions\FileStorageException;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\Contracts\MaterialsRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class MaterialsService
{
    public function __construct(
        private readonly MaterialsRepositoryContract $materialsRepository,
        private readonly FileStorageContract $fileStorage,
        private readonly QuoteRepositoryContract $quoteRepository,
    ) {}

    /**
     * @param  array{query?: string|null, per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, QuoteMaterial>
     */
    public function index(Quote $quote, array $filters): LengthAwarePaginator
    {
        return $this->materialsRepository->paginateForQuote(
            $quote, (int) ($filters['per_page'] ?? 15), (int) ($filters['page'] ?? 1), $filters['query'] ?? null,
        );
    }

    /** @param array<string, mixed> $data */
    public function create(Quote $quote, array $data): QuoteMaterial
    {
        $imageKey = $this->storeImage($quote, $data['image'] ?? null);

        try {
            return DB::transaction(function () use ($quote, $data, $imageKey): QuoteMaterial {
                $quote = $this->materialsRepository->lockQuote($quote);

                return $this->materialsRepository->create($quote, [
                    ...Arr::only($data, ['name', 'quantity']), 'image_key' => $imageKey,
                ]);
            });
        } catch (Throwable $exception) {
            $this->deleteImage($imageKey);

            throw $exception;
        }
    }

    /** @param array<string, mixed> $data */
    public function update(Quote $quote, QuoteMaterial $material, array $data): QuoteMaterial
    {
        $imageKey = $this->storeImage($quote, $data['image'] ?? null);

        try {
            return DB::transaction(function () use ($quote, $material, $data, $imageKey): QuoteMaterial {
                $quote = $this->materialsRepository->lockQuote($quote);
                $material = $this->materialsRepository->lockMaterial($quote, $material);
                $changes = Arr::only($data, ['name', 'quantity']);

                if ($imageKey !== null || ($data['remove_image'] ?? false)) {
                    $oldKey = $material->image_key;
                    $changes['image_key'] = $imageKey;
                    DB::afterCommit(fn () => $this->deleteImage($oldKey));
                }

                return $this->materialsRepository->update($material, $changes);
            });
        } catch (Throwable $exception) {
            $this->deleteImage($imageKey);

            throw $exception;
        }
    }

    public function destroy(Quote $quote, QuoteMaterial $material): void
    {
        DB::transaction(function () use ($quote, $material): void {
            $quote = $this->materialsRepository->lockQuote($quote);
            $material = $this->materialsRepository->lockMaterial($quote, $material);
            $imageKey = $material->image_key;
            $this->materialsRepository->delete($material);
            DB::afterCommit(fn () => $this->deleteImage($imageKey));
        });
    }

    private function storeImage(Quote $quote, ?UploadedFile $image): ?string
    {
        return $image === null ? null : $this->fileStorage->store($image, 'materials/'.$quote->getKey());
    }

    private function deleteImage(?string $imageKey): void
    {
        if ($imageKey === null) {
            return;
        }

        try {
            $this->fileStorage->delete($imageKey);
        } catch (FileStorageException $exception) {
            Log::warning('materials.image_cleanup_failed', ['image_key' => $imageKey]);
            report($exception);
        }
    }

    public function pdfForQuote(Quote $quote): PdfDocument
    {
        return Pdf::loadView('materials.pdf', [
            'quote' => $quote,
            'materials' => $this->materialsRepository->forQuote($quote),
        ]);
    }

    public function sharedPdf(Quote $quote, int $versionId): PdfDocument
    {
        $version = $this->quoteRepository->findPublishedVersionWithItems($quote, $versionId);

        if ($quote->cancellation_exists || $version === null) {
            throw (new ModelNotFoundException)->setModel(Quote::class, [$quote->getKey()]);
        }

        $materials = $this->materialsRepository->forQuote($quote);
        if ($materials->isEmpty()) {
            throw (new ModelNotFoundException)->setModel(QuoteMaterial::class, [$quote->getKey()]);
        }

        return Pdf::loadView('materials.pdf', ['quote' => $quote, 'version' => $version, 'materials' => $materials]);
    }
}
