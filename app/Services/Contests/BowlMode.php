<?php

namespace App\Services\Contests;

use App\Models\Game;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use InvalidArgumentException;
use LogicException;

/**
 * Bowl Pick'em: every bowl and every playoff game on ONE house slate, and the
 * pick is the WINNER — the one mode that is not against the spread
 * (docs/plans/bowl-pickem.md, decided 2026-12-08). The book's line still
 * rides each game, as information and as the upset test, never
 * as a grading line: it moves until kickoff and the test reads its CLOSE
 * (decided 2026-12-11).
 *
 * Six stored tiers, decided once by `pickem:bowl-slate` where a person can
 * read them, never re-parsed from `games.note` while grading: the four
 * playoff rounds, the Main Card (a bowl with a CFP-ranked team) and the
 * Undercard (every other bowl). Those two names are ours: a card shows its
 * tier as a gold, a silver or no banner, and the stored six are what pays.
 *
 * Nothing about a weekly slate applies. There is no Saturday (the slate's
 * `saturday` is NULL, never a made-up date), no fixed size (games are added
 * as matchups are decided, over six weeks), no designated tiebreaker (it is
 * always the title game's total: GuessTitleTotal, BowlBoard), no wager and no
 * Bear.
 */
class BowlMode extends ModeEngine
{
    /**
     * What a won pick pays, by stored tier: national championship,
     * semifinal, quarterfinal, first round, Main Card, Undercard. 186 points
     * across the postseason before any upset bonus, a little over half of it
     * in the playoff on purpose — only seven games are played after Jan 2,
     * and if they were cheap the contest would be decided three weeks before
     * it ends.
     *
     * EVERY STEP UP PAYS MORE, and an upset never lifts a bowl to the step
     * above. The first round and the Main Card both paid 5 until 2026-12-13,
     * five days before the first kickoff: nobody should see their team's
     * playoff game worth the same as the bowl of a rival who missed it
     * (founder).
     *
     * @var array<int, int>
     */
    public const TIER_POINTS = [1 => 20, 2 => 12, 3 => 8, 4 => 6, 5 => 4, 6 => 2];

    /** The national title game: one of it, and the tiebreaker is about it. */
    public const TITLE_TIER = 1;

    /** The playoff tiers, top round first. */
    public const PLAYOFF_TIERS = [1, 2, 3, 4];

    public const MAIN_CARD_TIER = 5;

    public const UNDERCARD_TIER = 6;

    /**
     * Paid on top of a win by a BIG underdog, in any bowl outside the
     * playoff: 2 becomes 3, and a ranked bowl's 4 becomes 5, still under a
     * first-round game. A playoff upset is already priced by its round.
     *
     * It was 2, for every Undercard underdog, until 2026-12-13, before the
     * first kickoff (founder). An unranked upset then paid the same as a
     * ranked bowl, and most of those games are lined under a touchdown, so
     * taking the underdog was close to free.
     */
    public const UPSET_BONUS = 1;

    /**
     * How big an underdog: the book's closing line, in points. On the line
     * itself counts.
     */
    public const UPSET_LINE = 6.5;

    /** The tiers an upset pays extra in: every bowl outside the playoff. */
    public const UPSET_TIERS = [self::MAIN_CARD_TIER, self::UNDERCARD_TIER];

    /**
     * A bowl slate has no fixed size — it grows as matchups are decided —
     * so there is no honest number to give. Asking is a caller treating the
     * bowl contest as a weekly one, which is the bug; it announces itself
     * rather than answering with a size nobody chose.
     */
    public function slateSize(): int
    {
        throw new LogicException('A bowl slate has no fixed size; nothing weekly may ask it for one.');
    }

    /**
     * Null in the ModeEngine sense would mean "untiered", which a bowl slate
     * is not; its tiers have no fixed COUNTS, so the spec cannot be stated
     * as one. BowlMode replaces the cadence checks that read it.
     */
    public function tierSpec(): ?array
    {
        return null;
    }

    /**
     * Match is deliberately non-exhaustive (the TieredMode posture): a bowl
     * slate game outside tiers 1–6 cannot survive publish validation or the
     * builder, so an UnhandledMatchError is corrupt data announcing itself.
     */
    public function pointsFor(SlateGame $slateGame): int
    {
        return match ($slateGame->tier) {
            1, 2, 3, 4, 5, 6 => self::TIER_POINTS[$slateGame->tier],
        };
    }

    /**
     * A win pays its tier, plus the bonus for a big upset. A loss pays
     * nothing — there is no wager to lose. There is no push in this mode:
     * a tie is not graded at all (see resultFor()).
     */
    public function pointsForPick(SlateGame $slateGame, Pick $pick, string $result): int
    {
        if ($result !== Pick::WIN) {
            return 0;
        }

        return $this->pointsFor($slateGame) + $this->upsetBonus($slateGame, $pick);
    }

    /**
     * What an upset would add in this game, on the line it holds now, or null
     * when it would add nothing. The card's chip and the grade both ask this,
     * so a card can never promise a bonus the grade does not know about.
     *
     * Read off `market_spread`, the book's number the card prints, never
     * `spread`, which is shaded for the weekly modes and would turn a 7 into
     * a 6.5. A pick'em, or no line at all, has no underdog: null, never a
     * guess.
     */
    public function bonusOn(SlateGame $slateGame): ?int
    {
        $bigUnderdog = in_array($slateGame->tier, self::UPSET_TIERS, true)
            && $slateGame->favorite_team_id !== null
            && $slateGame->market_spread !== null
            && abs((float) $slateGame->market_spread) >= self::UPSET_LINE;

        return $bigUnderdog ? self::UPSET_BONUS : null;
    }

