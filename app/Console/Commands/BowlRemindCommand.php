<?php

namespace App\Console\Commands;

use App\Console\Concerns\SendsMemberMessage;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlReminders;
use App\Support\MemberMessages;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * "Your Friday picks are due" (docs/plans/bowl-pickem.md, slice 8): one
 * reminder per person per GAME DAY, to everybody in the bowl house whose
 * entry counts and who still owes a pick on that day.
 *
 *   (none)  today's games. This is the scheduled run, 8:00am ET.
 *   --day   another game day, YYYY-MM-DD, so Friday's reminder can go out on
 *           Thursday evening. The morning run then finds each reader on the
 *           ledger under that day and sends them nothing.
 *   --dry   who would get it, on which channel and how many games each owes.
 *   --user  one account only. It narrows the audience and never widens it, so
 *           the account has to owe a pick on that day.
 *
 * THE MAIL STOPS AFTER THREE IN A ROW with no new pick (the founder's call,
 * 2026-12-13; BowlReminders::mailStopped). The inbox row and the push carry
 * on, and one new pick starts the mail again.
 *
 * A SEND TO EVERYBODY IS FOR TODAY OR TOMORROW ONLY. A mistyped --day would
 * mail the whole contest about games two weeks off and use up that day's
 * reminder. --dry and --user take any day.
 *
 * Nothing to do is a completed run with a zero on it, so the schedule panel
 * can tell a day with no games from a dead worker.
 *
 * The flow, the ledger and the budget are SendsMemberMessage's; the message
 * is App\Notifications\BowlReminder. Makes no upstream requests.
 */
class BowlRemindCommand extends Command
{
    use SendsMemberMessage;

    protected $signature = 'pickem:bowl-remind
                            {--dry : Print who would get what on which channel, and send nothing}
                            {--user= : Send to this one account only, by id or email}
                            {--day= : The game day to remind about, YYYY-MM-DD in Eastern time (today when left out)}';

    protected $description = 'Remind everybody in Bowl Pick\'em who still owes a pick on one game day';

    private string $day;

    /** @var Collection<int, Collection<int, SlateGame>> user id => the games they owe */
    private Collection $owed;

    /** @var list<int> the readers whose mail has stopped until they pick again */
    private array $stopped = [];

    public function handle(): int
    {
        $named = $this->option('day');
        $day = $named === null ? BowlReminders::today() : $this->date((string) $named);

        if ($day === null) {
            $this->error('--day takes a real date as YYYY-MM-DD, not '.$this->typed((string) $named).'. Nothing sent.');

            return self::FAILURE;
        }

        $this->day = $day;
        $everybody = ! $this->option('dry') && $this->option('user') === null;

        if ($everybody && ! Bowl::isOpen()) {
            return $this->nothing('Bowl Pick\'em is not open. Nothing sent.', $named !== null);
        }

        if ($everybody && $day > CarbonImmutable::now(config('cfb.timezone'))->addDay()->toDateString()) {
            $this->error("{$this->dayLabel($day)} is more than a day away. Nothing sent. --dry and --user take any day.");

            return self::FAILURE;
        }

        if (! Bowl::isOpen()) {
            $this->warn('Bowl Pick\'em is not open. A send to everybody is refused until it is.');
        }

        $games = BowlReminders::openOn($day);

        if ($games->isEmpty()) {
            return $this->nothing("No slate game is still to be picked on {$this->dayLabel($day)}. Nothing sent.", $named !== null);
        }

        $this->line(sprintf(
            '%s: %d game(s) open, first kickoff %s.',
            $this->dayLabel($day),
            $games->count(),
            BowlReminders::clock($games->first()->game->kickoff_at),
        ));

        $this->owed = BowlReminders::owedOn($day);
        $this->stopped = BowlReminders::mailStopped($this->owed->keys()->all());

        return $this->deliver();
    }

    protected function message(): string
    {
        return MemberMessages::BOWL_REMINDER;
    }

    protected function ledgerName(): string
    {
        return MemberMessages::reminderKey($this->day);
    }

    protected function batchName(): string
    {
        return "Bowl reminder {$this->day}";
    }

    protected function audience(): Builder
    {
        return User::query()->whereKey($this->owed->keys());
    }

    /** The usual reasons, and then this one: three in a row went unanswered. */
    protected function mailRefusal(User $user): ?string
    {
        return MemberMessages::mailRefusal($user)
            ?? (in_array($user->getKey(), $this->stopped, true)
                ? BowlReminders::MAIL_STOPS_AFTER.' reminders in a row and no new pick'
                : null);
    }

    protected function outside(User $user): string
    {
        $seat = Bowl::seatOf($user);

        return match (true) {
            $seat === null => 'not in Bowl Pick\'em',
            ! Bowl::entryCounts($user, $seat) => 'their email was never confirmed and the window has closed',
            default => 'every game that day is already picked',
        };
    }

    protected function detailHeading(): ?string
    {
        return 'Owes';
    }

    protected function detail(User $user): string
    {
        return (string) $this->owed->get($user->getKey())->count();
    }

    /**
     * A run with nothing to send. For the schedule that is an ordinary day,
     * written down as one; for somebody who asked for a day by name it is a
     * mistake they need to see.
     */
    private function nothing(string $why, bool $asked): int
    {
        if ($asked) {
            $this->error($why);

            return self::FAILURE;
        }

        $this->info($why);

        if (! $this->option('dry') && $this->option('user') === null) {
            $this->trackRun($this->message(), null, fn (): int => 0);
        }

        return self::SUCCESS;
    }

    /** The date as given, or null when it is not a real one. */
    private function date(string $typed): ?string
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $typed, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $typed : null;
    }

    /** "Fri, Dec 18", for the console. */
    private function dayLabel(string $day): string
    {
        return CarbonImmutable::parse($day, config('cfb.timezone'))->format('D, M j');
    }
}
