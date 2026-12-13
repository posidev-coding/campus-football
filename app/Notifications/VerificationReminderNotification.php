<?php

namespace App\Notifications;

use App\Models\User;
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
 * The self-destruct warning: sent once, three days before a never-verified
 * account is pruned. `User::prunable()` REQUIRES the stamp this mail leaves
 * behind (`verification_reminded_at`), so nobody is ever deleted unwarned —
 * a mail outage pauses the countdown rather than breaking the promise.
 *
 * Queued and branded like VerifyEmailNotification, and `for:` is passed
 * explicitly for the same reason: inside a queued job there is no
 * authenticated user for Voice to fall back to.
 */
class VerificationReminderNotification extends Notification implements ShouldQueue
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
        $days = ['days' => User::VERIFICATION_REMINDER_LEAD_DAYS];

        // Somebody seated in the bowl house is told what the tap does for
        // their picks (Bowl::confirmationLine, the bowl screen's own band);
        // everybody else, that it keeps the account. Neither names a Tallboy.
        $standings = Bowl::confirmationLine($notifiable);

        return (new MailMessage)
            ->subject(Voice::line('mail.reminder.subject', $days, $notifiable).' — '.Brand::name())
            ->greeting('Hey, '.$notifiable->first_name.'.')
            ->line(Voice::line('mail.reminder.intro', $days, $notifiable))
            ->line($standings === null
                ? Voice::line('mail.reminder.outro', $days, $notifiable)
                : Voice::line($standings['key'], $standings['replace'], $notifiable))
            ->action('Confirm my email', $this->verificationUrl($notifiable))
            ->line("If this wasn't you, do nothing — the account removes itself.")
            ->salutation('— '.Brand::name());
    }

    /**
     * The framework's own signature, reproduced exactly as
     * VerifyEmailNotification reproduces it, so the stock
     * EmailVerificationRequest validates this link unchanged.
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
