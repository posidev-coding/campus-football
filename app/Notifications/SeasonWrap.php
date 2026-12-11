<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\User;
use App\Support\MemberMessages;

/**
 * "Thanks for the season. Bowls are next." — the thank-you, sent once by
 * pickem:season-wrap to every confirmed account that made a pick this
 * season (bowl-pickem.md, slice 7a).
 *
 * Four lines and at most one button. `notify.season_wrap.owed` is the
 * sentence owning that championship week never got a slate; it is a line of
 * its own so it can be deleted from Voice without touching anything here.
 *
 * The button, "See how the season finished", opens the reader's OWN weekly
 * group on its standings (User::seasonGroup(), SignInDestination::
 * GroupStandings). Somebody with no weekly group gets no button — never some
 * other group's, and never a button to an empty page.
 */
class SeasonWrap extends MemberMessageNotification
{
    public const BUTTON = 'See how the season finished';

    protected function kind(): string
    {
        return MemberMessages::SEASON_WRAP;
    }

    protected function family(): string
    {
        return 'notify.season_wrap';
    }

    protected function blocks(User $notifiable): array
    {
        $blocks = [
            ...$this->line('notify.season_wrap.thanks', $notifiable),
            ...$this->line('notify.season_wrap.bowl', $notifiable),
            ...$this->line('notify.season_wrap.owed', $notifiable),
            ...$this->line('notify.season_wrap.sign_in', $notifiable),
        ];

        $standings = $this->landing($notifiable);

        if ($standings === null) {
            return $blocks;
        }

        return [
            ...$blocks,
            ...$this->button($notifiable, self::BUTTON, SignInDestination::GroupStandings, null, $standings),
        ];
    }

    /** Their own group's standings, or nowhere. */
    protected function landing(User $notifiable): ?string
    {
        $group = $notifiable->seasonGroup();

        return $group === null ? null : route('pickem.group', ['group' => $group, 'view' => 'standings']);
    }
}
