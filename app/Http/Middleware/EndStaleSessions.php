<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\SignInLink;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign out a session its account has ended.
 *
 * The framework's AuthenticateSession does this by comparing password hashes,
 * and skips an account with no password — the accounts this exists for. So
 * the account carries a `session_epoch` instead (SignInLink::endSessions()
 * rolls it), each session carries the epoch it signed in under
 * (StampSessionEpoch), and a mismatch here ends the session.
 *
 * A null epoch on the account means nothing was ever ended, and the check
 * never runs: no existing account is touched by this until an emailed link
 * confirms it. The signed-out reader gets what the framework gives an
 * unauthenticated request — the login screen, or a 401 to a fetch.
 */
class EndStaleSessions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::guard('web')->user();

        if ($user instanceof User && $user->session_epoch !== null && $request->hasSession()
            && ! hash_equals($user->session_epoch, (string) $request->session()->get(SignInLink::EPOCH_KEY))) {
            Auth::guard('web')->logoutCurrentDevice();

            $request->session()->invalidate();
            $request->session()->regenerateToken();

            throw new AuthenticationException('Unauthenticated.', ['web'], route('login'));
        }

        return $next($request);
    }
}
