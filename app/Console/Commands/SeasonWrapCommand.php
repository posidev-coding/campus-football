<?php

namespace App\Console\Commands;

use App\Console\Concerns\SendsMemberMessage;
use App\Models\User;
use App\Support\MemberMessages;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * The season's thank-you (docs/plans/bowl-pickem.md, slice 7a): "Thanks for
 * the season. Bowls are next." Sent once, by a person, to every confirmed
 * account that made at least one pick this season. Everybody else hears only
 * the opening (pickem:bowl-invite).
 *
 *   --dry    who would get it, on which channel, with which button — and
 *            whether today's mail budget covers it. Sends nothing.
 *   --user   one account only, by id or email, so the real mail can be read
 *            in a real inbox first. That account must be in the audience.
 *
 * The flow, the ledger that stops a second send, and the budget are
 * App\Console\Concerns\SendsMemberMessage; the message is
 * App\Notifications\SeasonWrap.
 */
class SeasonWrapCommand extends Command
{
    use SendsMemberMessage;

    protected $signature = 'pickem:season-wrap
                            {--dry : Print who would get what on which channel, and send nothing}
                            {--user= : Send to this one account only, by id or email}';

    protected $description = 'Send the season\'s thank-you to every confirmed account that made a pick this season';

    public function handle(): int
    {
        return $this->deliver();
    }

    protected function message(): string
    {
        return MemberMessages::SEASON_WRAP;
    }

    protected function batchName(): string
    {
        return 'Season thank-you';
    }

    protected function audience(): Builder
    {
        return MemberMessages::seasonWrapAudience();
    }

    protected function outside(User $user): string
    {
        return $user->email_verified_at === null
            ? 'their address is not confirmed'
            : 'they made no pick on a weekly slate this season';
    }

    protected function detailHeading(): ?string
    {
        return 'Button';
    }

    /** The one button the thank-you can carry, or why this reader gets none. */
    protected function detail(User $user): string
    {
        $group = $user->seasonGroup();

        return $group === null ? 'none: no weekly group' : $this->typed($group->name).' standings';
    }
}
