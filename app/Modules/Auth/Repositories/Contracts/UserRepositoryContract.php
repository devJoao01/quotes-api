<?php

declare(strict_types=1);

namespace App\Modules\Auth\Repositories\Contracts;

use App\Models\User;

interface UserRepositoryContract
{
    public function findByEmail(string $email): ?User;
}