    /**
     * Every condition required: a game an upset pays extra in (bonusOn), a
     * COMPLETED one (live grading pays the plain tier and a later regrade
     * adds the bump — the recompute is idempotent), a CLOSED line (the line
     * moves until kickoff, so the row is only the upset test once
     * CloseBowlLine has stamped it — a bonus paid against a line still open
     * could be taken back), and a winner who is not the favorite on it.
     * Called only on a win, so "the picked team won" is already true; it is
     * re-read off the score here so the bonus can never be paid on a result
     * computed from a different one.
     *
     * Reads `$slateGame->game`, which PickGrader pins to the live row before
     * grading.
     */
    public function upsetBonus(SlateGame $slateGame, Pick $pick): int
    {
        $game = $slateGame->game;
        $bonus = $this->bonusOn($slateGame);

        if ($bonus === null
            || ! $game->completed
            || $slateGame->line_closed_at === null
            || $pick->picked_team_id === $slateGame->favorite_team_id) {
            return 0;
        }

        return $this->winnerOf($game) === $pick->picked_team_id ? $bonus : 0;
    }

    /**
     * Straight up: did the picked team win (or, live, is it leading)?
     *
     * NULL while the score is level — a tie in a live game is not a loss
     * and not a push, so the pick stays ungraded until somebody leads, and a
     * pick that was winning and is now level goes back to ungraded. College
     * football has no tied finals; a completed game reading level is corrupt
     * data, and it too is left ungraded rather than called.
     *
     * Every other guard throws, as SpreadGrader's do: grading a game that has
     * not kicked off, a game missing a team, or a pick for a team that is not
     * in it is corrupt state, and a wrong grade that looks right is the most
     * expensive bug this contest can ship.
     */
    public function resultFor(SlateGame $slateGame, Game $game, int $pickedTeamId): ?string
    {
        if (! $game->hasKickedOff()) {
            throw new InvalidArgumentException("Game {$game->id} has not kicked off; there is nothing to grade.");
        }

        if ($game->home_team_id === null || $game->away_team_id === null) {
            throw new InvalidArgumentException("Game {$game->id} is missing a team; nobody can have picked it.");
        }

        if (! in_array($pickedTeamId, [$game->home_team_id, $game->away_team_id], true)) {
            throw new InvalidArgumentException("Picked team {$pickedTeamId} is not in game {$game->id}.");
        }

        $winner = $this->winnerOf($game);

        if ($winner === null) {
            return null;
        }

        return $winner === $pickedTeamId ? Pick::WIN : Pick::LOSS;
    }

    /** The team ahead on the current score, or null while it is level. */
    private function winnerOf(Game $game): ?int
    {
        return match ($game->home_score <=> $game->away_score) {
            1 => $game->home_team_id,
            -1 => $game->away_team_id,
            0 => null,
        };
    }

    /** No Tallboy: a bowl pick carries no wager this year. */
    public function supportsTallboy(): bool
    {
        return false;
    }

    /** The bowl slate has no fixed size, so it has no perfect week either. */
    public function perfectWeek(): int
    {
        throw new LogicException('A bowl slate has no fixed size, so it has no perfect week.');
    }

    public function tallboyRule(): string
    {
        return 'No Tallboy — Bowl Pick\'em is straight up, with nothing to wager.';
    }

    /**
     * The bowl slate's invariants, in place of the weekly ones (size, a line
     * on every game, the Saturday window, one Saturday, a tiebreaker, the
     * tier spec — none of which a bowl slate has):
     *
     *  - The slate has no Saturday. A bowl slate carrying one would be read
     *    by every weekly reader as a Saturday card.
     *  - Every game is in the slate's week, the postseason week. The builder
     *    only reads postseason games; this refuses a regular-season game that
     *    reached the slate any other way.
     *  - Every game carries a tier 1–6.
     *  - Nothing has kicked off — the same question the pick lock asks.
     *
     * Allowed, on purpose: a TBD team (a playoff game waiting on a bracket
     * still belongs on the slate; MakeBowlPick refuses a pick until both teams
     * land) and a missing line (a game with no line shows no line and pays no
     * upset bonus).
     *
     * @return list<string>
     */
    protected function validateCadence(Slate $slate): array
    {
        $problems = [];

        if ($slate->saturday !== null) {
            $problems[] = 'picks.publish.bowl_saturday';
        }

        foreach ($slate->games as $slateGame) {
            $problems = [...$problems, ...$this->problemsWithGame($slate, $slateGame)];
        }

        return $problems;
    }

    /**
     * One game's fitness for the bowl slate — the per-game half of
     * validateCadence(), shared with the builder, which adds games to a slate
     * that is already published and so cannot re-validate the whole slate
     * (its earliest games will have kicked off by then).
     *
     * @return list<string>
     */
    public function problemsWithGame(Slate $slate, SlateGame $slateGame): array
    {
        $problems = [];

        if ($slateGame->game->week_id === null || $slateGame->game->week_id !== $slate->week_id) {
            $problems[] = 'picks.publish.not_postseason';
        }

        if ($slateGame->tier === null || ! array_key_exists($slateGame->tier, self::TIER_POINTS)) {
            $problems[] = 'picks.publish.tiers';
        }

        if ($slateGame->game->hasKickedOff()) {
            $problems[] = 'picks.publish.started';
        }

        return $problems;
    }
}
