<?php

namespace App\Integrations\Asaas\Webhook\Jobs;

use App\Integrations\Asaas\Webhook\Models\AsaasWebhookEvent;
use App\Integrations\Asaas\Webhook\Services\AsaasWebhookProcessor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Throwable;

class ProcessAsaasWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 0;

    public int $maxExceptions = 5;

    public int $timeout = 45;

    public function __construct(public readonly int $eventId, public readonly int $accountId)
    {
        $this->onConnection('asaas_webhooks')->onQueue('asaas-webhooks')->beforeCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 300];
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('asaas-account:'.$this->accountId))->shared()->releaseAfter(5)->expireAfter(60)];
    }

    public function handle(AsaasWebhookProcessor $processor): void
    {
        $processor->process($this->eventId, $this->accountId);
    }

    public function failed(?Throwable $exception): void
    {
        AsaasWebhookEvent::query()->whereKey($this->eventId)->where('asaas_account_id', $this->accountId)
            ->whereIn('status', ['pending', 'error'])->update(['status' => 'error', 'last_error' => 'processing_failed']);
    }
}
