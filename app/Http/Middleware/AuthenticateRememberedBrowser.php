<?php

namespace App\Http\Middleware;

use App\Support\Auth\RememberedBrowser;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateRememberedBrowser extends AuthenticateSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession()) {
            $remembered = app(RememberedBrowser::class);
            $deadline = $request->session()->get(RememberedBrowser::SESSION_DEADLINE);
            $guard = Auth::guard('web');

            if ($deadline && now()->getTimestamp() >= $deadline) {
                $guard->logoutCurrentDevice();
                $remembered->forget($request);
                $request->session()->forget(['current_environment_id', 'password_hash_web']);
                $request->session()->migrate(true);
            } elseif (! $request->bearerToken()
                && (($request->isMethod('GET') && $request->is('api/session/user'))
                    || ($request->isMethod('POST') && $request->is('api/session/logout')))
                && ! $guard->check()) {
                $remembered->restore($request);
            }
        }

        return parent::handle($request, $next);
    }
}
