<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Modules\Auth\Exceptions\InvalidCredentialsException;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\AuthService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Auth tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_login_returns_public_user_data_and_a_token_stored_only_as_a_hash(): void
    {
        $user = User::factory()->create();
        $passwordHash = $user->password;

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);
        $response->assertExactJson([
            'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            'token' => $token,
        ]);

        [$tokenId, $secret] = explode('|', $token, 2);
        $storedToken = $user->tokens()->sole();

        $this->assertSame((int) $tokenId, $storedToken->id);
        $this->assertSame(hash('sha256', $secret), $storedToken->token);
        $this->assertNotSame($secret, $storedToken->token);
        $this->assertNotSame('password', $passwordHash);
        $this->assertTrue(Hash::check('password', $passwordHash));
        $this->assertSame($passwordHash, $user->fresh()->password);

        $this->requestWithToken('GET', '/api/v1/auth/me', $token)
            ->assertOk()
            ->assertExactJson([
                'data' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
            ]);
    }

    public function test_tokens_keep_the_legacy_user_type_and_authenticate_after_the_model_move(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('before-modularization');
        $storedToken = $token->accessToken->fresh();

        $this->assertSame('App\\Models\\User', $storedToken->tokenable_type);
        $this->assertInstanceOf(User::class, $storedToken->tokenable);
        $this->assertTrue($storedToken->tokenable->is($user));

        $this->requestWithToken('GET', '/api/v1/auth/me', $token->plainTextToken)
            ->assertOk()->assertJsonPath('data.id', $user->id);
        $this->requestWithToken('POST', '/api/v1/auth/logout', $token->plainTextToken)->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $storedToken->id]);
    }

    public function test_login_succeeds_after_a_token_authenticated_request_in_the_same_application(): void
    {
        $user = User::factory()->create();
        $credentials = ['email' => $user->email, 'password' => 'password'];

        $firstLogin = $this->postJson('/api/v1/auth/login', $credentials)->assertOk();
        $firstToken = $firstLogin->json('token');
        $storedToken = $user->tokens()->sole();

        $this->requestWithToken('GET', '/api/v1/auth/me', $firstToken)
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
        $this->assertSame('sanctum', Auth::getDefaultDriver());

        $secondLogin = $this->postJson('/api/v1/auth/login', $credentials)
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);

        $this->assertNotSame($firstToken, $secondLogin->json('token'));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $storedToken->id]);
        $this->assertSame(1, $user->tokens()->count());
        $this->requestWithToken('GET', '/api/v1/auth/me', $firstToken)->assertUnauthorized();
        $this->requestWithToken('GET', '/api/v1/auth/me', $secondLogin->json('token'))->assertOk();
    }

    public function test_login_rehashes_an_outdated_password_after_validating_credentials(): void
    {
        $this->app['config']->set('hashing.driver', 'bcrypt');
        $this->app['config']->set('hashing.bcrypt.rounds', 6);
        Hash::forgetDrivers();
        $user = User::factory()->create();
        $passwordHash = $user->password;
        $oldToken = $user->createToken('old-device');

        $this->app['config']->set('hashing.bcrypt.rounds', 7);
        Hash::forgetDrivers();
        $this->assertTrue(Hash::needsRehash($passwordHash));

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $updatedHash = $user->fresh()->password;
        $this->assertNotSame($passwordHash, $updatedHash);
        $this->assertTrue(Hash::check('password', $updatedHash));
        $this->assertFalse(Hash::needsRehash($updatedHash));
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldToken->accessToken->id]);
        $this->assertSame(1, $user->tokens()->count());
        $this->requestWithToken('GET', '/api/v1/auth/me', $response->json('token'))->assertOk();
    }

    public function test_invalid_login_does_not_rehash_an_outdated_password_or_revoke_tokens(): void
    {
        $this->app['config']->set('hashing.driver', 'bcrypt');
        $this->app['config']->set('hashing.bcrypt.rounds', 6);
        Hash::forgetDrivers();
        $user = User::factory()->create();
        $passwordHash = $user->password;
        $token = $user->createToken('existing');

        $this->app['config']->set('hashing.bcrypt.rounds', 7);
        Hash::forgetDrivers();
        $this->assertTrue(Hash::needsRehash($passwordHash));

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])
            ->assertUnauthorized()
            ->assertExactJson(['message' => __('auth.failed')]);

        $this->assertSame($passwordHash, $user->fresh()->password);
        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $token->accessToken->id,
            'token' => $token->accessToken->token,
        ]);
        $this->requestWithToken('GET', '/api/v1/auth/me', $token->plainTextToken)->assertOk();
    }

    public function test_login_revokes_previous_tokens_and_preserves_other_users_tokens(): void
    {
        $user = User::factory()->create();
        $oldToken = $user->createToken('old-device');
        $secondToken = $user->createToken('another-device');
        $otherUser = User::factory()->create();
        $otherToken = $otherUser->createToken('other-user');

        $response = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $oldToken->accessToken->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $secondToken->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
        $this->assertSame(1, $user->tokens()->count());

        $this->requestWithToken('GET', '/api/v1/auth/me', $oldToken->plainTextToken)->assertUnauthorized();
        $this->requestWithToken('GET', '/api/v1/auth/me', $response->json('token'))->assertOk();
        $this->requestWithToken('GET', '/api/v1/auth/me', $otherToken->plainTextToken)
            ->assertOk()
            ->assertJsonPath('data.id', $otherUser->id);
    }

    public function test_login_service_throws_for_a_wrong_password_and_preserves_existing_tokens(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('existing');

        $this->expectException(InvalidCredentialsException::class);

        try {
            $this->app->make(AuthService::class)->login([
                'email' => $user->email,
                'password' => 'wrong-password',
            ]);
        } finally {
            $this->assertSame(1, $user->tokens()->count());
            $this->assertDatabaseHas('personal_access_tokens', [
                'id' => $token->accessToken->id,
                'token' => $token->accessToken->token,
            ]);
        }
    }

    public function test_login_service_throws_for_an_unknown_email(): void
    {
        $email = fake()->unique()->safeEmail();
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->expectException(InvalidCredentialsException::class);

        $this->app->make(AuthService::class)->login([
            'email' => $email,
            'password' => 'password',
        ]);
    }

    public function test_invalid_login_preserves_the_existing_token(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('existing');

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])
            ->assertUnauthorized()
            ->assertExactJson(['message' => __('auth.failed')]);

        $this->assertSame(1, $user->tokens()->count());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
        $this->requestWithToken('GET', '/api/v1/auth/me', $token->plainTextToken)->assertOk();
    }

    public function test_unknown_email_returns_the_same_invalid_credentials_response(): void
    {
        $email = fake()->unique()->safeEmail();
        $this->assertDatabaseMissing('users', ['email' => $email]);

        $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => 'password'])
            ->assertUnauthorized()
            ->assertExactJson(['message' => __('auth.failed')]);

        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    /**
     * @param  array<string, mixed>  $credentials
     * @param  list<string>  $errors
     */
    #[DataProvider('invalidCredentials')]
    public function test_login_validates_credentials(array $credentials, array $errors): void
    {
        $this->postJson('/api/v1/auth/login', $credentials)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($errors)
            ->assertJsonMissingPath('token');
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function invalidCredentials(): array
    {
        return [
            'required fields' => [[], ['email', 'password']],
            'invalid email' => [['email' => 'invalid-email', 'password' => 'password'], ['email']],
            'email must be a string' => [['email' => ['user@example.test'], 'password' => 'password'], ['email']],
            'password must be a string' => [['email' => 'user@example.test', 'password' => 123456], ['password']],
            'empty password' => [['email' => 'user@example.test', 'password' => ''], ['password']],
        ];
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $user = User::factory()->create();
        $currentToken = $user->createToken('current');
        $otherToken = $user->createToken('other');

        $this->assertSame('Sessão encerrada com sucesso.', __('auth.logout'));
        $this->requestWithToken('POST', '/api/v1/auth/logout', $currentToken->plainTextToken)
            ->assertOk()
            ->assertExactJson(['message' => __('auth.logout')]);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $currentToken->accessToken->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $otherToken->accessToken->id]);
        $this->requestWithToken('GET', '/api/v1/auth/me', $currentToken->plainTextToken)->assertUnauthorized();
        $this->requestWithToken('POST', '/api/v1/auth/logout', $currentToken->plainTextToken)->assertUnauthorized();
        $this->requestWithToken('GET', '/api/v1/auth/me', $otherToken->plainTextToken)->assertOk();
    }

    #[DataProvider('protectedEndpoints')]
    public function test_protected_endpoints_require_a_token(string $method, string $uri): void
    {
        $this->json($method, $uri)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location');
    }

    #[DataProvider('protectedEndpoints')]
    public function test_protected_endpoints_reject_a_tampered_token(string $method, string $uri): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('tampered');

        $this->requestWithToken($method, $uri, $token->plainTextToken.'tampered')->assertUnauthorized();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    #[DataProvider('protectedEndpoints')]
    public function test_protected_endpoints_reject_an_expired_token(string $method, string $uri): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('expired', ['*'], now()->subMinute());

        $this->requestWithToken($method, $uri, $token->plainTextToken)->assertUnauthorized();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function protectedEndpoints(): array
    {
        return [
            'me' => ['GET', '/api/v1/auth/me'],
            'logout' => ['POST', '/api/v1/auth/logout'],
        ];
    }

    public function test_protected_endpoints_return_json_without_accept_or_with_html_accept(): void
    {
        foreach ([[], ['Accept' => 'text/html']] as $headers) {
            $this->get('/api/v1/auth/me', $headers)
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertHeaderMissing('Location')
                ->assertJsonStructure(['message']);

            $this->post('/api/v1/auth/logout', [], $headers)
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertHeaderMissing('Location')
                ->assertJsonStructure(['message']);
        }
    }

    public function test_login_errors_return_json_without_accept_or_with_html_accept(): void
    {
        $user = User::factory()->create();

        foreach ([[], ['Accept' => 'text/html']] as $headers) {
            $this->post('/api/v1/auth/login', [], $headers)
                ->assertUnprocessable()
                ->assertHeader('Content-Type', 'application/json')
                ->assertJsonValidationErrors(['email', 'password']);

            $this->post('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'wrong-password',
            ], $headers)
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => __('auth.failed')]);
        }
    }

    public function test_login_is_limited_to_five_attempts_per_minute_per_ip(): void
    {
        $this->freezeTime();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/api/v1/auth/login', [])
                ->assertUnprocessable()
                ->assertHeader('X-RateLimit-Limit', '5')
                ->assertHeader('X-RateLimit-Remaining', (string) (4 - $attempt));
        }

        foreach ([[], ['Accept' => 'text/html']] as $headers) {
            $response = $this->post('/api/v1/auth/login', [
                'email' => 'different@example.test',
                'password' => 'password',
            ], $headers)
                ->assertStatus(429)
                ->assertHeader('Content-Type', 'application/json')
                ->assertHeader('X-RateLimit-Limit', '5')
                ->assertHeader('X-RateLimit-Remaining', '0')
                ->assertHeader('Retry-After', '60')
                ->assertHeader('X-RateLimit-Reset', (string) now()->addMinute()->timestamp);

            $response->assertExactJson([
                'message' => 'Muitas tentativas de login. Tente novamente em 60 segundos.',
            ]);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.11'])
            ->post('/api/v1/auth/login', [])
            ->assertUnprocessable();

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])
            ->post('/api/v1/auth/login', [])
            ->assertUnprocessable();
    }

    /**
     * @return TestResponse<Response>
     */
    private function requestWithToken(string $method, string $uri, string $token): TestResponse
    {
        Auth::forgetGuards();

        return $this->json($method, $uri, [], ['Authorization' => 'Bearer '.$token]);
    }
}
