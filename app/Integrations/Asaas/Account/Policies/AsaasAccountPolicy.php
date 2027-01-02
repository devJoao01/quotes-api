<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Account\Policies;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Modules\Auth\Models\User;
use Illuminate\Auth\Access\Response;

class AsaasAccountPolicy
{
    public function view(User $user, AsaasAccount $asaasAccount): Response
    {
        return $asaasAccount->user()->whereKey($user->getKey())->exists()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function delete(User $user, AsaasAccount $asaasAccount): Response
    {
        return $this->view($user, $asaasAccount);
    }
}
