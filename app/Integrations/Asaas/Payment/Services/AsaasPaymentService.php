<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Payment\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Exceptions\AsaasConnectionChangedException;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class AsaasPaymentService
{
    public function __construct(
        private readonly AsaasClientFactory $factory,
        private readonly AsaasPaymentCreationService $creation,
    ) {}

    /** @param array{external_reference: string, amount_cents: int, due_date: string, description?: string|null} $data */
    public function create(AsaasAccount $account, AsaasCustomer $customer, array $data): AsaasPayment
    {
        $payment = $this->creation->claim($account, $customer, $data);
        if ($payment->creation_status === 'created') {
            return $payment;
        }

        try {
            $gateway = $this->factory->payment($payment->account);
        } catch (LogicException) {
            $this->creation->fail($payment, false);
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }

        try {
            $response = $gateway->create([
                'customer_external_id' => $payment->customer->external_id,
                'external_reference' => $payment->external_reference,
                'amount_cents' => $payment->amount_cents,
                'due_date' => $payment->due_date->format('Y-m-d'),
                'description' => $payment->description,
            ]);

            $result = $this->creation->complete($payment, $response);
            $result->wasRecentlyCreated = true;

            return $result;
        } catch (AsaasConnectionChangedException) {
            $this->creation->fail($payment, false);
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        } catch (AsaasRequestException $exception) {
            $this->creation->fail($payment, $exception->outcomeUnknown);
            throw $exception;
        } catch (Throwable $exception) {
            $this->creation->fail($payment, true);
            throw $exception;
        }
    }
}
