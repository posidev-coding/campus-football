<?php

namespace App\Actions;

use App\Enums\ContestMode;
use App\Enums\TiebreakerMetric;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\NoBowlEntry;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\GroupMember;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;

/**
 * Bowl Pick'em's tiebreaker: the total points both teams will score in the
 * title game (bowl-pickem.md). Its own action, as MakeBowlPick is beside
 * MakePick, because EnterTiebreaker asks for a handle and a confirmed email
 * and no bowl path does.
 *
 * Open from the moment both teams are known until that game kicks off, to
 * anybody whose entry counts. It never makes an entry: a pick does that.
 *
 * SAVING THE SAME NUMBER AGAIN KEEPS ITS PLACE IN LINE. The earliest guess
 * wins a tie nothing else settles, so `tiebreaker_at` moves only when the
 * number does.
 */
class GuessTitleTotal
{
    public const MIN = 1;

    /**
     * @throws AuthenticationException nobody is signed in
     * @throws NotGroupMember not seated in the bowl house group
     * @throws BowlEntryUnconfirmed the entry stopped counting under the confirmation rule
     * @throws PickLocked the title game has kicked off
     * @throws NoBowlEntry they have picked no game
     * @throws InvalidArgumentException a number out of range, or a title game with no teams yet
     */
    public function handle(?User $user, Slate $slate, int $total): SlateEntry
    {
        if ($user === null) {
            throw new AuthenticationException;
        }

        $slate->loadMissing('contest');

        if ($slate->contest->mode !== ContestMode::Bowl) {
            throw new InvalidArgumentException("Slate {$slate->id} is not the bowl slate; a weekly tiebreaker goes through EnterTiebreaker.");
        }

        $seat = GroupMember::query()
            ->where('group_id', $slate->contest->group_id)
            ->where('user_id', $user->id)
            ->first();

        if ($seat === null) {
            throw new NotGroupMember;
        }

        if (! Bowl::entryCounts($user, $seat)) {
            throw new BowlEntryUnconfirmed;
        }

        $title = Bowl::titleGame($slate);

        if ($title?->game->hasKickedOff()) {
            throw new PickLocked;
        }

        if (! Bowl::takesTitleGuess($slate)) {
            throw new InvalidArgumentException("Slate {$slate->id} has no title game to guess yet.");
        }

        if ($total < self::MIN || $total > self::max()) {
            throw new InvalidArgumentException("{$total} is not a plausible total for one game.");
        }

        $entry = SlateEntry::query()->where(['slate_id' => $slate->id, 'user_id' => $user->id])->first()
            ?? throw new NoBowlEntry;

        if ($entry->tiebreaker_total !== $total) {
            $entry->update(['tiebreaker_total' => $total, 'tiebreaker_at' => now()]);
        }

        return $entry;
    }

    public static function max(): int
    {
        return TiebreakerMetric::CombinedPoints->maxPrediction();
    }
}
