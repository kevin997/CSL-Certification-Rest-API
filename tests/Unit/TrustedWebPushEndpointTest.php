<?php

namespace Tests\Unit;

use App\Support\TrustedWebPushEndpoint;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TrustedWebPushEndpointTest extends TestCase
{
    #[TestWith(['https://fcm.googleapis.com/send/test-id', true])]
    #[TestWith(['https://updates.push.services.mozilla.com/wpush/v2/test-id', true])]
    #[TestWith(['https://web.push.apple.com/test-id', true])]
    #[TestWith(['https://browser.notify.windows.com/test-id', true])]
    #[TestWith(['http://fcm.googleapis.com/send/test-id', false])]
    #[TestWith(['https://fcm.googleapis.com:444/send/test-id', false])]
    #[TestWith(['https://push.example.test/id', false])]
    #[TestWith(['https://fcm.googleapis.com/', false])]
    public function test_browser_push_is_https_and_provider_scoped(string $endpoint, bool $allowed): void
    {
        self::assertSame($allowed, TrustedWebPushEndpoint::allows($endpoint));
    }
}
