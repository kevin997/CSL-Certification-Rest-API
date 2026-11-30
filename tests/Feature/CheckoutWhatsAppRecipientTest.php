<?php

namespace Tests\Feature;

use App\Jobs\SendWhatsAppNotification;
use App\Services\WachapNotificationService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CheckoutWhatsAppRecipientTest extends TestCase
{
    private const NUMBER = '2290100000000';

    #[DataProvider('recipientLookups')]
    public function test_account_setup_uses_only_the_gateway_resolved_recipient(array $lookup, ?string $recipient): void
    {
        config([
            'services.waha.base_url' => 'https://waha.test',
            'services.waha.api_key' => 'test-key',
            'services.waha.session' => 'test-session',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://waha.test/api/sessions/test-session' => Http::response(['status' => 'WORKING']),
            'https://waha.test/api/contacts/check-exists*' => Http::response($lookup),
            'https://waha.test/api/sendText' => fn (Request $request) => $request['chatId'] === $recipient
                ? Http::response(['id' => 'fixture'])
                : Http::response(['message' => 'No LID for user'], 500),
        ]);

        $job = new SendWhatsAppNotification(self::NUMBER, 'Synthetic account setup', verifyRecipient: true);
        $job->handle(app(WachapNotificationService::class));

        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && parse_url($request->url(), PHP_URL_PATH) === '/api/contacts/check-exists'
            && str_contains($request->url(), 'phone='.self::NUMBER)
            && str_contains($request->url(), 'session=test-session'));
        Http::assertSentCount($recipient === null ? 2 : 3);
        if ($recipient === null) {
            Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
        } else {
            Http::assertSent(fn (Request $request) => $request->method() === 'POST'
                && $request['chatId'] === $recipient && $request['session'] === 'test-session');
        }
    }

    public function test_account_setup_does_not_fall_back_when_gateway_lookup_fails(): void
    {
        config([
            'services.waha.base_url' => 'https://waha.test',
            'services.waha.api_key' => 'test-key',
            'services.waha.session' => 'test-session',
        ]);

        Http::preventStrayRequests();
        Http::fake([
            'https://waha.test/api/sessions/test-session' => Http::response(['status' => 'WORKING']),
            'https://waha.test/api/contacts/check-exists*' => Http::response(['message' => 'Unavailable'], 503),
        ]);

        try {
            (new SendWhatsAppNotification(self::NUMBER, 'Synthetic account setup', verifyRecipient: true))
                ->handle(app(WachapNotificationService::class));
            $this->fail('The lookup failure must reach the queue retry mechanism.');
        } catch (RequestException $exception) {
            $this->assertSame(503, $exception->response->status());
        }

        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    public static function recipientLookups(): array
    {
        return [
            'account uses a linked identifier' => [['numberExists' => true, 'chatId' => '98765432101234@lid'], '98765432101234@lid'],
            'gateway canonical phone ID' => [['numberExists' => true, 'chatId' => '2290100000001@c.us'], '2290100000001@c.us'],
            'unregistered' => [['numberExists' => false, 'chatId' => '98765432101234@lid'], null],
            'incomplete lookup' => [['numberExists' => true], null],
            'not a direct chat' => [['numberExists' => true, 'chatId' => '123456789@g.us'], null],
        ];
    }
}
