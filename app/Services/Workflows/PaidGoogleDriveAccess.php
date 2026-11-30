<?php

namespace App\Services\Workflows;

use App\Models\Order;
use App\Models\SalesFormSubmission;
use App\Models\Transaction;
use Firebase\JWT\JWT;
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

    public static function productFor(int $environmentId): ?int
    {
        $config = config('services.paid_google_drive', []);
        $product = (int) ($config['product_id'] ?? 0);

        return $environmentId > 0 && (int) ($config['environment_id'] ?? 0) === $environmentId
            && $product > 0 && (int) ($config['sales_form_id'] ?? 0) > 0
            && (int) ($config['price_xaf'] ?? 0) > 0
            && preg_match('/^[A-Za-z0-9_-]{15,100}$/D', (string) ($config['file_id'] ?? ''))
            && filled($config['credentials_base64'] ?? null)
            ? $product : null;
    }

    public function address(array $event, int $environmentId): ?string
    {
        $order = $event['order'] ?? null;
        $transaction = $event['transaction'] ?? null;
        $submission = $event['consent'] ?? null;
        $product = self::productFor($environmentId);
        $price = (int) config('services.paid_google_drive.price_xaf');
        if (! $product || ! $order instanceof Order || ! $transaction instanceof Transaction
            || ! $submission instanceof SalesFormSubmission
            || (int) $order->environment_id !== $environmentId
            || $order->type !== Order::TYPE_SALES_FORM || $order->status !== Order::STATUS_COMPLETED
            || (int) $order->sales_form_submission_id !== (int) $submission->id
            || (int) $submission->sales_form_id !== (int) config('services.paid_google_drive.sales_form_id')
            || (int) $transaction->customer_id !== (int) $order->user_id
            || $order->currency !== 'XAF' || $transaction->currency !== 'XAF'
            || (float) $order->total_amount !== (float) $price
            || (float) $transaction->amount !== (float) $price
            || ! in_array($product, $event['filter_ids'], true)) {
            return null;
        }
        $address = trim((string) $order->billing_email);

        return filter_var($address, FILTER_VALIDATE_EMAIL)
            && strcasecmp($address, trim((string) $submission->email)) === 0 ? $address : null;
    }

    public function canShare(): bool
    {
        $response = Http::withToken($this->token())->connectTimeout(4)->timeout(8)
            ->get($this->fileUrl(), ['fields' => 'mimeType,trashed,capabilities(canShare)']);

        return $response->successful() && $response->json('trashed') === false
            && $response->json('mimeType') === 'application/vnd.google-apps.document'
            && $response->json('capabilities.canShare') === true;
    }

    public function grant(string $address, callable $eligible): bool
    {
        $url = $this->fileUrl();

        // Google does not support concurrent permission mutations on a file.
        return Cache::lock('paid-doc-share:'.hash('sha256', $url), 25)->block(8, function () use ($url, $address, $eligible) {
            $http = Http::withToken($this->token())->connectTimeout(4)->timeout(8);
            if (! $eligible()) {
                return false;
            }

            // Google emails the link as part of granting the named reader permission.
            // Do not retry automatically if a request may already have been accepted.
            $response = $http->post($url.'/permissions?sendNotificationEmail=true&fields=id%2Ctype%2Crole&emailMessage='.rawurlencode(self::MESSAGE), [
                'type' => 'user', 'role' => 'reader', 'emailAddress' => $address,
            ]);
            if (! $response->successful() || ! $response->json('id')
                || $response->json('type') !== 'user' || $response->json('role') !== 'reader') {
                throw new RuntimeException('Drive did not confirm the individual viewer grant.');
            }

            return true;
        });
    }

    private function fileUrl(): string
    {
        return self::DRIVE.rawurlencode((string) config('services.paid_google_drive.file_id'));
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
