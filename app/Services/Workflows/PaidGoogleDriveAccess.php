<?php

namespace App\Services\Workflows;

use App\Models\Order;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaidGoogleDriveAccess
{
    public const CHANNEL = 'google_drive';

    public const TITLE = 'Cahier pratique du mentorat CSL BRANDS';

    public const MESSAGE = 'Votre paiement est confirmé. Utilisez l’adresse e-mail de votre inscription pour ouvrir votre cahier pratique en lecture seule.';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const DRIVE = 'https://www.googleapis.com/drive/v3/files/';

    public const GENERIC_TITLE = 'Your document is ready';

    public const GENERIC_MESSAGE = 'Your payment was confirmed. Open your document using the email address from your order. Your access is read-only.';

    /**
     * Resolve only operator-verified bindings. Never accept a Drive file ID
     * from a space admin, workflow payload, or buyer request.
     */
    public static function bindingFor(int $environmentId): ?array
    {
        $config = config('services.paid_google_drive', []);
        if ($environmentId < 1 || blank($config['credentials_base64'] ?? null)) {
            return null;
        }

        $legacy = [
            'environment_id' => $config['environment_id'] ?? null,
            'product_id' => $config['product_id'] ?? null,
            'sales_form_id' => $config['sales_form_id'] ?? null,
            'amount_minor' => ((int) ($config['price_xaf'] ?? 0)) * 100,
            'currency' => 'XAF',
            'file_id' => $config['file_id'] ?? null,
            'legacy' => true,
        ];
        $legacy = self::normalizeBinding($legacy);
        if ($legacy && $legacy['environment_id'] === $environmentId) {
            return $legacy;
        }

        $raw = json_decode((string) ($config['verified_spaces_json'] ?? ''), true);
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) > 100) {
            return null;
        }

        $bindings = [];
        $fileIds = $legacy ? [$legacy['file_id'] => true] : [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                return null;
            }
            $entry['legacy'] = false;
            $binding = self::normalizeBinding($entry);
            if (! $binding || isset($bindings[$binding['environment_id']]) || isset($fileIds[$binding['file_id']])
                || $binding['environment_id'] === ($legacy['environment_id'] ?? null)) {
                return null;
            }
            $bindings[$binding['environment_id']] = $binding;
            $fileIds[$binding['file_id']] = true;
        }

        return $bindings[$environmentId] ?? null;
    }

    private static function normalizeBinding(array $raw): ?array
    {
        $ids = [];
        foreach (['environment_id', 'product_id', 'sales_form_id', 'amount_minor'] as $key) {
            $parsed = filter_var($raw[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                return null;
            }
            $ids[$key] = $parsed;
        }

        $fileId = $raw['file_id'] ?? null;
        $currency = $raw['currency'] ?? null;
        if (! is_string($fileId) || ! preg_match('/^[A-Za-z0-9_-]{15,100}$/D', $fileId)
            || ! is_string($currency) || ! preg_match('/^[A-Z]{3}$/D', $currency)
            || (! $raw['legacy'] && ! preg_match('/^[a-f0-9]{32}$/D', (string) ($raw['revision'] ?? '')))) {
            return null;
        }

        return $ids + [
            'file_id' => $fileId,
            'currency' => $currency,
            'legacy' => $raw['legacy'],
            'fingerprint' => hash('sha256', json_encode([$ids, $fileId, $currency, $raw['revision'] ?? null])),
        ];
    }

    public static function productFor(int $environmentId): ?int
    {
        return self::bindingFor($environmentId)['product_id'] ?? null;
    }

    public static function matchesPublication(int $environmentId, ?string $fingerprint): bool
    {
        $binding = self::bindingFor($environmentId);

        return $binding !== null && ($fingerprint === null
            ? $binding['legacy']
            : hash_equals($binding['fingerprint'], $fingerprint));
    }

    public function address(array $event, int $environmentId): ?string
    {
        $order = $event['order'] ?? null;
        $transaction = $event['transaction'] ?? null;
        $submission = $event['consent'] ?? null;
        $binding = self::bindingFor($environmentId);
        if (! $binding || ! $order instanceof Order || ! $transaction instanceof Transaction
            || ! $submission instanceof SalesFormSubmission
            || (int) $order->environment_id !== $environmentId
            || $order->type !== Order::TYPE_SALES_FORM || $order->status !== Order::STATUS_COMPLETED
            || (int) $order->sales_form_submission_id !== (int) $submission->id
            || (int) $submission->sales_form_id !== $binding['sales_form_id']
            || (int) $transaction->customer_id !== (int) $order->user_id
            || $order->currency !== $binding['currency'] || $transaction->currency !== $binding['currency']
            || (int) round((float) $order->total_amount * 100) !== $binding['amount_minor']
            || (int) round((float) $transaction->amount * 100) !== $binding['amount_minor']
            || ! in_array($binding['product_id'], $event['filter_ids'], true)) {
            return null;
        }
        $address = trim((string) $order->billing_email);

        return filter_var($address, FILTER_VALIDATE_EMAIL)
            && strcasecmp($address, trim((string) $submission->email)) === 0 ? $address : null;
    }

    public function canShare(?int $environmentId = null): bool
    {
        $binding = self::bindingFor($environmentId ?? (int) config('services.paid_google_drive.environment_id'));
        if (! $binding) {
            return false;
        }

        return $this->readyToShare(
            Http::withToken($this->token())->connectTimeout(4)->timeout(8),
            $this->fileUrl($binding),
            $binding['legacy'],
        );
    }

    private function readyToShare(PendingRequest $http, string $url, bool $legacy): bool
    {
        $response = $http->get($url, ['fields' => 'mimeType,trashed,capabilities(canShare)']);
        if (! $response->successful() || $response->json('trashed') !== false
            || $response->json('mimeType') !== 'application/vnd.google-apps.document'
            || $response->json('capabilities.canShare') !== true) {
            return false;
        }

        if ($legacy) {
            return true;
        }

        // Additional spaces must keep general access restricted. Fail closed
        // when the service cannot inspect the complete ACL, including pages.
        $page = null;
        for ($i = 0; $i < 10; $i++) {
            $query = ['pageSize' => 100, 'fields' => 'nextPageToken,permissions(type,role)'];
            if ($page !== null) {
                $query['pageToken'] = $page;
            }
            $permissions = $http->get($url.'/permissions', $query);
            $entries = $permissions->json('permissions');
            if (! $permissions->successful() || ! is_array($entries)) {
                return false;
            }
            foreach ($entries as $entry) {
                if (! in_array($entry['type'] ?? null, ['user', 'group'], true)) {
                    return false;
                }
            }
            $page = $permissions->json('nextPageToken');
            if ($page === null) {
                return true;
            }
            if (! is_string($page) || $page === '') {
                return false;
            }
        }

        return false;
    }

    public function grant(string $address, callable $eligible, int $environmentId): bool
    {
        $binding = self::bindingFor($environmentId);
        if (! $binding) {
            return false;
        }
        $url = $this->fileUrl($binding);
        $message = $binding['legacy'] ? self::MESSAGE : self::GENERIC_MESSAGE;

        // Google does not support concurrent permission mutations on a file.
        return Cache::lock('paid-doc-share:'.hash('sha256', $url), $binding['legacy'] ? 25 : 120)->block(8, function () use ($url, $address, $eligible, $message, $binding) {
            $http = Http::withToken($this->token())->connectTimeout(4)->timeout(8);
            if ((! $binding['legacy'] && ! $this->readyToShare($http, $url, false)) || ! $eligible()) {
                return false;
            }

            // Google emails the link as part of granting the named reader permission.
            // Do not retry automatically if a request may already have been accepted.
            $response = $http->post($url.'/permissions?sendNotificationEmail=true&fields=id%2Ctype%2Crole&emailMessage='.rawurlencode($message), [
                'type' => 'user', 'role' => 'reader', 'emailAddress' => $address,
            ]);
            if (! $response->successful() || ! $response->json('id')
                || $response->json('type') !== 'user' || $response->json('role') !== 'reader') {
                throw new RuntimeException('Drive did not confirm the individual viewer grant.');
            }

            return true;
        });
    }

    private function fileUrl(array $binding): string
    {
        return self::DRIVE.rawurlencode($binding['file_id']);
    }

    private function token(): string
    {
        $decoded = base64_decode((string) config('services.paid_google_drive.credentials_base64'), true);
        $credentials = is_string($decoded) ? json_decode($decoded, true) : null;
        if (($credentials['type'] ?? null) !== 'service_account'
            || ! filter_var($credentials['client_email'] ?? '', FILTER_VALIDATE_EMAIL)
            || ! is_string($credentials['private_key'] ?? null)) {
            throw new RuntimeException('Drive service identity is not configured.');
        }
        $now = time();
        $assertion = JWT::encode([
            'iss' => $credentials['client_email'],
            'scope' => 'https://www.googleapis.com/auth/drive',
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 300,
        ], $credentials['private_key'], 'RS256');
        $response = Http::asForm()->connectTimeout(4)->timeout(8)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion,
        ]);
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Drive service identity could not authenticate.');
        }

        return $token;
    }
}
