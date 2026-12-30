<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Policies;

use App\Modules\Auth\Models\User;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Auth\Access\Response;

class QuotePolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function view(User $user, Quote $quote): Response
    {
        return $quote->client()->where('user_id', $user->getAuthIdentifier())->exists()
            ? Response::allow()
            : Response::denyAsNotFound(__('quotes.not_found'));
    }

    public function update(User $user, Quote $quote): Response
    {
        return $this->view($user, $quote);
    }

    public function delete(User $user, Quote $quote): Response
    {
        return $this->view($user, $quote);
    }

    public function send(User $user, Quote $quote): Response
    {
        return $this->view($user, $quote);
    }
}
