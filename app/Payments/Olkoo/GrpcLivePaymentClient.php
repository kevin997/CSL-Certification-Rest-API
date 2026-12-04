<?php

namespace App\Payments\Olkoo;

use App\Payments\Olkoo\Contract\LivePaymentRead;
use App\Payments\Olkoo\Contract\LiveLinkBinding;
use App\Payments\Olkoo\Contract\LiveLinkExchange;
use App\Payments\Olkoo\Contract\LivePaymentStart;
use App\Payments\Olkoo\Contract\LivePaymentStatus;
use App\Payments\Olkoo\Contract\LivePaymentStatus\State;
use Firebase\JWT\JWT;
use Grpc\ChannelCredentials;
use Throwable;

final class GrpcLivePaymentClient implements LivePaymentClient, MerchantConnectionBridge
{
    /** The endpoint and secrets come from the deployment, never from an order or an instructor field. */
    public function __construct(private readonly array $config) {}

    public function ready(): bool
    {
        return ($this->config['checkout_enabled'] ?? null) === true && $this->transportReady()
            && (($this->config['linked_spaces'] ?? false) === true
                || preg_match('/^[A-Za-z0-9][A-Za-z0-9_:.@-]{0,127}$/D', (string) ($this->config['integration_client'] ?? '')) === 1)
            && preg_match('#^[A-Za-z0-9_=+/-]{43,128}$#D', (string) ($this->config['assertion_secret'] ?? '')) === 1;
    }

    public function transportReady(): bool
    {
        return extension_loaded('grpc')
            && preg_match('/^[a-z0-9][a-z0-9.-]{1,247}:[1-9][0-9]{1,4}$/D', (string) ($this->config['grpc_endpoint'] ?? '')) === 1
            && $this->readable('grpc_ca') && $this->readable('grpc_client_key') && $this->readable('grpc_client_certificate');
    }

    public function exchangeConnection(string $assertion, string $code, string $verifier): ?array
    {
        if (! $this->transportReady()) {
            return null;
        }
        $stub = null;
        try {
            $stub = $this->stub();
            [$reply, $status] = $stub->exchange(new LiveLinkExchange([
                'assertion' => $assertion, 'code' => $code, 'verifier' => $verifier,
            ]));
            return $status->code === \Grpc\STATUS_OK && $reply instanceof LiveLinkBinding
                ? ['channel' => $reply->getChannel(), 'business' => $reply->getBusiness(), 'app' => $reply->getApp(), 'state' => 'connected', 'checkout_ready' => $reply->getCheckoutReady()]
                : null;
        } catch (Throwable) {
            return null;
        } finally {
            $stub?->close();
        }
    }

    public function start(string $orderId, int $amountXaf, string $consentReference, string $phoneDigits, ?int $space = null): ?array
    {
        return $this->call(new LivePaymentStart([
            'order_id' => $orderId, 'currency' => 'XAF', 'amount_minor' => $amountXaf,
            'buyer_consent_reference' => $consentReference, 'payer_phone_digits' => $phoneDigits,
        ]), $space);
    }

    public function read(string $orderId, ?string $reference, ?int $space = null): ?array
    {
        return $this->call(new LivePaymentRead(['order_id' => $orderId, 'deposit_reference' => $reference ?? '']), $space);
    }

    private function call(LivePaymentStart|LivePaymentRead $request, ?int $space): ?array
    {
        if (! $this->ready()) {
            return null;
        }
        $stub = null;
        try {
            $stub = $this->stub();
            $ts = time();
            $linked = ($this->config['linked_spaces'] ?? false) === true;
            if ($linked && ($space === null || $space < 1)) {
                return null;
            }
            $client = $linked ? "kursa:live:space:{$space}" : $this->config['integration_client'];
            $assertion = JWT::encode([
                'iss' => 'kursa-live-checkout', 'aud' => 'olkoo-pay-merchant-live', 'sub' => "client:{$client}",
                'actor_type' => 'service', 'client_id' => $client, 'is_active' => true, 'scopes' => ['pay:merchant-checkout:live'],
                'nbf' => $ts - 2, 'iat' => $ts, 'exp' => $ts + 45, 'jti' => bin2hex(random_bytes(16)),
            ], $this->config['assertion_secret'], 'HS256');
            $metadata = ['x-olkoo-identity' => [$assertion]];
            [$reply, $status] = $request instanceof LivePaymentStart
                ? $stub->start($request, $metadata, ['timeout' => 18000000])
                : $stub->read($request, $metadata, ['timeout' => 9000000]);
            if ($status->code !== \Grpc\STATUS_OK || ! $reply instanceof LivePaymentStatus
                || ! preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $reply->getDepositReference())) {
                return null;
            }
            $state = match ($reply->getState()) {
                State::CHECKING => 'checking', State::CONFIRMED => 'confirmed', State::REJECTED => 'rejected',
                default => null,
            };

            return $state === null ? null : ['reference' => $reply->getDepositReference(), 'state' => $state];
        } catch (Throwable) {
            // Do not reflect transport details, identity assertions, or payer data to the checkout.
            return null;
        } finally {
            $stub?->close();
        }
    }

    private function stub(): LivePaymentGrpcStub
    {
        $ca = @file_get_contents($this->config['grpc_ca']);
        $private = @file_get_contents($this->config['grpc_client_key']);
        $certificate = @file_get_contents($this->config['grpc_client_certificate']);
        if (! is_string($ca) || ! is_string($private) || ! is_string($certificate)) {
            throw new \LogicException('Private Olkoo Pay transport unavailable');
        }

        return new LivePaymentGrpcStub($this->config['grpc_endpoint'], [
            'credentials' => ChannelCredentials::createSsl($ca, $private, $certificate),
            'grpc.max_receive_message_length' => 4096, 'grpc.enable_retries' => 0,
        ]);
    }

    private function readable(string $setting): bool
    {
        $path = $this->config[$setting] ?? '';

        return is_string($path) && str_starts_with($path, '/') && is_file($path) && is_readable($path)
            && (int) filesize($path) > 0 && (int) filesize($path) <= 131072;
    }
}
