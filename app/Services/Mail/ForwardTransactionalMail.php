<?php

namespace App\Services\Mail;

use App\Mail\OrderConfirmation;
use App\Mail\WelcomeToEnvironment;
use App\Models\Environment;
use App\Models\EmailSuppression;
use App\Models\EnvironmentUser;
use App\Models\Order;
use App\Models\User;
use App\Services\Auth\PasswordSetupLinkService;
use App\Support\Tenancy\TenantUrl;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

final class ForwardTransactionalMail
{
    private const TABLE = 'forward_transactional_mail';

    public function enabled(Environment $space): bool
    {
        return $this->enrolled((int) $space->id)
            && (bool) $space->is_active
            && TenantUrl::isLive($space);
    }

    private function enrolled(int $spaceId): bool
    {
        return in_array($spaceId, $this->enrolledSpaceIds(), true);
    }

    /** @return list<int> */
    private function enrolledSpaceIds(): array
    {
        $ids = [];
        foreach ((array) config('olkoo_forward_mail.spaces', []) as $value) {
            if (! is_string($value) || ! ctype_digit($value)) {
                continue;
            }
            $id = (int) $value;
            if ($id > 0 && (string) $id === $value) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    public function routesOrder(Order $order): bool
    {
        // Never switch an already staged notification back to SMTP, even when rolling back the flag.
        if (Schema::hasTable(self::TABLE) && $this->event((int) $order->environment_id, 'order', (int) $order->id)->exists()) {
            return true;
        }
        $start = config('olkoo_forward_mail.starts_at');

        return is_string($start) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $start)
            && $order->environment && $this->enabled($order->environment)
            && $order->created_at && $order->created_at->gte(Carbon::parse($start));
    }

    /** Caller must be the checkout-created learner membership path, inside its transaction. */
    public function stageSetup(User $user, Environment $space, PasswordSetupLinkService $links): ?string
    {
        if (! $this->enabled($space) || ! $this->activeLearner($user, (int) $space->id)
            || $this->event((int) $space->id, 'setup', (int) $user->id)->exists()
            || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)
            || $this->tokenRow($user)) {
            // Never replace a live token issued by account recovery or another training space.
            return null;
        }
        $config = config('auth.passwords.'.config('auth.defaults.passwords'));
        if (($config['driver'] ?? 'database') !== 'database' || ($config['connection'] ?? null) !== null
            || (int) $config['expire'] < 10) {
            throw new \RuntimeException('Unsupported checkout password broker.');
        }

        // Conditional replacement or a unique insert, never delete-and-replace an existing live hash.
        // Concurrent legacy recovery may still supersede this token; drain checks the hash before enqueue.
        $raw = Str::random(64);
        $hash = Hash::make($raw);
        $table = DB::table($config['table']);
        $email = $user->getEmailForPasswordReset();
        $values = ['token' => $hash, 'created_at' => now()];
        $written = (clone $table)->where('email', $email)
            ->where('created_at', '<=', now()->subMinutes((int) $config['expire']))->update($values);
        if (! $written && ! $table->insertOrIgnore(['email' => $email] + $values)) {
            return null;
        }

        $url = $links->urlForToken($user, $space, $raw);
        $this->insert((int) $space->id, 'setup', (int) $user->id, $user->email,
            new WelcomeToEnvironment($user, $space, null, $url), 120, (string) $space->primary_domain, $hash);

        return $url;
    }

    public function stageOrder(Order $order): void
    {
        if ($order->status !== 'completed' || ! filter_var($order->billing_email, FILTER_VALIDATE_EMAIL)
            || ! $order->environment || ! $this->enabled($order->environment)
            || $this->event((int) $order->environment_id, 'order', (int) $order->id)->exists()) {
            return;
        }

        $this->insert((int) $order->environment_id, 'order', (int) $order->id,
            $order->billing_email, new OrderConfirmation($order), 900, (string) $order->environment->primary_domain);
    }

    private function event(int $space, string $kind, int $id)
    {
        return DB::table(self::TABLE)->where([
            'environment_id' => $space, 'kind' => $kind, 'subject_id' => $id,
        ]);
    }

    private function insert(int $space, string $kind, int $id, string $email, Mailable $mail, int $ttl, string $host, ?string $proof = null): void
    {
        // The HTTP relay bypasses Laravel's MessageSending suppression listener.
        $suppressed = EmailSuppression::isSuppressed($email);
        $payload = $suppressed ? null : Crypt::encryptString(json_encode([
            'proof' => $proof, 'host' => $host,
            'message' => [
                'To' => $email, 'Subject' => $mail->envelope()->subject,
                'HtmlBody' => (string) $mail->render(), 'ExpiresInSeconds' => $ttl,
            ],
        ], JSON_THROW_ON_ERROR));
        DB::table(self::TABLE)->upsert([[
            'environment_id' => $space, 'kind' => $kind, 'subject_id' => $id,
            'event_key' => (string) Str::uuid(),
            'payload' => $payload,
            'status' => $suppressed ? 'suppressed' : 'pending', 'retry_at' => now(),
            'expires_at' => now()->addMinutes($kind === 'setup' ? 5 : 1440),
            'created_at' => now(), 'updated_at' => now(),
        ]], ['environment_id', 'kind', 'subject_id'], ['subject_id']);
    }

