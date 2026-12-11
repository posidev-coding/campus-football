<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Support\Brand;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The link somebody asked for on the login screen.
 *
 * Not queued itself: App\Jobs\MailSignInLink already runs on the queue and
 * sends it with notifyNow(), so the link is minted the moment it is mailed
 * and its hour starts then. `for:` is passed to Voice explicitly — there is
 * no signed-in user inside a job to fall back to.
 */
class SignInLinkNotification extends Notification
{
    public function __construct(public SignInDestination $to = SignInDestination::Home, public ?string $code = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Your sign-in link — '.Brand::name())
            ->greeting('Hey, '.$notifiable->first_name.'.')
            ->line(Voice::line('mail.link.intro', for: $notifiable))
            ->action('Sign me in', SignInLink::requested($notifiable, $this->to, $this->code))
            ->line('The link works once and expires in '.SignInLink::REQUESTED_MINUTES.' minutes. If you did not ask for it, ignore this — nobody gets in without it.')
            ->salutation('— '.Brand::name());
    }
}
