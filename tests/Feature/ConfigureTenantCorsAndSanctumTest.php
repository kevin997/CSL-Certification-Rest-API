<?php

namespace Tests\Feature;

use App\Http\Middleware\ConfigureTenantCorsAndSanctum;
use App\Models\Environment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ConfigureTenantCorsAndSanctumTest extends TestCase
{
    public function test_cross_root_origin_is_not_marked_stateful(): void
    {
        config()->set('sanctum.stateful', [
            'manager.getkursa.space',
            'kursa.csl-brands.com',
            '*.getkursa.space',
            '*.csl-brands.com',
        ]);
        config()->set('cors.allowed_origins', []);

        $middleware = new class extends ConfigureTenantCorsAndSanctum
        {
            protected function getAllowedHosts(): array
            {
                return [
                    'manager.getkursa.space',
                    'kursa.csl-brands.com',
                ];
            }
        };

        $request = Request::create(
            'https://certification.csl-brands.com/api/environments/36',
            'PUT',
            server: [
                'HTTP_ORIGIN' => 'https://manager.getkursa.space',
                'HTTP_HOST' => 'certification.csl-brands.com',
            ],
        );

        $middleware->handle($request, fn () => new Response('ok'));

        $this->assertSame(['https://manager.getkursa.space'], config('cors.allowed_origins'));
        $this->assertContains('kursa.csl-brands.com', config('sanctum.stateful'));
        $this->assertContains('*.csl-brands.com', config('sanctum.stateful'));
        $this->assertNotContains('manager.getkursa.space', config('sanctum.stateful'));
        $this->assertNotContains('*.getkursa.space', config('sanctum.stateful'));
    }

    public function test_custom_domain_changes_are_visible_to_browser_preflights_after_commit(): void
    {
        Schema::create('environments', function (Blueprint $table): void {
            $table->id();
            $table->string('primary_domain');
            $table->json('additional_domains')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $oldHost = 'existing.training-example.test';
        $newHost = 'learn.training-example.test';

        try {
            $this->brandingPreflight($oldHost)->assertHeaderMissing('Access-Control-Allow-Origin');

            $environment = Environment::create(['primary_domain' => $oldHost]);
            $this->brandingPreflight($oldHost)->assertHeader('Access-Control-Allow-Origin', 'https://'.$oldHost);
            $this->brandingPreflight($newHost)->assertHeaderMissing('Access-Control-Allow-Origin');

            DB::transaction(fn () => $environment->update(['additional_domains' => [$newHost]]));

            foreach ([
                'api/branding/public' => 'GET',
                'api/branding/public/landing-page' => 'GET',
                'api/environment-licences/current' => 'GET',
                'api/session/user' => 'GET',
                'api/analytics/visits/track' => 'POST',
            ] as $path => $method) {
                $this->brandingPreflight($newHost, $path, $method)
                    ->assertNoContent()
                    ->assertHeader('Access-Control-Allow-Origin', 'https://'.$newHost);
            }

            $this->assertNotContains($newHost, config('sanctum.stateful'));
            $this->brandingPreflight('unregistered.training-example.test')
                ->assertHeaderMissing('Access-Control-Allow-Origin');

            DB::transaction(fn () => $environment->update([
                'primary_domain' => $newHost,
                'additional_domains' => [$oldHost],
            ]));
            $this->brandingPreflight($oldHost)->assertHeader('Access-Control-Allow-Origin', 'https://'.$oldHost);
            $this->brandingPreflight($newHost)->assertHeader('Access-Control-Allow-Origin', 'https://'.$newHost);

            $environment->update(['additional_domains' => []]);
            $this->brandingPreflight($oldHost)->assertHeaderMissing('Access-Control-Allow-Origin');

            $environment->update(['is_active' => false]);
            $this->brandingPreflight($newHost)->assertHeaderMissing('Access-Control-Allow-Origin');

            $environment->update(['is_active' => true]);
            $this->brandingPreflight($newHost)->assertHeader('Access-Control-Allow-Origin', 'https://'.$newHost);
            $environment->delete();
            $this->brandingPreflight($newHost)->assertHeaderMissing('Access-Control-Allow-Origin');
            $environment->restore();
            $this->brandingPreflight($newHost)->assertHeader('Access-Control-Allow-Origin', 'https://'.$newHost);
        } finally {
            Schema::dropIfExists('environments');
        }
    }

    private function brandingPreflight(
        string $host,
        string $path = 'api/branding/public',
        string $method = 'GET',
    ): TestResponse {
        return $this->options('https://certification.csl-brands.com/'.$path, [], [
            'Origin' => 'https://'.$host,
            'Access-Control-Request-Method' => $method,
            'Access-Control-Request-Headers' => 'x-frontend-domain,authorization',
        ]);
    }
}
