<?php

declare(strict_types=1);

namespace App\Modules\Auth\Repositories;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Repositories\Contracts\UserRepositoryContract;

class UserRepository implements UserRepositoryContract
{
    public function findByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->lockForUpdate()->first();
    }
}
