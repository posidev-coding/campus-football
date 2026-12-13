<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\MemberMessages;
use Illuminate\Support\Str;

/**
 * "Pat Summitt invited you to Friends & Family": one person asked into one
 * private Bowl Group, by name. Sent by pickem:group-invite to the accounts
 * its owner picked.
 *
 * One button, which signs the reader in and lands on /bowls/{code}, where
 * arriving takes the seat: in the group, and in the Stocking Stuffer Bowl Challenge
 * with the same picks. Unlike the opening it carries NO plain link to share:
 * who is in a private group is its owner's to decide.
 *
 * The owner's name and the group's name are text somebody typed, and here
 * they appear in lines of Markdown, so both go through plain() first. The
 * button's label does not need it: the mail prints that outside Markdown.
 */
class BowlGroupInvite extends MemberMessageNotification
{
    public function __construct(bool $mail, public readonly Group $group, public readonly User $inviter)
    {
        parent::__construct($mail);
    }

    /** Whose invitation it is: the person who started the group. */
    public static function inviterFor(Group $group): ?User
    {
        return $group->members()
            ->wherePivot('role', GroupMember::COMMISSIONER)
            ->orderBy('group_members.id')
            ->first();
    }

    protected function kind(): string
    {
        return MemberMessages::BOWL_GROUP_INVITE;
    }

    protected function family(): string
    {
        return 'notify.bowl_group_invite';
    }

    protected function replacements(): array
    {
        return [
            'inviter' => $this->plain($this->inviter->first_name.' '.$this->inviter->last_name),
            'group' => $this->plain($this->group->name),
        ];
    }

    protected function blocks(User $notifiable): array
    {
        return [
            ...$this->line('notify.bowl_group_invite.body', $notifiable, $this->replacements()),
            ...$this->button($notifiable, 'Join '.Str::squish($this->group->name), SignInDestination::Bowl, $this->group->code, $this->address()),
            ...$this->heading('notify.bowl_group_invite.challenge_title', $notifiable),
            ...$this->line('notify.bowl_group_invite.challenge', $notifiable, $this->replacements()),
            ...$this->prize('notify.bowl_group_invite.prize', $notifiable),
        ];
    }

    protected function landing(User $notifiable): ?string
    {
        return $this->address();
    }

    private function address(): string
    {
        return route('bowl.group', ['code' => $this->group->code]);
    }

    /** One line, with everything Markdown or HTML would act on taken out. */
    private function plain(string $typed): string
    {
        return Str::squish(str_replace(['[', ']', '(', ')', '<', '>', '*', '_', '`', '#', '~', '|', '\\', '!'], ' ', $typed));
    }
}
