<?php

namespace App\Actions;

use App\Jobs\GradeGamePicks;
use App\Models\SlateGame;
use App\Services\Contests\BowlLine;
use App\Services\Espn\Sync\SyncOdds;

/**
 * Settle one bowl slate game's line at its CLOSE (docs/plans/bowl-pickem.md,
 * "The line moves until kickoff").
 *
 * The line on a bowl card moves with the book until kickoff, and the
 * Undercard's upset bonus is paid against where it CLOSED — not against
 * whatever we happened to have synced last, which on a weekday bowl is the
 * 04:10 pass, hours before the market stopped moving. So once a game is
 * final this asks ESPN for its own closing line, writes it onto the row,
 * stamps `line_closed_at`, and regrades the game's picks. BowlMode pays no
 * upset bonus until that stamp is there.
 *
 * It waits for the FINAL on purpose. Nothing reads the closing favorite
 * before then (a live grade pays the plain tier), and ESPN's close block is
 * verified on finished games only — asking from kickoff would poll a
 * resource that may not be filled in yet, every sweep, for a whole game.
 *
 * Three ways a line closes, and one way it waits:
 *
 *  - CLOSED     ESPN's close block answered. That is the line.
 *  - LAST_SEEN  ESPN still has no close GIVE_UP_AFTER_HOURS past kickoff.
 *               The last line we saw before kickoff stands — a fresher
 *               `current` row if there is one, else what the row holds.
 *  - NO_LINE    The same give-up, and no line was ever seen. The row closes
 *               empty: no line on the card, no bonus. Never a guess.
 *  - WAITING    No close yet and the clock has not run out. Nothing is
 *               written; the next sweep asks again.
 *
 * One ESPN request per call (two on a `$ref` stub), none once a row is
 * closed.
 */
class CloseBowlLine
{
    /**
     * Hours past kickoff after which ESPN's silence is taken as its answer.
     * The Game model's own grace for "this cannot still be live" — a game
     * that old with no close block is not about to get one.
     */
    public const GIVE_UP_AFTER_HOURS = 6;

    public const CLOSED = 'closed';

    public const LAST_SEEN = 'last-seen';

    public const NO_LINE = 'no-line';

    public const WAITING = 'waiting';

    public const SKIPPED = 'skipped';

    public function __construct(private SyncOdds $odds) {}

    /**
     * `$slateGame` arrives with `game.odds` loaded.
     *
     * @return self::CLOSED|self::LAST_SEEN|self::NO_LINE|self::WAITING|self::SKIPPED
     */
    public function handle(SlateGame $slateGame): string
    {
        $game = $slateGame->game;

        if ($slateGame->line_closed_at !== null || ! $game->completed) {
            return self::SKIPPED;
        }

        $close = $this->odds->closingLine($game);

        if ($close !== null) {
            $line = BowlLine::values(abs($close['spread']), $close['favorite_team_id'], $close['provider'], now(), $game);
            $outcome = self::CLOSED;
        } elseif ($game->kickoff_at !== null && $game->kickoff_at->gt(now()->subHours(self::GIVE_UP_AFTER_HOURS))) {
            return self::WAITING;
        } else {
            // Null when the book never showed us a line: the row keeps what
            // it holds, which for a game never lined is nothing at all.
            $line = BowlLine::current($game) ?? [];
            $outcome = $line === [] && $slateGame->market_spread === null ? self::NO_LINE : self::LAST_SEEN;
        }

        $slateGame->fill([...$line, 'line_closed_at' => now()])->save();

        // The grade is a function of the line: with the close on the row, the
        // same recompute that runs on every score adds the bonus it withheld.
        // The job is unique per game, so this is dropped when a grade for the
        // game is already queued; pickem:settle regrades every final game on
        // an open slate each hour, and the bonus lands on that pass instead.
        GradeGamePicks::dispatch($game->id);

        return $outcome;
    }
}
