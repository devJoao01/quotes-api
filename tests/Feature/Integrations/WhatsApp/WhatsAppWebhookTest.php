<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\WhatsApp;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppWebhookTest extends TestCase
{
    private const PATH = '/api/v1/webhooks/whatsapp';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Log::spy();
        config(['services.whatsapp' => [
            'app_secret' => 'fake-app-secret',
            'webhook_verify_token' => 'fake-verification-token',
            'phone_number_id' => '123456789',
            'access_token' => 'fake-access-token-not-for-signatures',
        ]]);
    }

    protected function tearDown(): void
    {
        Http::assertNothingSent();
        parent::tearDown();
    }

    public function test_guest_verifies_with_meta_dotted_query_and_receives_exact_plain_text_challenge(): void
    {
        $this->get(self::PATH.'?'.http_build_query([
            'hub.mode' => 'subscribe', 'hub.verify_token' => 'fake-verification-token', 'hub.challenge' => '000123',
        ]))->assertOk()->assertContent('000123')->assertHeader('Content-Type', 'text/plain; charset=UTF-8');
        $this->assertNoStatusLogs();
    }

    public function test_wrong_verification_token_is_forbidden_and_body_cannot_override_query(): void
    {
        $this->json('GET', self::PATH.'?'.http_build_query([
            'hub.mode' => 'subscribe', 'hub.verify_token' => 'wrong', 'hub.challenge' => 'test',
        ]), ['hub_verify_token' => 'fake-verification-token'])
            ->assertForbidden()->assertJsonPath('message', __('whatsapp.verification_failed'));
        $this->assertNoStatusLogs();
    }

    public function test_invalid_handshake_is_rejected(): void
    {
        $this->getJson(self::PATH.'?hub.mode=wrong')->assertUnprocessable();
        $this->getJson(self::PATH.'?hub.mode=subscribe&hub.verify_token=fake-verification-token')
            ->assertUnprocessable()->assertJsonValidationErrors('hub_challenge');
        $this->assertNoStatusLogs();
    }

    public function test_missing_configuration_fails_closed_without_exposing_secrets(): void
    {
        config(['services.whatsapp.webhook_verify_token' => null]);
        $this->getJson(self::PATH.'?hub.mode=subscribe&hub.verify_token=fake-verification-token&hub.challenge=1')
            ->assertServiceUnavailable()->assertJsonPath('message', __('whatsapp.webhook_not_configured'));
        config(['services.whatsapp.app_secret' => null]);
        $this->postJson(self::PATH, $this->payload())->assertServiceUnavailable()
            ->assertJsonPath('message', __('whatsapp.webhook_not_configured'));
        $this->assertNoStatusLogs();
    }

    #[DataProvider('invalidSignatures')]
    public function test_invalid_signature_is_rejected_before_logging(string $kind): void
    {
        $raw = json_encode($this->payload(), JSON_THROW_ON_ERROR);
        $signature = match ($kind) {
            'missing' => '',
            'malformed' => 'sha256=bad',
            'wrong secret' => 'sha256='.hash_hmac('sha256', $raw, 'other-secret'),
            'access token' => 'sha256='.hash_hmac('sha256', $raw, 'fake-access-token-not-for-signatures'),
            'tampered body' => 'sha256='.hash_hmac('sha256', $raw.' ', 'fake-app-secret'),
        };
        $this->rawPost($raw, $signature)->assertForbidden()
            ->assertJsonPath('message', __('whatsapp.invalid_signature'));
        $this->assertNoStatusLogs();
    }

    public static function invalidSignatures(): array
    {
        return array_map(fn (string $kind): array => [$kind], ['missing', 'malformed', 'wrong secret', 'access token', 'tampered body']);
    }

    #[DataProvider('statuses')]
    public function test_valid_raw_body_logs_only_safe_status_fields(string $status): void
    {
        $raw = json_encode($this->payload($status), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $this->rawPost($raw)->assertOk()->assertExactJson(['received' => true]);
        $context = ['provider_message_id' => 'wamid.fake-message', 'status' => $status, 'provider_timestamp' => '1760000000'];
        if ($status === 'failed') {
            $context['error_codes'] = [131047];
            Log::shouldHaveReceived('warning')->with('whatsapp.webhook.status', $context)->once();
            Log::shouldNotHaveReceived('info');

            return;
        }

        Log::shouldHaveReceived('info')->with('whatsapp.webhook.status', $context)->once();
        Log::shouldNotHaveReceived('warning');
    }

    public static function statuses(): array
    {
        return [['sent'], ['delivered'], ['read'], ['failed']];
    }

    public function test_all_statuses_in_a_batch_are_logged_and_duplicate_deliveries_are_acknowledged(): void
    {
        $payload = $this->payload();
        $payload['entry'][] = $this->payload('read')['entry'][0];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->rawPost($raw)->assertOk();
        $this->rawPost($raw)->assertOk();
        Log::shouldHaveReceived('info')->times(4);
    }

    #[DataProvider('ignoredEvents')]
    public function test_unrelated_events_are_acknowledged_without_logs(string $kind): void
    {
        $payload = $this->payload();
        $change = &$payload['entry'][0]['changes'][0];
        match ($kind) {
            'other object' => $payload['object'] = 'other',
            'other field' => $change['field'] = 'account_update',
            'other product' => $change['value']['messaging_product'] = 'other',
            'other phone' => $change['value']['metadata']['phone_number_id'] = '999999999',
            'unknown status' => $change['value']['statuses'][0]['status'] = 'future_status',
            'incoming message' => $change['value']['statuses'] = [],
        };
        $this->rawPost(json_encode($payload, JSON_THROW_ON_ERROR))->assertOk();
        $this->assertNoStatusLogs();
    }

    public static function ignoredEvents(): array
    {
        return array_map(fn (string $kind): array => [$kind], ['other object', 'other field', 'other product', 'other phone', 'unknown status', 'incoming message']);
    }

    public function test_malformed_signed_payloads_and_statuses_are_not_processed(): void
    {
        $this->rawPost('{invalid-json')->assertUnprocessable();
        $payload = $this->payload();
        unset($payload['entry'][0]['changes'][0]['value']['statuses'][0]['id']);
        $this->rawPost(json_encode($payload, JSON_THROW_ON_ERROR))->assertUnprocessable();
        $this->assertNoStatusLogs();
    }

    public function test_query_cannot_supply_a_missing_json_payload(): void
    {
        $query = http_build_query($this->payload());
        $this->rawPost('{}', null, self::PATH.'?'.$query)->assertUnprocessable();
        $this->assertNoStatusLogs();
    }

    public function test_configured_signature_but_missing_phone_number_fails_closed(): void
    {
        config(['services.whatsapp.phone_number_id' => null]);
        $this->rawPost(json_encode($this->payload(), JSON_THROW_ON_ERROR))->assertServiceUnavailable();
        $this->assertNoStatusLogs();
    }

    public function test_verification_token_cannot_be_used_as_signature_secret(): void
    {
        $raw = json_encode($this->payload(), JSON_THROW_ON_ERROR);
        $this->rawPost($raw, 'sha256='.hash_hmac('sha256', $raw, 'fake-verification-token'))->assertForbidden();
        $this->assertNoStatusLogs();
    }

    private function rawPost(string $raw, ?string $signature = null, string $path = self::PATH): TestResponse
    {
        return $this->call('POST', $path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, 'fake-app-secret'),
        ], $raw);
    }

    private function assertNoStatusLogs(): void
    {
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
    }

    /** @return array<string, mixed> */
    private function payload(string $status = 'delivered'): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [['id' => 'fake-account', 'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['phone_number_id' => '123456789', 'display_phone_number' => '5541999991234'],
                    'messages' => [['text' => ['body' => 'Private customer message']]],
                    'statuses' => [[
                        'id' => 'wamid.fake-message', 'status' => $status, 'timestamp' => '1760000000',
                        'recipient_id' => '5541999991234',
                        'pricing' => [
                            'billable' => true,
                            'pricing_model' => 'PMP',
                            'category' => 'utility',
                            'type' => 'regular',
                        ],
                        'errors' => [['code' => 131047, 'message' => 'Private fake-app-secret error']],
                    ]],
                ],
            ]]]],
        ];
    }
}
