<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Sales\SalesFormController;
use Illuminate\Http\Request;
use Tests\TestCase;

class SalesFormCommunityLinksValidationTest extends TestCase
{
    public function test_community_links_are_optional_and_accept_several_platforms(): void
    {
        $this->assertFalse($this->validator(['offer_intro' => ['title' => 'Existing intro']])->fails());
        $this->assertFalse($this->validator(['community_links' => []])->fails());
        $this->assertFalse($this->validator(['community_links' => [
            ['label' => 'Groupe WhatsApp', 'url' => 'https://chat.whatsapp.com/fixture?via=form'],
            ['label' => 'Telegram', 'url' => 'https://t.me/+fixture'],
            ['label' => 'Discord', 'url' => 'https://discord.com/channels/123/456'],
            ['label' => 'Other community', 'url' => 'https://community.example.com:443/join'],
        ]])->fails());
    }

    public function test_community_links_reject_non_web_urls_and_private_or_ambiguous_hosts(): void
    {
        foreach ([
            'javascript:alert(1)', 'http://example.com/', '//example.com/',
            'https://user:password@example.com/join', 'https://example.com:8080/join',
            'https://foo.local/join', 'https://localhost/join', 'https://127.0.0.1/',
            'https://2130706433/', 'https://a.0x7f.1/', 'https://[::1]/',
            'https://example.com/invite name', 'https://example.com\path',
        ] as $index => $url) {
            $test = $this->validator(['community_links' => [['label' => 'Community', 'url' => $url]]]);
            $this->assertTrue($test->fails(), "URL case $index");
            $this->assertTrue($test->errors()->has('settings.community_links.0.url'));
        }
    }

    public function test_community_links_enforce_shape_and_size(): void
    {
        $row = ['label' => 'Community', 'url' => 'https://community.example.com/join'];
        foreach ([
            null, 'not a list', ['unexpected' => $row], array_fill(0, 9, $row),
            [array_replace($row, ['label' => ' '])], [array_replace($row, ['label' => str_repeat('a', 101)])],
            [array_replace($row, ['url' => 'https://example.com/'.str_repeat('a', 2048)])],
            [$row + ['other' => 'not a supported field']],
        ] as $index => $links) {
            $this->assertTrue($this->validator(['community_links' => $links])->fails(), "Shape case $index");
        }
    }

    private function validator(array $settings)
    {
        $request = Request::create('/', 'POST', ['title' => 'Fixture', 'settings' => $settings]);

        return (new \ReflectionMethod(SalesFormController::class, 'validator'))
            ->invoke(app(SalesFormController::class), $request);
    }
}
