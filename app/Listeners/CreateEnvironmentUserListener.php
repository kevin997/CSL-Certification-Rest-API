<?php

namespace App\Listeners;

use App\Events\UserCreatedDuringCheckout;
use App\Jobs\SendWhatsAppNotification;
use App\Mail\WelcomeToEnvironment;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\User;
use App\Notifications\EnvironmentAccountCreated;
use App\Services\Auth\PasswordSetupLinkService;
use App\Services\Mail\ForwardTransactionalMail;
use App\Services\TelegramService;
use App\Support\PhoneNumber;
use Carbon\Carbon;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class CreateEnvironmentUserListener implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 3;

    /**
     * Create the event listener.
     */
    public function __construct()
    {
        // Constructor is empty as we don't need any dependencies injected
    }

    /**
     * Handle the event.
     *
     * IDENTITY UNIFICATION: No longer creates separate environment credentials.
     * Users authenticate with their global password from the users table.
     */
    public function handle(UserCreatedDuringCheckout $event): void
    {
        $forward = app(ForwardTransactionalMail::class);
        $useForwardSetup = $event->passwordSetupRequired && $forward->enabled($event->environment);
        if ($useForwardSetup) {
            $url = DB::transaction(function () use ($event, $forward): ?string {
                $user = User::whereKey($event->user->id)->lockForUpdate()->firstOrFail();
                $space = Environment::findOrFail($event->environment->id);
                if (EnvironmentUser::where('user_id', $user->id)->where('environment_id', $space->id)->exists()) {
                    return null;
                }

                $membership = new EnvironmentUser;
                $membership->environment_id = $space->id;
                $membership->user_id = $user->id;
                $membership->role = 'learner';
                $membership->permissions = [];
                $membership->joined_at = Carbon::now();
                $membership->use_environment_credentials = false;
                $membership->is_account_setup = false;
                $membership->save();

                return $forward->stageSetup($user, $space, app(PasswordSetupLinkService::class));
            }, 3);
            if ($url) {
                $this->sendPasswordSetupWhatsApp($event->user->fresh(), $url);
            }

            if (is_string($url)) {
                $this->notifyAccountCreated($event);
            }

            return;
        }

        // Check if the user already has an environment user record for this environment
        $existingRecord = EnvironmentUser::where('user_id', $event->user->id)
            ->where('environment_id', $event->environment->id)
            ->first();

        if ($existingRecord) {
            // User already has access to this environment, nothing to do
            return;
        }

        // Create environment membership ONLY - no separate password!
        // User will authenticate with their global password from users table
        $environmentUser = new EnvironmentUser;
        $environmentUser->environment_id = $event->environment->id;
        $environmentUser->user_id = $event->user->id;
        $environmentUser->role = 'learner'; // Default role for checkout users
        $environmentUser->permissions = [];
        $environmentUser->joined_at = Carbon::now();
        $environmentUser->use_environment_credentials = false; // Uses global password
        $environmentUser->is_account_setup = false; // Not set up via registration
        $environmentUser->save();

        // Guest checkout: the account was created with a random password, so
        // send a one-time set-password link by email and WhatsApp.
        $passwordSetupUrl = $event->passwordSetupRequired
            ? $this->passwordSetupUrl($event->user, $event->environment)
            : null;

        $this->sendWelcomeEmail($event->user, $event->environment, $passwordSetupUrl);

        if ($passwordSetupUrl) {
            $this->sendPasswordSetupWhatsApp($event->user, $passwordSetupUrl);
        }

        $this->notifyAccountCreated($event);
    }

    private function notifyAccountCreated(UserCreatedDuringCheckout $event): void
    {
        // Dispatch telegram notification (without password).
        $notification = new EnvironmentAccountCreated(
            $event->user,
            $event->environment,
            null, // No separate password
            new TelegramService
        );
        $notification->toTelegram($notification);
    }

    /**
     * Send welcome email for environment access.
     *
     * IDENTITY UNIFICATION: No longer sends password - user uses their existing account.
     *
     * @param  User  $user
     * @param  Environment  $environment
     */
    private function sendWelcomeEmail($user, $environment, ?string $passwordSetupUrl = null): void
    {
        try {
            // Send the welcome email (no password - they use their existing account,
            // or the set-password link when this was a guest checkout).
            Mail::to($user->email)->send(new WelcomeToEnvironment($user, $environment, null, $passwordSetupUrl));

            // Log that the email was sent
            Log::info("Welcome email sent to {$user->email} for environment {$environment->name} (unified identity)");
        } catch (\Exception $e) {
            // Log any errors that occur during email sending
            Log::error("Failed to send welcome email to {$user->email}: {$e->getMessage()}");
        }
    }

    /**
     * One-time set-password link, shortened so it is readable in WhatsApp.
     */
    private function passwordSetupUrl($user, $environment): string
    {
        return app(PasswordSetupLinkService::class)->url($user, $environment);
    }

    private function sendPasswordSetupWhatsApp($user, string $url): void
    {
        $phone = preg_replace('/[^0-9]/', '', (string) $user->whatsapp_number);

        if (preg_match('/^2430[1-9]\d{8}$/', $phone)) {
            $phone = ltrim(PhoneNumber::normalize('+'.$phone), '+');
        }

        if (blank($phone)) {
            return;
        }

        $message = "Bonjour {$user->name}, votre compte est créé. Définissez votre mot de passe pour accéder à vos cours : {$url}";

        SendWhatsAppNotification::dispatch($phone, $message, verifyRecipient: true)->afterCommit();
    }
}
