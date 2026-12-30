<?php

declare(strict_types=1);

namespace App\Modules\Clients\Policies;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Auth\Access\Response;

class ClientPolicy
{
    public function view(User $user, Client $client): Response
    {
        return $client->user()->whereKey($user->getKey())->exists()
            ? Response::allow()
            : Response::denyAsNotFound(__('clients.not_found'));
    }

    public function update(User $user, Client $client): Response
    {
        return $this->view($user, $client);
    }

    public function delete(User $user, Client $client): Response
    {
        return $this->view($user, $client);
    }
}
