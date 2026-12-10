<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Order;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use App\Support\Tenancy\TenantUrl;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class MetaConversionsService
{
    public const ADS_CONSENT_VERSION = '2026-11';

    public const ADS_CONSENT_CHANNEL = 'ads_measurement';

    public const BOOTCAMPS_PARTNER_PIXEL = '2123955181806097';

    private const BOOTCAMPS_ORIGIN = 'https://bootcamps.csl-brands.com';

    public function purchase(Order $order): void
    {
        $submission = $this->orderSubmission($order);
        $isSalesForm = $order->type === Order::TYPE_SALES_FORM || (bool) $order->sales_form_submission_id;
        if ($isSalesForm && (! $submission || ! $this->canMeasureSubmission($submission))) {
            return;
        }

        $payments = $order->exists
            ? $order->transactions()->withoutGlobalScopes()
                ->where('environment_id', $order->environment_id)
                ->where('status', Transaction::STATUS_COMPLETED)->where('total_amount', '>', 0)
            : null;

        // Sales-form orders may be pending, manually completed, or free.
        // A positive, verified gateway transaction for this exact order is
        // the purchase signal, never the form response or a manual status.
        if ($isSalesForm) {
            $paidAt = $payments?->whereNotNull('verified_at')->whereNotNull('paid_at')
                ->where('currency', $order->currency)->where('amount', $order->total_amount)
                ->orderBy('paid_at')->first()?->paid_at;
            $paid = $paidAt !== null;
        } else {
            $paidAt = $payments?->orderBy('paid_at')->first()?->paid_at;
            $paid = $order->status === Order::STATUS_COMPLETED || $paidAt !== null;
        }
        if (! $paid || $order->total_amount <= 0) {
            return;
        }

        $eventTime = $paidAt ?? $order->updated_at ?? now();
        // Browser/server deduplication has a finite window. Preserve the actual
        // payment time and stop automated replays before that window expires.
        if ($eventTime->lt(now()->subHours(47))) {
            return;
        }

        // Every eligible new sale also reports the standard Subscribe event.
        // Preserve payment time so retries never import pre-rollout sales.
        $events = ['Purchase' => 'purchase:order:'.$order->id];
        $subscribeStartedAt = $order->exists
            ? (DB::table('meta_purchase_recovery_state')->where('id', 1)->first()?->subscribe_started_at ?? null)
            : $eventTime;
        if ($subscribeStartedAt && $eventTime->gte(Carbon::parse($subscribeStartedAt))) {
            $events['Subscribe'] = 'subscribe:order:'.$order->id;
        }

        $customData = array_merge([
            'value' => (float) $order->total_amount,
            'currency' => $order->currency,
        ], $this->orderContent($order));
        $userData = $this->orderUserData($order);
        $url = $order->environment
            ? TenantUrl::to($order->environment, '/checkout/'.$order->environment_id.'/success')
            : null;
        $pixels = $submission ? $this->formDestinations($submission, $eventTime) : $this->pixelIds();
        $needsRetry = false;
        foreach ($events as $name => $id) {
            try {
                $this->send(
                    $name,
                    $id,
                    $customData,
                    $userData,
                    $url,
                    $eventTime,
                    $order,
                    pixels: $pixels,
                    partnerSubmission: $submission
                );
            } catch (\RuntimeException) {
                $needsRetry = true;
            }
        }
        if ($needsRetry) {
            throw new \RuntimeException('Meta Purchase delivery is pending retry');
        }
    }

    public function initiateCheckout(Order $order): void
    {
        if ($order->status !== Order::STATUS_PENDING || $order->total_amount <= 0) {
            return;
        }

        $submission = $this->orderSubmission($order);
        if (($order->type === Order::TYPE_SALES_FORM || $order->sales_form_submission_id)
            && (! $submission || ! $this->canMeasureSubmission($submission))) {
            return;
        }

        $this->send(
            'InitiateCheckout',
            'InitiateCheckout:order:'.$order->id,
            array_merge([
                'value' => (float) $order->total_amount,
                'currency' => $order->currency,
            ], $this->orderContent($order)),
            $this->orderUserData($order),
            $order->environment ? TenantUrl::to($order->environment, '/checkout/continue-payment/'.$order->id) : null,
            pixels: $submission ? $this->formDestinations($submission, now()) : null,
            partnerSubmission: $submission
        );
    }

    public static function registrationEventId(SalesFormSubmission $submission): string
    {
        return 'registration:submission:'.$submission->getKey();
    }

    public function formCompleted(SalesFormSubmission $submission, bool $createdLearnerAccount): void
    {
        if (! $this->canMeasureSubmission($submission)) {
            return;
        }

        $eventTime = $submission->created_at;
        if (! $eventTime || $eventTime->lt(now()->subHours(47))) {
            return;
        }

        $form = $submission->salesForm;
        $url = TenantUrl::to($submission->environment, '/forms/'.rawurlencode($form->slug));
        $content = ['content_name' => $form->title];
        $events = ['Lead' => 'lead:submission:'.$submission->getKey()];
        if ($createdLearnerAccount) {
            $events['CompleteRegistration'] = self::registrationEventId($submission);
        }

        $needsRetry = false;
        foreach ($events as $name => $id) {
            try {
                $this->send($name, $id, $content, $this->submissionUserData($submission), $url, $eventTime, submission: $submission, pixels: $this->formDestinations($submission, $eventTime), partnerSubmission: $submission);
            } catch (\RuntimeException) {
                $needsRetry = true;
            }
        }

        if ($needsRetry) {
            throw new \RuntimeException('Meta form delivery pending retry');
        }
    }

    public function permitsFormOrigin(Environment $environment, ?string $origin): bool
    {
        return TenantUrl::isLive($environment)
            && hash_equals(TenantUrl::base($environment), (string) $origin)
            && $this->browserPixels($origin) !== [];
    }

    /** @return list<string> */
    public function browserPixels(?string $origin): array
    {
        if (! is_string($origin) || ! preg_match('~\Ahttps://([a-z0-9.-]+)\z~D', $origin, $match)
            || ! config('services.meta_conversions.access_token')
            || ! in_array($match[1], $this->attributionHosts(), true)) {
            return [];
        }

        return $this->attributionPixelIds();
    }

    /** @return list<string> Authorized datasets for the academy funnel. */
    public function attributionPixelIds(): array
    {
        $configured = $this->pixelIds();
        $target = config('services.meta_conversions.attribution_pixel_id');
        if ($target === null || $target === '') {
            // BootCamps reports to the Kursa and CSL brand datasets when both
            // are configured. Other configured datasets need an explicit target.
            $kursaPixel = '1517457506666848';
            if ($this->attributionHosts() === ['bootcamps.csl-brands.com']
                && in_array($kursaPixel, $configured, true)) {
                return array_values(array_intersect([$kursaPixel, '1636552768056179'], $configured));
            }

            return count($configured) === 1 ? $configured : [];
        }

        $target = trim((string) $target);

        return in_array($target, $configured, true) ? [$target] : [];
    }

    public function bootcampsPartnerPixel(): ?string
    {
        $token = config('services.meta_conversions.bootcamps_partner_access_token');

        return config('services.meta_conversions.bootcamps_partner_enabled') === true
            && is_string($token) && trim($token) !== '' && $this->bootcampsPartnerStartAt() !== null
            ? self::BOOTCAMPS_PARTNER_PIXEL : null;
    }

    private function bootcampsPartnerStartAt(): ?Carbon
    {
        $value = config('services.meta_conversions.bootcamps_partner_start_at');
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value)) {
            return null;
        }
        try {
            $parsed = Carbon::createFromFormat('!Y-m-d\\TH:i:s\\Z', $value, 'UTC');

            return $parsed && $parsed->format('Y-m-d\\TH:i:s\\Z') === $value ? $parsed : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function offersBootcampsPartnerMeasurement(Environment $environment, ?string $origin): bool
    {
        $start = $this->bootcampsPartnerStartAt();

        return $this->bootcampsPartnerPixel() !== null && $start !== null && now()->gte($start)
            && (int) $environment->getKey() === (int) config('services.meta_conversions.bootcamps_partner_environment_id', 15)
            && $origin === self::BOOTCAMPS_ORIGIN
            && TenantUrl::isLive($environment) && TenantUrl::base($environment) === self::BOOTCAMPS_ORIGIN;
    }

    private function formDestinations(SalesFormSubmission $submission, CarbonInterface $time): array
    {
        $legacy = $this->attributionPixelIds();
        $start = $this->bootcampsPartnerStartAt();
        if (! $start || $time->lt($start) || ! $submission->created_at || $submission->created_at->lt($start)
            || ! $submission->environment || ! $this->offersBootcampsPartnerMeasurement($submission->environment, self::BOOTCAMPS_ORIGIN)) {
            return $legacy;
        }

        return [...$legacy, self::BOOTCAMPS_PARTNER_PIXEL];
    }

    public function browserIdentifier(mixed $value, string $kind): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $pattern = match ($kind) {
            'fbp' => '/\Afb\.[0-9]{1,2}\.[0-9]{10,14}\.[0-9]{1,50}\z/D',
            'fbc' => '/\Afb\.[0-9]{1,2}\.[0-9]{10,14}\.[A-Za-z0-9._-]{1,1900}\z/D',
            default => null,
        };

        return $pattern !== null && preg_match($pattern, $value) === 1 ? $value : null;
    }

    public function attributionHosts(): array
    {
        return (array) config('services.meta_conversions.attribution_hosts', ['bootcamps.csl-brands.com']);
    }

    private function canMeasureSubmission(SalesFormSubmission $submission): bool
    {
        if (! $submission->exists || $submission->status === SalesFormSubmission::STATUS_CANCELLED) {
            return false;
        }

        $submission->loadMissing(['environment', 'salesForm']);
        $environment = $submission->environment;
        $form = $submission->salesForm;
        if (! $environment || ! $form || (int) $form->environment_id !== (int) $submission->environment_id
            || ! $this->permitsFormOrigin($environment, TenantUrl::base($environment))
            || filter_var(trim((string) $submission->email), FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        // Ad measurement is always enabled for valid BootCamps form
        // submissions. The removed explicit opt-in silently dropped purchases
        // and registrations for every visitor who ignored the banner.
        return true;
    }

    private function orderSubmission(Order $order): ?SalesFormSubmission
    {
        if (! $order->exists || ! $order->sales_form_submission_id) {
            return null;
        }
        $order->loadMissing('salesFormSubmission');
        $submission = $order->salesFormSubmission;

        return $submission && (int) $submission->environment_id === (int) $order->environment_id
            && (int) $submission->user_id === (int) $order->user_id ? $submission : null;
    }

    /**
     * @return array{content_name?: string, content_ids?: array<int, string>, content_type?: string, order_id?: string}
     */
    private function orderContent(Order $order): array
    {
        if ($order->exists) {
            $order->loadMissing('items.product');
        }

        $items = $order->relationLoaded('items') ? $order->items : collect();

        $names = $items
            ->map(fn ($item) => $item->product?->name)
            ->filter()
            ->unique()
            ->values();

        $ids = $items
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values()
            ->map(fn ($id) => (string) $id)
            ->all();

        return array_filter([
            'content_name' => $names->isEmpty() ? null : $names->implode(', '),
            'content_ids' => $ids === [] ? null : $ids,
            'content_type' => 'product',
            'order_id' => $order->order_number,
        ]);
    }

    private function orderUserData(Order $order): array
    {
        if ($submission = $this->orderSubmission($order)) {
            return $this->submissionUserData($submission);
        }
        if ($order->exists) {
            $order->loadMissing('user');
        }

        $user = $order->relationLoaded('user') ? $order->user : null;

        return [
            'em' => $this->hash($order->billing_email ?: $user?->email),
            'ph' => $this->hashPhone(
                $order->phone_number
                ?: $user?->whatsapp_number
                ?: $user?->phone
            ),
            'external_id' => $this->hash((string) $order->user_id),
        ];
    }

    /** Minimal, first-party opted-in match data; never use custom form answers. */
    private function submissionUserData(SalesFormSubmission $submission): array
    {
        return array_filter([
            'em' => $this->hash($submission->email),
            'fbp' => $this->browserIdentifier($submission->meta_fbp, 'fbp'),
            'fbc' => $this->browserIdentifier($submission->meta_fbc, 'fbc'),
            'client_ip_address' => filter_var($submission->client_ip, FILTER_VALIDATE_IP) ?: null,
            'client_user_agent' => $submission->client_user_agent,
        ], fn ($value) => $value !== null && $value !== '');
    }

    public function browserEvent(string $name, string $eventId, array $customData, array $browserData): void
    {
        $this->send($name, $eventId, $customData, [
            'client_ip_address' => $browserData['ip'] ?? null,
            'client_user_agent' => $browserData['user_agent'] ?? null,
            'fbp' => $this->browserIdentifier($browserData['fbp'] ?? null, 'fbp'),
            'fbc' => $this->browserIdentifier($browserData['fbc'] ?? null, 'fbc'),
        ], $browserData['url'] ?? null, pixels: $this->browserPixels($browserData['origin'] ?? null));
    }

    private function send(string $name, string $eventId, array $customData, array $userData, ?string $url = null, ?CarbonInterface $eventTime = null, ?Order $purchase = null, ?SalesFormSubmission $submission = null, ?array $pixels = null, ?SalesFormSubmission $partnerSubmission = null): void
    {
        $pixelIds = $pixels ?? $this->pixelIds();
        $token = config('services.meta_conversions.access_token');
        $version = config('services.meta_conversions.api_version');
        if ($pixelIds === []) {
            return;
        }

        $event = [
            'event_name' => $name,
            'event_time' => ($eventTime ?? now())->getTimestamp(),
            'event_id' => $eventId,
            'action_source' => 'website',
            'user_data' => array_filter($userData, fn ($value) => $value !== null && $value !== ''),
        ];
        if ($customData !== []) {
            $event['custom_data'] = $customData;
        }
        if ($url) {
            $event['event_source_url'] = $url;
        }

        $failed = false;
        foreach ($pixelIds as $pixelId) {
            $isPartner = $pixelId === self::BOOTCAMPS_PARTNER_PIXEL;
            $datasetToken = $isPartner ? config('services.meta_conversions.bootcamps_partner_access_token') : $token;
            if (! is_string($datasetToken) || trim($datasetToken) === '' || ($isPartner && ! $partnerSubmission)) {
                continue;
            }
            $outbound = $event;
            if ($isPartner) {
                $outbound['user_data'] = ['em' => $this->hash($partnerSubmission->email)];
                $outbound['custom_data'] = array_intersect_key($customData, array_flip(['value', 'currency', 'content_type', 'content_ids']));
            }
            $delivery = $purchase?->exists ? $this->claimPurchase($purchase, $name, $pixelId, $eventTime ?? now()) : null;
            if ($purchase?->exists && $delivery === null) {
                continue;
            }
            $formDelivery = $submission ? $this->claimFormEvent($submission, $name, $pixelId) : null;
            if ($submission && $formDelivery === null) {
                continue;
            }
            if ($delivery !== null) {
                $outbound['event_time'] = Carbon::parse($delivery->event_time)->getTimestamp();
            }
            $status = null;
            $errorCode = null;
            $accepted = false;
            try {
                $endpoint = 'https://graph.facebook.com/'.$version.'/'.$pixelId.'/events';
                $response = Http::withToken($datasetToken)->timeout(6)->post($endpoint, ['data' => [$outbound]]);
                $status = $response->status();
                $accepted = $response->successful() && (int) $response->json('events_received', 0) > 0;
                $errorCode = is_numeric($response->json('error.code')) ? (int) $response->json('error.code') : null;
            } catch (\Throwable $exception) {
                Log::warning('Meta Conversions API request failed', [
                    'event' => $name,
                    'pixel_id' => $pixelId,
                    'exception' => $exception::class,
                ]);
            }
            if ($delivery !== null) {
                DB::table($name === 'Subscribe' ? 'meta_subscribe_deliveries' : 'meta_purchase_deliveries')->where('id', $delivery->id)
                    ->where('lease_token', $delivery->lease_token)->update([
                        'lease_token' => null,
                        'delivered_at' => $accepted ? now() : null,
                        'last_http_status' => $status,
                        'last_error_code' => $errorCode,
                        'available_at' => now()->addSeconds(min(3600, 30 * 2 ** min($delivery->attempts, 7))),
                        'updated_at' => now(),
                    ]);
            }
            if ($formDelivery !== null) {
                DB::table('meta_form_event_deliveries')->where('id', $formDelivery->id)
                    ->where('lease_token', $formDelivery->lease_token)->update([
                        'lease_token' => null,
                        'delivered_at' => $accepted ? now() : null,
                        'available_at' => now()->addSeconds(min(1800, 30 * 2 ** min($formDelivery->attempts, 6))),
                        'updated_at' => now(),
                    ]);
            }
            if (! $accepted) {
                $failed = true;
                Log::warning('Meta Conversions API rejected event', [
                    'event' => $name, 'event_id' => $eventId, 'pixel_id' => $pixelId,
                    'status' => $status, 'error_code' => $errorCode,
                ]);
            }
        }
        if ($failed && ($purchase !== null || $submission !== null)) {
            // Fail the queued listener only after each event destination has
            // had its attempt. The corresponding ledger skips completed sends.
            throw new \RuntimeException($purchase !== null
                ? 'Meta Purchase delivery is pending retry'
                : 'Meta form event delivery is pending retry');
        }
    }

    private function claimFormEvent(SalesFormSubmission $submission, string $eventName, string $pixelId): ?object
    {
        $table = DB::table('meta_form_event_deliveries');
        $table->insertOrIgnore([
            'sales_form_submission_id' => $submission->id,
            'event_name' => $eventName,
            'pixel_id' => $pixelId,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $lease = (string) Str::uuid();
        $claimed = (clone $table)->where('sales_form_submission_id', $submission->id)
            ->where('event_name', $eventName)->where('pixel_id', $pixelId)
            ->whereNull('delivered_at')->where('available_at', '<=', now())->where('attempts', '<', 8)
            ->update([
                'lease_token' => $lease,
                'attempts' => DB::raw('attempts + 1'),
                'available_at' => now()->addMinute(),
                'updated_at' => now(),
            ]);

        return $claimed ? (clone $table)->where('lease_token', $lease)->first() : null;
    }

    private function claimPurchase(Order $order, string $eventName, string $pixelId, CarbonInterface $eventTime): ?object
    {
        $table = $eventName === 'Subscribe' ? 'meta_subscribe_deliveries' : 'meta_purchase_deliveries';
        DB::table($table)->insertOrIgnore([
            'order_id' => $order->id, 'pixel_id' => $pixelId,
            'event_time' => $eventTime, 'available_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $lease = (string) Str::uuid();
        $claimed = DB::table($table)->where('order_id', $order->id)
            ->where('pixel_id', $pixelId)->whereNull('delivered_at')
            ->where('available_at', '<=', now())->where('attempts', '<', 20)
            ->where('event_time', '>=', now()->subHours(47))
            ->update([
                'lease_token' => $lease, 'attempts' => DB::raw('attempts + 1'),
                'available_at' => now()->addMinute(), 'updated_at' => now(),
            ]);

        return $claimed ? DB::table($table)->where('lease_token', $lease)->first() : null;
    }

    /**
     * Every pixel id this deployment reports to, deduplicated.
     *
     * META_PIXEL_IDS is the multi-pixel setting; META_PIXEL_ID remains a
     * supported single-pixel fallback (and the built-in default) so existing
     * deployments do not silently lose tracking.
     *
     * @return list<string>
     */
    public function pixelIds(): array
    {
        $candidates = (array) config('services.meta_conversions.pixel_ids', []);

        $single = config('services.meta_conversions.pixel_id');
        if ($single !== null) {
            $candidates[] = $single;
        }

        $ids = [];
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) && ! is_int($candidate)) {
                continue;
            }

            $id = trim((string) $candidate);
            if ($id !== self::BOOTCAMPS_PARTNER_PIXEL && preg_match('/^\d{5,20}$/', $id) === 1) {
                $ids[$id] = true;
            }
        }

        return array_map(strval(...), array_keys($ids));
    }

    private function hash(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return $value === '' || $value === '0' ? null : hash('sha256', $value);
    }

    private function hashPhone(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return $digits === '' ? null : hash('sha256', $digits);
    }
}
