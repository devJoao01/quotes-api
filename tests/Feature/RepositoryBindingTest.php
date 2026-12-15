<?php

namespace Tests\Feature;

use App\Modules\Auth\Repositories\Contracts\UserRepositoryContract;
use App\Modules\Auth\Repositories\UserRepository;
use App\Modules\Clients\Repositories\ClientRepository;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use App\Modules\Quotes\Repositories\QuoteRepository;
use Tests\TestCase;

class RepositoryBindingTest extends TestCase
{
    public function test_container_resolves_repository_contracts(): void
    {
        $this->assertInstanceOf(UserRepository::class, $this->app->make(UserRepositoryContract::class));
        $this->assertInstanceOf(ClientRepository::class, $this->app->make(ClientRepositoryContract::class));
        $this->assertInstanceOf(QuoteRepository::class, $this->app->make(QuoteRepositoryContract::class));
    }
}
