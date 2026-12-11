<?php

namespace App\Actions;

use App\Enums\SignInDestination;
use App\Jobs\MailSignInLink;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Email a sign-in link to whoever holds an address — or to nobody.
 *
 * The public end of App\Support\SignInLink: the login screen's "Email me a
 * sign-in link" today, and slice 5's door for an address that already has an
 * account. A form that mails any address it is given is a way to spam
 * strangers and a way to ask "is this person a member?", so two rules hold
 * for every caller:
 *
 * - THE SAME ANSWER WHETHER OR NOT THE ADDRESS HAS AN ACCOUNT. Both limits
 *   are counted for every submission, and the account is looked up inside
 *   the queued job, never here — so neither the reply nor the time it takes
 *   to come back depends on who is a member.
 * - Named limits per address and per IP, spelled out as constants (a derived
 *   window has failed open in this codebase before).
 */
class SendSignInLink
{
    public const PER_ADDRESS = 3;

    public const ADDRESS_WINDOW_SECONDS = 900;

    public const PER_IP = 10;

    public const IP_WINDOW_SECONDS = 3600;

    /**
     * Returns null when the link was queued, or the seconds until this
     * address and IP may ask again. `$code` is a Bowl Group code and rides
     * only with SignInDestination::Bowl (the bowl door).
     */
    public function handle(string $email, ?string $ip, SignInDestination $to = SignInDestination::Home, ?string $code = null): ?int
    {
        $email = Str::lower(trim($email));

        $limits = [
            'sign-in-link:address:'.hash('sha256', $email) => [self::PER_ADDRESS, self::ADDRESS_WINDOW_SECONDS],
            'sign-in-link:ip:'.($ip ?? 'unknown') => [self::PER_IP, self::IP_WINDOW_SECONDS],
        ];

        foreach ($limits as $key => [$attempts]) {
            if (RateLimiter::tooManyAttempts($key, $attempts)) {
                return RateLimiter::availableIn($key);
            }
        }

        foreach ($limits as $key => [, $window]) {
            RateLimiter::hit($key, $window);
        }

        MailSignInLink::dispatch($email, $to, $code);

        return null;
    }
}
