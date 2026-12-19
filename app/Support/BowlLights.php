<?php

namespace App\Support;

use App\Models\Pick;
use App\Models\SlateGame;
use Illuminate\Support\Collection;

/**
 * THE STRING OF LIGHTS: the reader's bowl slate as one bulb per game, in
 * kickoff order (bowl-season-refresh.md). x-bowl-lights draws it; this says
 * what each bulb means, and it is the only place that does.
 *
 *   open     not picked, and it can still be (or its teams are not set yet)
 *   picked   picked and not decided: waiting, live, or final and ungraded
 *   won      graded a win
 *   lost     graded a loss
 *   missed   kicked off without a pick
 *
 * A MISSING RESULT IS NEVER A LOSS. Only the stored grade decides a bulb. A
 * final that nobody has graded yet, and a push, stay lit the way they were:
 * the score alone is not read here, and neither is a guess made from it.
 *
 * `live` is beside the state and not one of them: a game being played has no
 * grade yet, so its bulb keeps what it says about the pick and flashes. The
 * feed has to say so, as it does for the "1 game on right now" that Home
 * prints next to the string. A kickoff time that has passed is not enough.
 */
final class BowlLights
{
    public const OPEN = 'open';

    public const PICKED = 'picked';

    public const WON = 'won';

    public const LOST = 'lost';

    public const MISSED = 'missed';

    /**
     * @param  Collection<int, SlateGame>  $slateGames  with `game` loaded
     * @param  Collection<int, Pick>  $picks  the reader's own, keyed by slate game id
     * @return list<array{id: int, state: string, tbd: bool, live: bool}> tbd: a team is not known yet, and the bulb is smaller
     */
    public static function for(Collection $slateGames, Collection $picks): array
    {
        return $slateGames
            // A game with no kickoff has no place in the order, so it is last.
            ->sortBy(fn (SlateGame $slateGame) => [
                $slateGame->game->kickoff_at === null ? 1 : 0,
                $slateGame->game->kickoff_at?->getTimestamp() ?? 0,
                $slateGame->position,
            ])
            ->map(fn (SlateGame $slateGame) => [
                'id' => $slateGame->id,
                'state' => self::state($slateGame, $picks->get($slateGame->id)),
                'tbd' => $slateGame->game->home_team_id === null || $slateGame->game->away_team_id === null,
                'live' => $slateGame->game->isInProgress(),
            ])
            ->values()
            ->all();
    }

    private static function state(SlateGame $slateGame, ?Pick $pick): string
    {
        if ($pick === null) {
            return $slateGame->game->hasKickedOff() ? self::MISSED : self::OPEN;
        }

        return match ($pick->result) {
            Pick::WIN => self::WON,
            Pick::LOSS => self::LOST,
            default => self::PICKED,
        };
    }
}
