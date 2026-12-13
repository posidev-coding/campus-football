<?php

namespace App\Notifications;

use App\Support\Bowl;
use App\Support\Brand;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\URL;

/**
 * Branded, queued replacement for the framework's VerifyEmail — same reasoning
 * as ResetPasswordNotification, with one addition.
 *
 * This is the first thing a new account receives, so it is the one transactional
 * email that gets to have a personality. It speaks through `Voice`, and it
 * passes `$for:` EXPLICITLY: `Voice::line()` falls back to `auth()->user()`,
 * which is null inside a queued job, so an omitted argument would silently
 * render every reader the PG-13 line regardless of what they chose at signup.
 *
 * The verify URL is built exactly as the framework builds it — a temporary
 * signed route over the id and a sha1 of the email — so `EmailVerificationRequest`
 * validates it unchanged and nothing about the receiving end has to know this
 * class exists.
 */
class VerifyEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$intro, $stakes] = $this->body($notifiable);

        return (new MailMessage)
            ->subject('Confirm your email — '.Brand::name())
            ->greeting('Welcome, '.$notifiable->first_name.'.')
            ->line($intro)
            ->line($stakes)
            ->action('Confirm my email', $this->verificationUrl($notifiable))
            ->line('If you did not create an account, you can ignore this and nothing happens.')
            ->salutation('— '.Brand::name());
    }

    /**
     * The two lines above the button: where the reader stands, then what
     * confirming does for them.
     *
     * Somebody seated in the bowl house came in through the bowl door: they
     * are in already and may be picking already, so the mail says that and
     * then the one thing that is true of their email, the standings line
     * (Bowl::confirmationLine — the deadline while the window is open, no
     * date once it has closed or cannot be read). Everybody else gets the
     * general pair.
     *
     * Neither pair names a Tallboy or XP. The grant still lands on the tap
     * (GrantVerificationReward); the mail stopped advertising it on
     * 2026-12-12, because it was the first thing a bowl player read and no
     * part of the game they had just joined.
     *
     * @return array{0: string, 1: string}
     */
    private function body(object $notifiable): array
    {
        $standings = Bowl::confirmationLine($notifiable);

        if ($standings === null) {
            return [
                Voice::line('mail.verify.intro', for: $notifiable),
                Voice::line('mail.verify.reward', for: $notifiable),
            ];
        }

        return [
            Voice::line('mail.verify.bowl', for: $notifiable),
            Voice::line($standings['key'], $standings['replace'], $notifiable),
        ];
    }

    /**
     * The framework's own signature, reproduced rather than reinvented: change
     * the parameters and the stock EmailVerificationRequest stops validating.
     */
    private function verificationUrl(object $notifiable): string
    {
        /*
         * An account with no password gets an emailed sign-in link instead:
         * `verification.verify` sits behind `auth`, and a passwordless reader
         * in a signed-out browser could never get past it. Opening the link
         * confirms the address and signs them in. Same mail, one mail.
         */
        if (! $notifiable->hasPassword()) {
            // Seated in the bowl house — the bowl door's own accounts — the
            // link lands back on /bowls, never on Home's onboarding and team
            // picker, which are on no bowl path (bowl-pickem.md, slice 5).
            return SignInLink::mailed($notifiable, Bowl::confirmationLanding($notifiable));
        }

        return URL::temporarySignedRoute(
            'verification.verify',
            Carbon::now()->addMinutes(Config::get('auth.verification.expire', 60)),
            [
                'id' => $notifiable->getKey(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ]
        );
    }
}
