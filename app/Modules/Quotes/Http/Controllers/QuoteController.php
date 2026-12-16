<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Quotes\Http\Requests\ApprovalQuoteRequest;
use App\Modules\Quotes\Http\Requests\DecideQuoteRequest;
use App\Modules\Quotes\Http\Requests\IndexQuoteRequest;
use App\Modules\Quotes\Http\Requests\SendQuoteRequest;
use App\Modules\Quotes\Http\Requests\StoreQuoteRequest;
use App\Modules\Quotes\Http\Requests\UpdateQuoteRequest;
use App\Modules\Quotes\Http\Resources\QuoteResource;
use App\Modules\Quotes\Http\Resources\QuoteVersionResource;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Services\QuoteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class QuoteController extends Controller
{
    public function __construct(private readonly QuoteService $quoteService) {}

    public function index(IndexQuoteRequest $request): JsonResponse
    {
        $quotes = $this->quoteService->index($request->validated());
        $quotes->appends($request->safe()->only(['per_page']));

        return QuoteResource::collection($quotes)
            ->additional(['message' => __('quotes.listed')])
            ->response();
    }

    public function store(StoreQuoteRequest $request): JsonResponse
    {
        $quote = $this->quoteService->create($request->validated());

        return QuoteResource::make($quote)
            ->additional(['message' => __('quotes.created')])
            ->response()
            ->setStatusCode(201);
    }

    public function update(UpdateQuoteRequest $request, Quote $quote): JsonResponse
    {
        return QuoteResource::make($this->quoteService->update($quote, $request->validated()))
            ->additional(['message' => __('quotes.updated')])
            ->response();
    }

    public function destroy(Quote $quote): JsonResponse
    {
        $this->quoteService->destroy($quote);

        return response()->json(['message' => __('quotes.deleted')]);
    }

    public function pdf(Quote $quote): Response
    {
        return $this->quoteService->pdf($quote)->download('orcamento-'.$quote->id.'.pdf');
    }

    public function materialsPdf(Quote $quote): Response
    {
        return $this->quoteService->materialsPdf($quote)->download('materiais-orcamento-'.$quote->id.'.pdf');
    }

    public function send(SendQuoteRequest $request, Quote $quote): JsonResponse
    {
        return response()->json([
            'data' => $this->quoteService->send($quote, $request->boolean('send_whatsapp')),
            'message' => __('quotes.sent'),
        ]);
    }

    public function sharedPdf(ApprovalQuoteRequest $request, Quote $quote): Response
    {
        return $this->quoteService->sharedPdf($quote, (int) $request->validated('version'))
            ->stream('orcamento-'.$quote->id.'.pdf');
    }

    public function approval(ApprovalQuoteRequest $request, Quote $quote): JsonResponse
    {
        return QuoteVersionResource::make($this->quoteService->approval($quote, (int) $request->validated('version')))
            ->additional(['message' => __('quotes.retrieved')])->response();
    }

    public function decide(DecideQuoteRequest $request, Quote $quote): JsonResponse
    {
        return QuoteVersionResource::make($this->quoteService->decide($quote, $request->validated()))
            ->additional(['message' => __('quotes.decision_recorded')])->response();
    }

    public function show(Quote $quote): JsonResponse
    {
        $quote = $this->quoteService->show($quote);

        return QuoteResource::make($quote)
            ->additional(['message' => __('quotes.retrieved')])
            ->response();
    }
}
