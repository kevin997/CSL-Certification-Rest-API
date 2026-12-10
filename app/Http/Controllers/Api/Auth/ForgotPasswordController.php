<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Mail\BootCampsResetMail;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Auth\Passwords\PasswordBroker;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ForgotPasswordController extends Controller
{
    /**
     * Send a reset link to the given user.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function sendResetLinkEmail(Request $request, BootCampsResetMail $olkoo)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'environment_id' => 'nullable|exists:environments,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $pilot = $olkoo->applies($request);
        if ($pilot) {
            // Use the verified space, never an environment ID supplied by the client.
            $request->merge(['environment_id' => BootCampsResetMail::SPACE]);
        }

        // Check if we need to use environment-specific credentials
        if ($request->has('environment_id')) {
            $environmentId = $request->environment_id;
            
            // Check if the user has environment-specific credentials
            $pivot = DB::table('environment_user')
                ->where('environment_id', $environmentId)
                ->where('environment_email', $request->email)
                ->where('use_environment_credentials', true)
                ->first();
            
            if ($pivot) {
                // Get the user's actual email for password reset
                $user = User::find($pivot->user_id);
                if ($user) {
                    // Store environment ID in the token data for later use
                    $request->merge(['email' => $user->email, '_environment_id' => $environmentId]);
                }
            }
        }

        if ($pilot) {
            $credentials = $request->only('email');
            $credentials[] = static fn ($users) => $users->whereHas(
                'environments', static fn ($spaces) => $spaces->whereKey(BootCampsResetMail::SPACE)
            );

            try {
                // The default provider may re-map an address through the session's
                // environment and bypass the membership filter. Reuse its token
                // repository but resolve this already mapped address only once.
                $broker = new PasswordBroker(
                    Password::broker()->getRepository(),
                    new EloquentUserProvider(app('hash'), User::class),
                    app('events'),
                );
                $broker->sendResetLink($credentials, static fn (User $user, string $token) => $olkoo->send($user, $token));
            } catch (Throwable $exception) {
                // The HTTP client exception may contain request data. Log only its type.
                Log::warning('BootCamps password reset enqueue failed', ['type' => $exception::class]);
            }

            return response()->json(['message' => str_starts_with(app()->getLocale(), 'fr')
                ? 'Si cette adresse correspond à un compte, consultez votre boîte de réception.'
                : 'If this address matches an account, check your inbox for reset instructions.']);
        }

        // We will send the password reset link to this user. Once we have attempted
        // to send the link, we will examine the response then see the message we
        // need to show to the user. Finally, we'll send out a proper response.
        $status = Password::sendResetLink(
            $request->only('email')
        );

        if ($status === Password::RESET_LINK_SENT) {
            return response()->json(['message' => __($status)]);
        }

        return response()->json(['email' => __($status)], 400);
    }
}
