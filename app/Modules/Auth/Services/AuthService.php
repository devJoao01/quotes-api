<?php

declare(strict_types=1);

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Exceptions\InvalidCredentialsException;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Repositories\Contracts\UserRepositoryContract;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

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
            $provider = Auth::createUserProvider('users');

            if ($user === null || ! $provider->validateCredentials($user, $credentials)) {
                throw new InvalidCredentialsException;
            }

            $provider->rehashPasswordIfRequired($user, $credentials);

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
