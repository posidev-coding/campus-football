<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\User;
use App\Support\MemberMessages;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Bowl Pick'em is open" — the opening, sent once by pickem:bowl-invite to
 * every account (bowl-pickem.md, slice 7b).
 *
 * One button into /bowls, then one per Bowl Group the founder named with
 * --groups: the merge deleted the old private groups, so the app does not
 * know who was Friends & Family and who was UT Work, and people sort
 * themselves. A group's button signs the reader in and lands on
 * /bowls/{code}, which seats them.
 *
 * Members forward mail, and a forwarded sign-in button is the reader's
 * account. So every group also carries its PLAIN link, /bowls/{code}, with a
 * line saying that is the one to share; with no groups named, the plain
 * /bowls link is offered instead.
 *
 * Group IDS at construction, never names or codes: the groups are re-read
 * when the mail is built, so one deleted since the send was queued is left
 * out rather than mailed as a dead link. A group's name appears only as a
 * button label, which the mail renders as escaped HTML — never in a line of
 * Markdown, where a name somebody typed could become a link. The label is
 * squished to ONE line first: the button is an HTML block, a blank line
 * ends an HTML block, and whatever followed one would be Markdown again.
 */
class BowlInvite extends MemberMessageNotification
{
    public const BUTTON = "Let's go bowling";

    /** Over the pitch for a private group. Says what it is, in every register. */
    public const START = 'Start your own group';

    /**
     * @param  list<int>  $groupIds  the Bowl Groups to offer, in the order given
     */
    public function __construct(bool $mail, public readonly array $groupIds = [])
    {
        parent::__construct($mail);
    }

    protected function kind(): string
    {
        return MemberMessages::BOWL_INVITE;
    }

    protected function family(): string
    {
        return 'notify.bowl_invite';
    }

    protected function blocks(User $notifiable): array
    {
        $blocks = [
            ...$this->line('notify.bowl_invite.body', $notifiable),
            ...$this->prize('notify.bowl_invite.prize', $notifiable),
            ...$this->button($notifiable, self::BUTTON, SignInDestination::Bowl, null, route('bowl')),
            ...$this->heading(self::START),
            ...$this->line('notify.bowl_invite.start', $notifiable),
        ];

        $groups = $this->groups();

        if ($groups->isEmpty()) {
            return [...$blocks, ...$this->shareLink('notify.bowl_invite.share', $notifiable, route('bowl'))];
        }

        $blocks = [...$blocks, ...$this->line('notify.bowl_invite.groups', $notifiable)];

        foreach ($groups as $group) {
            $plain = route('bowl.group', ['code' => $group->code]);

            $blocks = [
                ...$blocks,
                ...$this->button($notifiable, 'Join '.Str::squish($group->name), SignInDestination::Bowl, $group->code, $plain),
                ...$this->shareLink('notify.bowl_invite.share', $notifiable, $plain),
            ];
        }

        return $blocks;
    }

    protected function landing(User $notifiable): ?string
    {
        return route('bowl');
    }

    /**
     * The named Bowl Groups that still exist, in the order they were named.
     * Bowl Groups only — never the house, never a weekly group — and only a
     * code a sign-in link may carry, so a link is never minted to be refused.
     *
     * @return Collection<int, Group>
     */
    private function groups(): Collection
    {
        if ($this->groupIds === []) {
            return collect();
        }

        $order = array_flip($this->groupIds);

        return Group::query()
            ->bowlGroups()
            ->whereKey($this->groupIds)
            ->get()
            ->filter(fn (Group $group) => SignInDestination::Bowl->accepts($group->code))
            ->sortBy(fn (Group $group) => $order[$group->id])
            ->values();
    }
}
