<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Payment\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use Illuminate\Validation\ValidationException;
use LogicException;

class AsaasPaymentRecoveryService
{
    public function __construct(
        private readonly AsaasPaymentQueryService $query,
        private readonly AsaasPaymentCreationService $creation,
        private readonly AsaasClientFactory $factory,
    ) {}

    public function recover(AsaasAccount $account, AsaasPayment $payment): AsaasPayment
    {
        $payment = $this->creation->prepareRecovery($this->query->find($account, $payment));
        if ($payment->creation_status === 'created') {
            return $payment;
        }
        try {
            $remote = $this->factory->payment($payment->account)->findByReference($payment->external_reference);
        } catch (LogicException) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
        if ($remote === null) {
            throw ValidationException::withMessages(['payment' => __('asaas.payment_recovery_missing')])->status(409);
        }

        return $this->creation->recover($payment, $remote);
    }
}