    private function activeLearner(User $user, int $space): bool
    {
        return EnvironmentUser::where('environment_id', $space)->where('user_id', $user->id)
            ->where('role', 'learner')->where('is_account_setup', false)->exists();
    }

    private function tokenRow(User $user): ?object
    {
        $config = config('auth.passwords.'.config('auth.defaults.passwords'));

        return DB::connection($config['connection'] ?? null)->table($config['table'])
            ->where('email', $user->getEmailForPasswordReset())
            ->where('created_at', '>', now()->subMinutes((int) $config['expire']))->first();
    }

    /** Bounded scheduler batch. This submits to the relay, not the recipient's inbox. */
    public function drain(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        DB::table(self::TABLE)->where('status', 'pending')->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'payload' => null, 'updated_at' => now()]);

        $spaceIds = $this->enrolledSpaceIds();
        if ($spaceIds === []) {
            return;
        }

        // A paused space must not consume another space's batch slots.
        $due = DB::table(self::TABLE)->where('status', 'pending')->whereIn('environment_id', $spaceIds)
            ->where('retry_at', '<=', now())->orderBy('id')->limit(10)->get();

        foreach ($due as $row) {
            if (! $this->enrolled((int) $row->environment_id)) {
                continue;
            }
            $query = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending');
            if (! $query->where('retry_at', '<=', now())->update(['retry_at' => now()->addMinutes(2)])) {
                continue;
            }
            $finish = static fn (string $state, ?string $relayId = null) => DB::table(self::TABLE)
                ->where('id', $row->id)->where('status', 'pending')
                ->update(['status' => $state, 'payload' => null, 'relay_message_id' => $relayId, 'updated_at' => now()]);

            try {
                $data = json_decode(Crypt::decryptString($row->payload), true, 512, JSON_THROW_ON_ERROR);
                $space = Environment::find($row->environment_id);
                $message = $data['message'];
                if (! $space || ! $this->enabled($space) || $data['host'] !== $space->primary_domain
                    || ! $this->currentRecipient($row, $message['To'], $data['proof'])) {
                    $finish('cancelled');
                    continue;
                }
                // A new hard bounce may have arrived while this notification was queued.
                if (EmailSuppression::isSuppressed($message['To'])) {
                    $finish('suppressed');
                    continue;
                }
                $result = $this->submit($message, 'kursa-forward:'.$row->event_key);
                if (is_string($result)) {
                    $finish('accepted', $result);
                } elseif ($result === false) {
                    $finish('rejected');
                }
            } catch (Throwable $exception) {
                // Exceptions may embed message content; record identifiers and exception class only.
                Log::warning('Forward transactional mail pending', ['event_id' => $row->id, 'type' => $exception::class]);
            }
        }
    }

    private function currentRecipient(object $row, string $email, ?string $proof): bool
    {
        if ($row->kind === 'setup') {
            $user = User::find($row->subject_id);
            if (! $user || $user->email !== $email || ! $this->activeLearner($user, (int) $row->environment_id)) {
                return false;
            }
            $token = $this->tokenRow($user);

            return $proof !== null && $token && hash_equals($proof, $token->token);
        }

        return $row->kind === 'order' && Order::query()->whereKey($row->subject_id)
            ->where('environment_id', $row->environment_id)->where('status', 'completed')
            ->first()?->billing_email === $email;
    }

    /** UUID means durably queued; false is a definitive request rejection; null permits an identical retry. */
    private function submit(array $message, string $key): string|bool|null
    {
        $url = config('olkoo_mail.endpoint');
        $ca = config('olkoo_mail.ca_file');
        $file = config('olkoo_mail.token_file');
        if (! is_string($url) || ! preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/email$~D', $url)
            || ! is_string($ca) || ! is_file($ca) || ! is_readable($ca)
            || ! is_string($file) || ! is_file($file) || ! is_readable($file)) {
            throw new \RuntimeException('Olkoo mail settings unavailable.');
        }
        $bearer = trim((string) @file_get_contents($file, false, null, 0, 200));
        if (! preg_match('/^[A-Za-z0-9_-]{43,160}$/D', $bearer)) {
            throw new \RuntimeException('Olkoo mail authentication unavailable.');
        }

        $response = Http::withOptions(['verify' => $ca, 'allow_redirects' => false, 'proxy' => ''])
            ->withToken($bearer)->withHeader('Idempotency-Key', $key)
            ->acceptJson()->connectTimeout(2)->timeout(6)->post($url, $message);
        $id = $response->json('MessageID');
        if ($response->status() === 202 && $response->json('ErrorCode') === 0
            && is_string($id) && Str::isUuid($id)) {
            return $id;
        }

        return in_array($response->status(), [400, 409, 413, 422], true) ? false : null;
    }
}
