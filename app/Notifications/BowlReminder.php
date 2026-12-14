<?php

namespace App\Notifications;

use App\Enums\SignInDestination;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\BowlReminders;
use App\Support\MemberMessages;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * "Your Friday picks are due": one game day's reminder, sent by
 * pickem:bowl-remind to somebody seated in the bowl house who has not picked
 * every game of that day (bowl-pickem.md, slice 8).
 *
 * `$owed` is counted by the job as it sends, never when the send was planned,
 * so the number is the one the reader finds on the screen.
 *
 * The mail says the weekday and the inbox says the date: a mail is read that
 * day, an inbox row whenever. It names no prize and no group, so it has
 * nothing to say about which contest pays.
 */
class BowlReminder extends MemberMessageNotification
{
    public const BUTTON = 'Make your picks';

    /**
     * @param  string  $day  the game day, Y-m-d in Eastern time
     * @param  Collection<int, SlateGame>  $owed  the games still to pick, in kickoff order
     */
    public function __construct(bool $mail, public readonly string $day, public readonly Collection $owed)
    {
        parent::__construct($mail);
    }

    protected function kind(): string
    {
        return MemberMessages::BOWL_REMINDER;
    }

    protected function family(): string
    {
        return 'notify.bowl_reminder';
    }

    protected function replacements(): array
    {
        $day = CarbonImmutable::parse($this->day, config('cfb.timezone'));
        $count = $this->owed->count();

        return [
            'games' => $count.' '.Str::plural('game', $count),
            'day' => $day->format('l'),
            'date' => $day->format('D, M j'),
            'when' => BowlReminders::clock($this->owed->first()->game->kickoff_at),
        ];
    }

    protected function blocks(User $notifiable): array
    {
        return [
            ...$this->line('notify.bowl_reminder.body', $notifiable, $this->replacements()),
            ...$this->button($notifiable, self::BUTTON, SignInDestination::Bowl, null, route('bowl')),
        ];
    }

    protected function landing(User $notifiable): ?string
    {
        return route('bowl');
    }
}
