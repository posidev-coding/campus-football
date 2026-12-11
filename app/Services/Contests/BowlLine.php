<?php

namespace App\Services\Contests;

use App\Models\Game;
use App\Models\GameOdd;

/**
 * The line a BOWL slate game carries: the book's own number, moving until
 * kickoff and settled at the close (docs/plans/bowl-pickem.md, "The line
 * moves until kickoff").
 *
 * The weekly law lives in ContestLine and does not apply here. A bowl pick is
 * straight up, so there is no burden to grade against and a PICK'EM is a
 * real line: the book's number is zero, nobody is the favorite, and the
 * Undercard pays no upset bonus on that game. ContestLine::seedValues()
 * cannot say that — to a weekly slate a line with no favorite is no line.
 *
 * Both readers return the five columns a slate game row stores, so the
 * builder and the close write the same shape.
 */
class BowlLine
{
    /**
     * The book's line as we last saw it: the newest current-phase row that
     * carries a number and either names a favorite or is a pick'em. Null
     * when the book has nothing — callers keep what they have, they never
     * write a blank over it.
     *
     * Callers should have `odds` loaded on the game.
     *
     * @return array{spread: ?float, market_spread: float, favorite_team_id: ?int, odds_provider: ?string, odds_captured_at: mixed}|null
     */
    public static function current(Game $game): ?array
    {
        $odd = $game->odds
            ->filter(fn (GameOdd $odd) => $odd->phase === GameOdd::CURRENT
                && $odd->spread !== null
                && ($odd->favorite_team_id !== null || (float) $odd->spread === 0.0))
            ->sortByDesc('captured_at')
            ->first();

        if ($odd === null) {
            return null;
        }

        // The row's own favorite, never the sign: the one honest source of
        // who carries the number, the same as every weekly line.
        return self::values(abs((float) $odd->spread), $odd->favorite_team_id, $odd->provider, $odd->captured_at, $game);
    }

    /**
     * The five line columns for a book number of `$magnitude` points on
     * `$favoriteTeamId`. No favorite is a pick'em: the number is zero and
     * there is no burden to store beside it.
     *
     * `spread` is still written where there is a favorite — the half-pointed
     * burden every slate game row carries — but nothing in Bowl Pick'em
     * reads it.
     *
     * @return array{spread: ?float, market_spread: float, favorite_team_id: ?int, odds_provider: ?string, odds_captured_at: mixed}
     */
    public static function values(float $magnitude, ?int $favoriteTeamId, ?string $provider, mixed $capturedAt, Game $game): array
    {
        if ($favoriteTeamId === null || $magnitude === 0.0) {
            return [
                'spread' => null,
                'market_spread' => 0.0,
                'favorite_team_id' => null,
                'odds_provider' => $provider,
                'odds_captured_at' => $capturedAt,
            ];
        }

        return [
            'spread' => ContestLine::signed(ContestLine::defaultBurden($magnitude), $favoriteTeamId, $game),
            'market_spread' => ContestLine::signed($magnitude, $favoriteTeamId, $game),
            'favorite_team_id' => $favoriteTeamId,
            'odds_provider' => $provider,
            'odds_captured_at' => $capturedAt,
        ];
    }
}
