<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Account\Services;

use App\Integrations\Asaas\Account\Adapters\AsaasAccountAdapter;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Modules\Auth\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AsaasAccountService
{
    public function __construct(private readonly AsaasAccountAdapter $adapter) {}

    /** @param array{environment: string, api_key: string} $data */
    public function connect(User $user, array $data): AsaasAccount
    {
        $version = $user->asaasAccounts()->where('environment', $data['environment'])->value('connection_version');
        $identity = $this->adapter->identify($data['api_key'], $data['environment']);

        try {
            return DB::transaction(function () use ($user, $data, $identity, $version): AsaasAccount {
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $connection = $user->asaasAccounts()->firstOrNew(['environment' => $data['environment']]);

                if ($connection->connection_version !== $version) {
                    throw ValidationException::withMessages(['api_key' => __('asaas.connection_changed')]);
                }

                if ($connection->exists && collect($identity)->contains(
                    fn (string $value, string $attribute): bool => $connection->getAttribute($attribute) !== $value,
                )) {
                    throw ValidationException::withMessages(['api_key' => __('asaas.different_account')]);
                }

                $connection->fill([
                    ...$identity,
                    'api_key' => $data['api_key'],
                    'connection_version' => (string) Str::uuid(),
                    'verified_at' => now(),
                    'disconnected_at' => null,
                ])->save();

                return $connection;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['api_key' => __('asaas.account_unavailable')]);
        }
    }

    public function disconnect(AsaasAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
            $connection = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();

            $connection->forceFill([
                'api_key' => null,
                'webhook_token' => null,
                'connection_version' => (string) Str::uuid(),
                'disconnected_at' => $connection->disconnected_at ?? now(),
            ])->save();
        });
    }
}
