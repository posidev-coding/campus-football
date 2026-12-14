<?php

namespace App\Console\Commands;

use App\Console\Concerns\SendsMemberMessage;
use App\Models\User;
use App\Support\Bowl;
use App\Support\MemberMessages;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Confirm your email to keep your picks" (docs/plans/bowl-pickem.md, "The
 * confirmation rule"): one mail to each unconfirmed bowl player, the day
 * before their seven days are up. Once per reader, by the ledger.
 *
 *   --dry   who would get it, and when their window closes. Sends nothing.
 *   --user  one account only. Never widens the audience.
 *
 * Its own command and not part of pickem:bowl-remind, because a window can
 * close on a day with no games. Scheduled every morning at 8:00am ET; a day
 * with nobody due is a completed run with a zero on it.
 *
 * The flow, the ledger and the budget are SendsMemberMessage's; the mail is
 * App\Notifications\BowlConfirmNudge. Makes no upstream requests.
 */
class BowlNudgeCommand extends Command
{
    use SendsMemberMessage;

    protected $signature = 'pickem:bowl-nudge
                            {--dry : Print who would get it, and send nothing}
                            {--user= : Send to this one account only, by id or email}';

    protected $description = 'Mail unconfirmed Bowl Pick\'em players the day before their picks stop counting';

    public function handle(): int
    {
        if (! Bowl::isOpen()) {
            $this->warn('Bowl Pick\'em is not open. A send to everybody is refused until it is.');

            if (! $this->option('dry') && $this->option('user') === null) {
                $this->trackRun($this->message(), null, fn (): int => 0);

                return self::SUCCESS;
            }
        }

        return $this->deliver();
    }

    protected function message(): string
    {
        return MemberMessages::BOWL_NUDGE;
    }

    protected function batchName(): string
    {
        return 'Bowl confirmation nudge';
    }

    protected function audience(): Builder
    {
        return MemberMessages::bowlNudgeAudience();
    }

    protected function mailOnly(): bool
    {
        return true;
    }

    protected function mailRefusal(User $user): ?string
    {
        return MemberMessages::nudgeRefusal($user);
    }

    protected function outside(User $user): string
    {
        $seat = Bowl::seatOf($user);

        return match (true) {
            $seat === null => 'not in Bowl Pick\'em',
            $user->hasVerifiedEmail() => 'their email is already confirmed',
            ! $user->pickem_notify_opt_in => 'unsubscribed from pick\'em mail',
            ! Bowl::entryCounts($user, $seat) => 'their window has already closed',
            default => 'their window does not close by tomorrow',
        };
    }

    protected function detailHeading(): ?string
    {
        return 'Window closes';
    }

    protected function detail(User $user): string
    {
        $seat = Bowl::seatOf($user);

        return $seat === null ? '' : (string) Bowl::deadlineLabel($seat);
    }
}
