<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\WhatsApp;

use App\Integrations\WhatsApp\Adapters\MetaWhatsAppSender;
use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use App\Integrations\WhatsApp\Exceptions\WhatsAppSendException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MetaWhatsAppSenderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.whatsapp' => [
            'access_token' => 'fake-adapter-token', 'phone_number_id' => '123456789', 'graph_version' => 'v23.0',
        ]]);
    }

    public function test_contract_resolves_adapter_and_sends_positional_template_parameters(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.fake']]])]);
        $sender = $this->app->make(WhatsAppSenderContract::class);
        $this->assertInstanceOf(MetaWhatsAppSender::class, $sender);
        $this->assertSame('wamid.fake', $sender->sendTemplate(
            '5541999991234', 'orcamento_disponivel_pdf', 'pt_BR', [
                'Cliente', 'QUO-TEST', 'https://example.test/approval', 'https://example.test/quote.pdf',
            ],
        ));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.facebook.com/v23.0/123456789/messages'
            && $request->method() === 'POST'
            && $request->data() === [
                'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => '5541999991234',
                'type' => 'template', 'template' => [
                    'name' => 'orcamento_disponivel_pdf', 'language' => ['code' => 'pt_BR'],
                    'components' => [['type' => 'body', 'parameters' => [
                        ['type' => 'text', 'text' => 'Cliente'], ['type' => 'text', 'text' => 'QUO-TEST'],
                        ['type' => 'text', 'text' => 'https://example.test/approval'],
                        ['type' => 'text', 'text' => 'https://example.test/quote.pdf'],
                    ]]],
                ],
            ]);
        Http::assertSentCount(1);
    }

    public function test_template_without_parameters_omits_components(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake-id']]])]);
        $this->app->make(WhatsAppSenderContract::class)->sendTemplate('5541999991234', 'hello_world', 'en_US');
        Http::assertSent(fn (Request $request): bool => ! isset($request['template']['components']));
    }

    public function test_text_parameters_keep_zero_and_original_whitespace(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => '0']]])]);

        $messageId = $this->app->make(WhatsAppSenderContract::class)
            ->sendTemplate('5541999991234', 'hello_world', 'en_US', ['0', ' Cliente ']);

        $this->assertSame('0', $messageId);
        Http::assertSent(fn (Request $request): bool => $request['template']['components'][0]['parameters'] === [
            ['type' => 'text', 'text' => '0'],
            ['type' => 'text', 'text' => ' Cliente '],
        ]);
        Http::assertSentCount(1);
    }

    #[DataProvider('failedResponses')]
    public function test_http_and_malformed_success_responses_produce_safe_integration_exceptions(int $status, array $body): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response($body, $status)]);
        try {
            $this->app->make(WhatsAppSenderContract::class)->sendTemplate('5541999991234', 'hello_world', 'en_US');
            $this->fail('Expected integration failure.');
        } catch (WhatsAppSendException $exception) {
            $this->assertSame($status, $exception->httpStatus);
            $this->assertSame($body['error']['code'] ?? null, $exception->providerErrorCode);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fake-adapter-token', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    public static function failedResponses(): array
    {
        return [
            'unauthorized' => [401, ['error' => ['code' => 190, 'message' => 'fake-adapter-token']]],
            'rate limited' => [429, ['error' => ['code' => 130429]]],
            'server failure' => [500, ['error' => ['code' => 1]]],
            'redirect' => [302, []],
            'missing message ID' => [200, []],
            'empty ID' => [200, ['messages' => [['id' => '']]]],
            'whitespace ID' => [200, ['messages' => [['id' => '   ']]]],
            'wrong ID type' => [200, ['messages' => [['id' => 123]]]],
        ];
    }

    public function test_connection_failure_is_translated_without_automatic_retry(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection();
        });
        try {
            $this->app->make(WhatsAppSenderContract::class)->sendTemplate('5541999991234', 'hello_world', 'en_US');
            $this->fail('Expected connection failure.');
        } catch (WhatsAppSendException $exception) {
            $this->assertSame(1, $attempts);
            $this->assertNull($exception->httpStatus);
            $this->assertNull($exception->getPrevious());
        }
    }

    #[DataProvider('invalidArguments')]
    public function test_invalid_arguments_are_rejected_without_network(string $recipient, string $template, string $language, array $parameters): void
    {
        try {
            $this->app->make(WhatsAppSenderContract::class)->sendTemplate($recipient, $template, $language, $parameters);
            $this->fail('Expected invalid arguments.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidArguments(): array
    {
        return [
            'formatted phone' => ['+55 (41) 99999-1234', 'hello_world', 'en_US', []],
            'invalid name' => ['5541999991234', 'Invalid Template', 'en_US', []],
            'empty language' => ['5541999991234', 'hello_world', '', []],
            'whitespace language' => ['5541999991234', 'hello_world', '   ', []],
            'non-list' => ['5541999991234', 'hello_world', 'en_US', ['name' => 'Client']],
            'empty parameter' => ['5541999991234', 'hello_world', 'en_US', ['']],
            'whitespace parameter' => ['5541999991234', 'hello_world', 'en_US', ['   ']],
            'null parameter' => ['5541999991234', 'hello_world', 'en_US', [null]],
            'non-string parameter' => ['5541999991234', 'hello_world', 'en_US', [123]],
        ];
    }
}
