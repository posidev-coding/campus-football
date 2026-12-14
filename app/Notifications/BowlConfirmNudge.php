<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\User;
use App\Support\Bowl;
use App\Support\MemberMessages;
use App\Support\SignInLink;
use Illuminate\Support\Facades\URL;

/**
 * "Confirm your email to keep your picks": one mail, the day before an
 * unconfirmed bowl player's window closes (bowl-pickem.md, "The confirmation
 * rule"). Sent by pickem:bowl-nudge.
 *
 * MAIL ONLY. The bowl screen already carries this in a band that cannot be
 * dismissed, and an inbox row would still be naming the deadline after it had
 * passed. It is the one member message that goes to an UNCONFIRMED address,
 * so it has its own mail gate (MemberMessages::nudgeRefusal).
 *
 * The line is the band's own (Bowl::confirmationLine), so the mail and the
 * screen cannot name two deadlines.
 */
class BowlConfirmNudge extends MemberMessageNotification
{
    public const BUTTON = 'Confirm my email';

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return $this->mail && MemberMessages::nudgeRefusal($notifiable) === null ? ['mail'] : [];
    }

    protected function kind(): string
    {
        return MemberMessages::BOWL_NUDGE;
    }

    protected function family(): string
    {
        return 'notify.bowl_nudge';
    }

    protected function blocks(User $notifiable): array
    {
        $standing = Bowl::confirmationLine($notifiable);

        return [
            ...($standing === null ? [] : $this->line($standing['key'], $notifiable, $standing['replace'])),
            ...$this->confirmButton($notifiable),
        ];
    }

    protected function landing(User $notifiable): ?string
    {
        return route('bowl');
    }

    /**
     * The link that confirms AND signs in. Never for an account that has a
     * password: a first confirmation by sign-in link clears it, so that
     * reader gets the ordinary confirmation link, as in the sign-up mail, good
     * for as long as the other one.
     *
     * @return list<array{type: 'line'|'button', text?: string, label?: string, url?: string}>
     */
    private function confirmButton(User $notifiable): array
    {
        if (! $notifiable->hasPassword()) {
            return $this->button($notifiable, self::BUTTON, SignInDestination::Bowl, null, route('bowl'));
        }

        return [['type' => 'button', 'label' => self::BUTTON, 'url' => URL::temporarySignedRoute(
            'verification.verify',
            now()->addDays(SignInLink::MAILED_DAYS),
            ['id' => $notifiable->getKey(), 'hash' => sha1($notifiable->getEmailForVerification())],
        )]];
    }
}
