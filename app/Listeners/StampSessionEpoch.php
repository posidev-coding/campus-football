<?php

namespace App\Listeners;

use App\Support\SignInLink;
use Illuminate\Auth\Events\Login;

/**
 * Stamp every new session with the epoch its account signed in under.
 *
 * Half of how an emailed link ends an account's other sessions; the other
 * half is App\Http\Middleware\EndStaleSessions, which signs out a session
 * whose stamp no longer matches. On the Login EVENT, so every way in — the
 * password form, an emailed link, impersonation, the remember cookie — is
 * stamped without any of them having to remember to.
 *
 * An account whose epoch is null (every account a link has not confirmed)
 * stamps null and is never signed out by it.
 */
class StampSessionEpoch
{
    public function handle(Login $event): void
    {
        /*
         * The session STORE rather than the request's: it is the same object
         * on a web request (StartSession hands the request this store), and
         * it is also there on a Livewire update, where the login form signs
         * people in. Outside a request nothing saves it, so this is inert.
         */
        if (! app()->bound('session')) {
            return;
        }

        session()->put(SignInLink::EPOCH_KEY, $event->user->session_epoch ?? null);
    }
}
