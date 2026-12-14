<?php

namespace App\Support;

use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Who the bowl pick'em still has something to tell (bowl-pickem.md, slice 8):
 * the members who owe picks on one GAME DAY, and the unconfirmed ones whose
 * window is about to close.
 *
 * Each question is asked TWICE, like PickReminders': the command asks it to
 * decide who to write to, and the job asks it again as it sends. A reminder
 * held back until the games have kicked off says something untrue, so the
 * second ask drops it.
 *
 * THE AUDIENCE ROOTS IN THE HOUSE'S MEMBERSHIPS, never in entries or picks:
 * somebody who joined and has picked nothing holds neither, and is exactly
 * who a reminder is for. Whether an entry counts is Bowl::entryCounts()'s
 * answer, here as everywhere else.
 *
 * A game day is an EASTERN calendar date, the same days the bowl screen files
 * its games under.
 */
final class BowlReminders
{
    /** Today's game day, whether or not anything is played on it. */
    public static function today(): string
    {
        return now()->setTimezone(config('cfb.timezone'))->toDateString();
    }

    /**
     * The slate's games on this day that can be picked right now: both teams
     * known, not kicked off. In kickoff order. Empty when there is no house
     * slate, or it is not published.
     *
     * @return Collection<int, SlateGame>
     */
    public static function openOn(string $day): Collection
    {
        $slate = Bowl::houseSlate();

        if ($slate === null || ! $slate->isPublished()) {
            return collect();
        }

        return $slate->games()->with('game')->get()
            ->filter(fn (SlateGame $slateGame): bool => $slateGame->game !== null
                && $slateGame->game->kickoff_at !== null
                && $slateGame->game->kickoff_at->copy()->setTimezone(config('cfb.timezone'))->toDateString() === $day
                && $slateGame->game->home_team_id !== null
                && $slateGame->game->away_team_id !== null
                && ! $slateGame->game->hasKickedOff())
            ->sortBy(fn (SlateGame $slateGame): int => $slateGame->game->kickoff_at->getTimestamp())
            ->values();
    }

    /**
     * Everybody whose entry counts and who has not picked every open game of
     * the day, with the games each still owes. `$only` narrows it to one
     * reader: the job's second ask.
     *
     * @return Collection<int, Collection<int, SlateGame>> user id => the games owed
     */
    public static function owedOn(string $day, ?User $only = null): Collection
    {
        $open = self::openOn($day);

        if ($open->isEmpty()) {
            return collect();
        }

        $seats = self::seats($only)->filter(fn (GroupMember $seat): bool => Bowl::entryCounts($seat->user, $seat));

        $picked = Pick::query()
            ->whereIn('slate_game_id', $open->modelKeys())
            ->whereIn('user_id', $seats->pluck('user_id'))
            ->get(['slate_game_id', 'user_id'])
            ->groupBy('user_id')
            ->map(fn (Collection $picks): array => $picks->pluck('slate_game_id')->all());

        return $seats
            ->mapWithKeys(fn (GroupMember $seat): array => [
                $seat->user_id => $open->whereNotIn('id', $picked->get($seat->user_id, []))->values(),
            ])
            ->filter(fn (Collection $owed): bool => $owed->isNotEmpty());
    }

    /**
     * The house seats whose confirmation window closes by the end of tomorrow
     * and has not closed yet: the day before, plus the last hours of
     * somebody the day-before run missed.
     *
     * @return Collection<int, GroupMember> user id => seat
     */
    public static function closing(?User $only = null): Collection
    {
        $until = CarbonImmutable::now(config('cfb.timezone'))->addDay()->endOfDay();

        return self::seats($only)
            ->filter(fn (GroupMember $seat): bool => ! $seat->user->hasVerifiedEmail()
                && Bowl::entryCounts($seat->user, $seat)
                && Bowl::confirmationDeadline($seat)->lessThanOrEqualTo($until))
            ->keyBy('user_id');
    }

    /** "11:00am ET": a kickoff on the league's own clock, labeled because it is not always the reader's. */
    public static function clock(CarbonInterface $at): string
    {
        return $at->copy()->setTimezone(config('cfb.timezone'))->format('g:ia').' ET';
    }

    /** @return Collection<int, GroupMember> */
    private static function seats(?User $only): Collection
    {
        $house = Bowl::house();

        return $house === null ? collect() : GroupMember::query()
            ->where('group_id', $house->id)
            ->when($only !== null, fn ($query) => $query->where('user_id', $only->id))
            ->with('user')
            ->get();
    }
}
