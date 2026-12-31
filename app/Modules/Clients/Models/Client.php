<?php

namespace App\Modules\Clients\Models;

use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Policies\ClientPolicy;
use App\Modules\Quotes\Models\Quote;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

#[Fillable(['name', 'document', 'email', 'phone', 'address'])]
#[UseFactory(ClientFactory::class)]
#[UsePolicy(ClientPolicy::class)]
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use HasFactory;

    use Searchable;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param Builder<static> $query */
    #[Scope]
    protected function ownedBy(Builder $query, int $userId): void
    {
        $query->where('user_id', $userId);
    }

    /** @return array{name: string, email: string|null, document: string|null} */
    public function toSearchableArray(): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'document' => $this->document,
        ];
    }

    /** @return HasMany<Quote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    /** @return HasMany<AsaasCustomer, $this> */
    public function asaasCustomers(): HasMany
    {
        return $this->hasMany(AsaasCustomer::class);
    }
}
