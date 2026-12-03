<?php

namespace App\Services\Measurement;

use App\Models\Environment;
use App\Models\MeasurementDestination;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class DestinationDiagnostics
{
    public function check(Environment $space, MeasurementDestination $destination, string $event, ?string $code): string
    {
        // Require an explicit provider test code before ever calling event-ingestion endpoints.
        if (in_array($destination->provider, ['meta', 'tiktok'], true) && ($code === null || $code === '')) {
            return 'missing_test_code';
        }

        $host = strtolower((string) $space->primary_domain);
        if (! $space->domain_verified_at || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! str_contains($host, '.')) {
            return 'unverified_domain';
        }

        $token = $destination->access_token;
        $target = $destination->destination_id;
        $id = 'kursa-test-'.Str::uuid()->toString();
        $source = 'https://'.$host.'/';
        $http = Http::acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting();

        try {
            return match ($destination->provider) {
                'meta' => $this->meta($http, $target, $token, $event, $code, $id, $source),
                'ga4' => $this->ga4($http, $target, $token, $event, $id, $source),
                'tiktok' => $this->tiktok($http, $target, $token, $event, $code, $id, $source),
                'google_ads' => $this->googleAds($http, $target, $token, $event),
                'linkedin' => $this->linkedin($http, $target, $token, $event),
                default => 'unavailable',
            };
        } catch (ConnectionException) {
            // Provider exception URLs/headers/responses may contain credentials. Do not bubble or report them.
            return 'unavailable';
        }
    }

    private function meta(PendingRequest $http, string $target, string $token, string $event, string $code, string $id, string $source): string
    {
        $version = (string) config('services.meta_conversions.api_version', 'v25.0');
        if (! preg_match('/\Av[0-9]+\.[0-9]+\z/', $version)) {
            return 'unavailable';
        }
        $response = $http->withToken($token)->post("https://graph.facebook.com/{$version}/{$target}/events", [
            'test_event_code' => $code,
            'data' => [[
                'event_name' => $event, 'event_id' => $id, 'event_time' => now()->timestamp,
                'event_source_url' => $source, 'action_source' => 'website',
                'user_data' => ['em' => hash('sha256', $id.'@example.invalid'), 'client_user_agent' => 'KURSA Measurement Test'],
                'custom_data' => in_array($event, ['Purchase', 'InitiateCheckout'], true) ? ['currency' => 'XAF', 'value' => 100] : (object) [],
            ]],
        ]);

        return $response->successful() && (int) $response->json('events_received') === 1 ? 'test_accepted' : 'rejected';
    }

    private function ga4(PendingRequest $http, string $target, string $token, string $event, string $id, string $source): string
    {
        $names = ['Lead' => 'generate_lead', 'CompleteRegistration' => 'sign_up', 'InitiateCheckout' => 'begin_checkout', 'Purchase' => 'purchase'];
        $params = ['page_location' => $source, 'engagement_time_msec' => 1];
        if (in_array($event, ['Purchase', 'InitiateCheckout'], true)) {
            $params += ['currency' => 'XAF', 'value' => 100, 'items' => [['item_id' => 'test-product', 'price' => 100, 'quantity' => 1]]];
        }
        if ($event === 'Purchase') {
            $params['transaction_id'] = $id;
        }

        $query = http_build_query(['measurement_id' => $target, 'api_secret' => $token], '', '&', PHP_QUERY_RFC3986);
        $response = $http->post('https://www.google-analytics.com/debug/mp/collect?'.$query, [
            'client_id' => random_int(100000000, 999999999).'.'.now()->timestamp,
            'consent' => ['ad_user_data' => 'DENIED', 'ad_personalization' => 'DENIED'],
            'validation_behavior' => 'ENFORCE_RECOMMENDATIONS',
            'events' => [['name' => $names[$event], 'params' => $params]],
        ]);

        // GA4 debug validates shape only; this is not evidence the property accepted an event.
        return $response->successful() && $response->json('validationMessages') === [] ? 'payload_valid' : 'rejected';
    }

    private function tiktok(PendingRequest $http, string $target, string $token, string $event, string $code, string $id, string $source): string
    {
        $response = $http->withHeaders(['Access-Token' => $token])->post('https://business-api.tiktok.com/open_api/v1.3/event/track/', [
            'event_source' => 'web',
            'event_source_id' => $target,
            'test_event_code' => $code,
            'data' => [[
                'event' => $event, 'event_time' => now()->timestamp, 'event_id' => $id,
                'user' => ['email' => hash('sha256', $id.'@example.invalid')],
                'page' => ['url' => $source],
                'properties' => in_array($event, ['Purchase', 'InitiateCheckout'], true) ? ['currency' => 'XAF', 'value' => 100] : (object) [],
            ]],
        ]);

        return $response->successful() && in_array($response->json('code'), [0, '0'], true) ? 'test_accepted' : 'rejected';
    }

    private function googleAds(PendingRequest $http, string $target, string $token, string $event): string
    {
        $developerToken = (string) config('measurement.google_ads_developer_token');
        $version = (string) config('measurement.google_ads_api_version', 'v26');
        if ($developerToken === '' || ! preg_match('/\Av[0-9]{2}\z/', $version)
            || ! preg_match('/\A([0-9]{10}):([1-9][0-9]{4,24})\z/', $target, $pieces)) {
            return 'unavailable';
        }
        [, $customer, $action] = $pieces;
        // GAQL Search is read-only even though Google exposes it as POST.
        $response = $http->withToken($token)->withHeaders(['developer-token' => $developerToken])
            ->post("https://googleads.googleapis.com/{$version}/customers/{$customer}/googleAds:search", [
                'query' => "SELECT conversion_action.id, conversion_action.status, conversion_action.category FROM conversion_action WHERE conversion_action.id = {$action} LIMIT 1",
            ]);
        $matched = $response->json('results.0.conversionAction');
        $categories = [
            'Lead' => ['SUBMIT_LEAD_FORM', 'CONTACT', 'QUALIFIED_LEAD', 'CONVERTED_LEAD'],
            'CompleteRegistration' => ['SIGNUP'],
            'InitiateCheckout' => ['BEGIN_CHECKOUT'],
            'Purchase' => ['PURCHASE'],
        ];
        if (! $response->successful() || ! is_array($matched) || (string) ($matched['id'] ?? '') !== $action
            || ($matched['status'] ?? null) !== 'ENABLED') {
            return 'rejected';
        }

        return in_array($matched['category'] ?? null, $categories[$event], true) ? 'rule_accessible' : 'rejected';
    }

    private function linkedin(PendingRequest $http, string $target, string $token, string $event): string
    {
        // Never synthesize a billable or real conversion as a LinkedIn connection test.
        $version = (string) config('measurement.linkedin_api_version', '202610');
        if (! preg_match('/\A20[0-9]{2}(0[1-9]|1[0-2])\z/', $version)) {
            return 'unavailable';
        }
        $response = $http->withToken($token)->withHeaders([
            'LinkedIn-Version' => $version, 'X-Restli-Protocol-Version' => '2.0.0',
        ])->get("https://api.linkedin.com/rest/conversions/{$target}");

        if (! $response->successful() || (string) $response->json('id') !== $target
            || $response->json('enabled') !== true || $response->json('conversionMethod') !== 'CONVERSIONS_API') {
            return 'rejected';
        }
        $types = [
            'Lead' => ['LEAD', 'TALENT_LEAD', 'CONTACT'],
            'CompleteRegistration' => ['SIGN_UP', 'COMPLETE_SIGNUP', 'REGISTER_EVENT'],
            'InitiateCheckout' => ['START_CHECKOUT'],
            'Purchase' => ['PURCHASE'],
        ];

        return in_array($response->json('type'), $types[$event], true) ? 'rule_accessible' : 'rejected';
    }
}
