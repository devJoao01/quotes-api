<?php

declare(strict_types=1);

namespace App\Modules\Auth\Repositories\Contracts;

use App\Modules\Auth\Models\User;
use App\Modules\Auth\Repositories\UserRepository;
use Illuminate\Container\Attributes\Bind;

#[Bind(UserRepository::class)]
interface UserRepositoryContract
{
    public function findByEmail(string $email): ?User;
}
