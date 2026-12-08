<?php

namespace App\Actions;

use App\Enums\ContestMode;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;

/**
 * One Bowl Pick'em pick: tap the team you think wins (bowl-pickem.md,
 * slice 4). Its own action with its own gates — MakePick is the weekly game's
 * and is left alone, because half of what it guards does not apply here and
 * the bowl adds a gate it never had:
 *
 *  - No handle. A bowl player arrives with a first name, a last name and an
 *    email; the handle claim is on no bowl path.
 *  - No verified-email wall. The CONFIRMATION RULE instead: an unconfirmed
 *    entry counts for Bowl::CONFIRMATION_DAYS after joining, and the one
 *    predicate, Bowl::entryCounts(), answers for the pick, the boards and
 *    the reminders alike.
 *  - No XP and no Tallboy credits this year, so no wallet write.
 *  - A TBD game cannot be picked: a playoff game sits on the slate before
 *    its bracket is decided, and accepts picks the moment both teams land.
 *
 * Privacy until kickoff is not this action's job: Pick::visibleTo() keeps
 * everybody else's pick hidden until the game locks, as it does every week.
 */
class MakeBowlPick
{
    /**
     * @throws AuthenticationException nobody is signed in
     * @throws NotGroupMember not seated in the bowl house group
     * @throws BowlEntryUnconfirmed the entry stopped counting under the confirmation rule
     * @throws PickLocked the game has kicked off
     * @throws InvalidArgumentException a structural refusal no screen should offer
     */
    public function handle(?User $user, SlateGame $slateGame, int $teamId): Pick
    {
        if ($user === null) {
            throw new AuthenticationException;
        }

        $slateGame->loadMissing(['slate.contest', 'game']);
        $slate = $slateGame->slate;

        if ($slate->contest->mode !== ContestMode::Bowl) {
            throw new InvalidArgumentException("Slate {$slate->id} is not the bowl slate; weekly picks go through MakePick.");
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

        if (! $slate->isPublished()) {
            throw new InvalidArgumentException("Slate {$slate->id} is not published; there is nothing to pick yet.");
        }

        $game = $slateGame->game;

        if ($game->home_team_id === null || $game->away_team_id === null) {
            throw new InvalidArgumentException("Game {$game->id} is still waiting on a team; it cannot be picked yet.");
        }

        if ($game->hasKickedOff()) {
            throw new PickLocked;
        }

        if (! in_array($teamId, [$game->home_team_id, $game->away_team_id], true)) {
            throw new InvalidArgumentException("Team {$teamId} is not in game {$game->id}.");
        }

        $pick = Pick::query()->updateOrCreate(
            ['slate_game_id' => $slateGame->id, 'user_id' => $user->id],
            ['picked_team_id' => $teamId],
        );

        SlateEntry::query()->firstOrCreate(['slate_id' => $slate->id, 'user_id' => $user->id]);

        return $pick;
    }
}
