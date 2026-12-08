<?php

namespace App\Jobs;

use App\Enums\SignInDestination;
use App\Jobs\Middleware\ThrottleMail;
use App\Models\User;
use App\Notifications\SignInLinkNotification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Look the address up and mail its account a sign-in link — or do nothing.
 *
 * The lookup lives HERE, off the request, so the screen that asked answers in
 * the same time whether or not the address has an account (SendSignInLink).
 * An address with no account and an admin's address both end silently:
 * mailing a stranger "there is no account" is the spam the limits exist to
 * stop, and an admin signs in through the panel with a password.
 */
class MailSignInLink implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $email, public SignInDestination $to, public ?string $code = null) {}

    public function handle(): void
    {
        $user = User::query()->where('email', $this->email)->first();

        if ($user === null || $user->isAdmin()) {
            return;
        }

        ThrottleMail::count();

        $user->notifyNow(new SignInLinkNotification($this->to, $this->code));
    }
}
