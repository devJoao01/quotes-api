<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Models\User;
use App\Modules\Auth\Exceptions\InvalidCredentialsException;
use App\Modules\Auth\Repositories\Contracts\UserRepositoryContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AuthService
{
    public function __construct(private readonly UserRepositoryContract $userRepository) {}

    /**
     * @param  array{email: string, password: string}  $credentials
     * @return array{user: User, token: string}
     */
    public function login(array $credentials): array
    {
        return DB::transaction(function () use ($credentials): array {
            $user = $this->userRepository->findByEmail($credentials['email']);

            if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
                throw new InvalidCredentialsException;
            }

            $user->tokens()->delete();
            $token = $user->createToken('api-access')->plainTextToken;

            return ['user' => $user, 'token' => $token];
        });
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }
}
