<?php

use App\Actions\PublishSlate;
use App\Enums\ContestMode;
use App\Events\GameScoreChanged;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\User;
use App\Services\Contests\BowlMode;
use App\Services\Contests\PickGrader;

/*
 * BOWL PICK'EM'S ENGINE (bowl-pickem.md, slice 4): straight up, six stored
 * tiers, an upset bonus on the Undercard, and a slate with no Saturday.
 *
 * Grading runs through the SAME loop as every weekly mode — PickGrader asks
 * the engine for the result — so the weekly modes' own suites (Classic,
 * Tiered, Woodshed, scoring, settlement) are the proof the seam changed
 * nothing for them. These tests are the bowl's half.
 */

/** A pick on one bowl slate game. */
function bowlPick(SlateGame $slateGame, bool $home = true, ?User $user = null): Pick
{
    $slateGame->loadMissing('game');

    return Pick::factory()->create([
        'slate_game_id' => $slateGame->id,
        'user_id' => ($user ?? User::factory()->create())->id,
        'picked_team_id' => $home ? $slateGame->game->home_team_id : $slateGame->game->away_team_id,
    ]);
}

/** Put a score on a slate game's game and regrade it the way the events do. */
function bowlScore(SlateGame $slateGame, int $home, int $away, bool $final = false): void
{
    $slateGame->game->update([
        'home_score' => $home,
        'away_score' => $away,
        'status' => $final ? 'post' : 'in',
        'completed' => $final,
    ]);

    app(PickGrader::class)->gradeSlateGame($slateGame->fresh(), $slateGame->game->fresh());
}

describe('the mode', function () {
    it('is a contest mode that is never offered to a group', function () {
        expect(ContestMode::Bowl->available())->toBeFalse()
            ->and(ContestMode::offered())->toBe([ContestMode::Classic, ContestMode::Tiered, ContestMode::Woodshed])
            ->and(ContestMode::Bowl->engine())->toBeInstanceOf(BowlMode::class);
    });

    it('has its own mark, colors and rule lines, none borrowed from a weekly mode', function () {
        $weekly = collect(ContestMode::offered());

        expect($weekly->map->icon())->not->toContain(ContestMode::Bowl->icon())
            ->and($weekly->map(fn (ContestMode $mode) => $mode->palette()['chip']))->not->toContain(ContestMode::Bowl->palette()['chip'])
            ->and(ContestMode::Bowl->palette())->toHaveKeys(['chip', 'icon', 'tile', 'body', 'onDark'])
            ->and(implode(' ', ContestMode::Bowl->ruleLines()))
            ->toContain('Pick the winner')->toContain('20')->toContain('12')->toContain('8')->toContain('an underdog of 6.5 points or more pays 1 extra');
    });

    it('carries no wager, no Lock and no Bear', function () {
        $engine = ContestMode::Bowl->engine();

        expect($engine->supportsTallboy())->toBeFalse()
            ->and($engine->supportsLock())->toBeFalse()
            ->and($engine->hasBear())->toBeFalse()
            ->and($engine->kickerPoints())->toBeNull();
    });

    it('refuses to invent a slate size rather than answering with one', function () {
        expect(fn () => ContestMode::Bowl->engine()->slateSize())->toThrow(LogicException::class);
    });
});

describe('publishing', function () {
    it('publishes a slate with no Saturday, a TBD team and a missing line', function () {
        $slate = bowlSlate([1, 6], lined: false);
        $slate->games()->orderBy('position')->first()->game->update(['away_team_id' => null]);

        expect($slate->status)->toBe(Slate::PUBLISHED)
            ->and($slate->saturday)->toBeNull()
            ->and($slate->exhibition)->toBeFalse()
            ->and(ContestMode::Bowl->engine()->validateForPublish($slate->fresh()))->toBe([]);
    });

    it('refuses a bowl slate carrying a Saturday', function () {
        $slate = bowlSlate([6]);
        $slate->update(['saturday' => '2026-12-19']);

        expect(ContestMode::Bowl->engine()->validateForPublish($slate->fresh()))->toBe(['picks.publish.bowl_saturday']);
    });

    it('refuses a game outside the postseason week, a game with no tier, and a game already kicked', function () {
        [$season, $regularWeek] = pickemSeasonWeek();
        $slate = bowlSlate([6, 6, 6]);
        [$regular, $untiered, $kicked] = $slate->games()->with('game')->orderBy('position')->get()->all();

        $regular->game->update(['week_id' => $regularWeek->id]);
        $untiered->update(['tier' => null]);
        $kicked->game->update(['status' => 'in']);

        expect(ContestMode::Bowl->engine()->validateForPublish($slate->fresh()))
            ->toEqualCanonicalizing(['picks.publish.not_postseason', 'picks.publish.tiers', 'picks.publish.started']);
    });

    it('refuses a tier outside the six', function () {
        $slate = bowlSlate([6]);
        $slate->games()->first()->update(['tier' => 7]);

        expect(ContestMode::Bowl->engine()->validateForPublish($slate->fresh()))->toBe(['picks.publish.tiers']);
    });

    it('publishes through the one publish door, which stamps no practice week on a slate with no Saturday', function () {
        [, $week] = bowlPostseason();
        [, $contest] = bowlHouse();
        $slate = Slate::factory()->bowl()->create(['contest_id' => $contest->id, 'week_id' => $week->id]);
        SlateGame::factory()->create(['slate_id' => $slate->id, 'game_id' => bowlGame()->id, 'tier' => 6, 'position' => 1]);

        expect(app(PublishSlate::class)->force($slate->fresh()))->toBe([])
            ->and($slate->fresh()->status)->toBe(Slate::PUBLISHED)
            ->and($slate->fresh()->bear_theme)->toBeNull();
    });
});

describe('grading', function () {
    it('pays every tier its own price for a winner', function (int $tier, int $points) {
        $slate = bowlSlate([$tier]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: true);

        bowlScore($slateGame, 31, 17, final: true);

        expect($pick->fresh()->result)->toBe(Pick::WIN)
            ->and($pick->fresh()->points)->toBe($points);
    })->with([
        'national championship' => [1, 20],
        'semifinal' => [2, 12],
        'quarterfinal' => [3, 8],
        'first round' => [4, 6],
        'main card' => [5, 4],
        'undercard, favorite won' => [6, 2],
    ]);

    it('pays more at every step up, and an upset never lifts a bowl to the step above', function () {
        $points = BowlMode::TIER_POINTS;

        foreach (range(2, 6) as $tier) {
            expect($points[$tier - 1])->toBeGreaterThan($points[$tier], "tier {$tier} pays as much as the one above it");
        }

        // 2, 3 with an upset, 4, 5 with an upset, and then the playoff at 6.
        foreach (BowlMode::UPSET_TIERS as $tier) {
            expect($points[$tier] + BowlMode::UPSET_BONUS)->toBeLessThan($points[$tier - 1]);
        }
    });

    it('pays nothing, and never less, for a wrong pick', function (int $tier) {
        $slate = bowlSlate([$tier]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 31, 17, final: true);

        expect($pick->fresh()->result)->toBe(Pick::LOSS)
            ->and($pick->fresh()->points)->toBe(0);
    })->with([1, 4, 6]);

    it('grades straight up — a favorite that wins without covering is still a win', function () {
        $slate = bowlSlate([5]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: true);

        // Home favored by 6.5 and wins by one: against the spread this is a
        // loss; straight up it is the win the player picked.
        bowlScore($slateGame, 21, 20, final: true);

        expect($pick->fresh()->result)->toBe(Pick::WIN)
            ->and($pick->fresh()->points)->toBe(4);
    });

    it('leaves a pick ungraded while a live game is level, and takes a grade back when it levels again', function () {
        $slate = bowlSlate([6]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: true);

        bowlScore($slateGame, 0, 0);
        expect($pick->fresh()->result)->toBeNull()->and($pick->fresh()->points)->toBeNull();

        bowlScore($slateGame, 7, 0);
        expect($pick->fresh()->result)->toBe(Pick::WIN)->and($pick->fresh()->points)->toBe(2);

        bowlScore($slateGame, 7, 7);
        expect($pick->fresh()->result)->toBeNull()->and($pick->fresh()->points)->toBeNull();
    });

    it('grades nothing before kickoff', function () {
        $slate = bowlSlate([6]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame);

        expect(app(PickGrader::class)->gradeSlateGame($slateGame, $slateGame->game))->toBe(0)
            ->and($pick->fresh()->result)->toBeNull();
    });

    it('grades a weekday bowl live off the score event', function () {
        $slate = bowlSlate([6]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: false);

        // Tuesday night, the way SyncGames announces a score change.
        expect($slateGame->game->kickoff_at->timezone('America/New_York')->isTuesday())->toBeTrue();
        $this->travelTo($slateGame->game->kickoff_at->addHour());
        $slateGame->game->update(['home_score' => 3, 'away_score' => 10, 'status' => 'in']);

        GameScoreChanged::dispatch($slateGame->game_id, 3, 10, 'in');

        expect($pick->fresh()->result)->toBe(Pick::WIN)
            ->and($pick->fresh()->points)->toBe(2);
    });
});

describe('the upset bonus', function () {
    /*
     * Every condition is required. The control pays 3; each case below breaks
     * exactly one and must pay the plain tier (or nothing).
     */
    it('pays the Undercard underdog 3 when the game is final and its line has closed', function () {
        $slate = bowlSlate([6]);
        $slateGame = bowlClosed($slate->games()->first());
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($pick->fresh()->points)->toBe(BowlMode::TIER_POINTS[6] + BowlMode::UPSET_BONUS)
            ->and($pick->fresh()->points)->toBe(3);
    });

    it('pays a ranked bowl\'s big underdog too, and still less than a first-round game', function () {
        $slateGame = bowlClosed(bowlSlate([5])->games()->first());
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($pick->fresh()->points)->toBe(5)->toBeLessThan(BowlMode::TIER_POINTS[4]);
    });

    it('pays no bonus in the playoff, where the round is already the price', function (int $tier) {
        $slateGame = bowlClosed(bowlSlate([$tier])->games()->first());
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($pick->fresh()->points)->toBe(BowlMode::TIER_POINTS[$tier]);
    })->with([1, 2, 3, 4]);

    /*
     * The BOOK's number decides, on the close: 6.5 is in, 6 is not. `spread`
     * is stored a half point lower on a whole number, so a 7 is a 7 here and
     * a 6 can never read as anything else.
     */
    it('pays only a big underdog, by the book\'s closing number', function (float $market, float $burden, int $points) {
        $slateGame = bowlClosed(bowlSlate([6])->games()->first(), ['spread' => $burden, 'market_spread' => $market]);
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($pick->fresh()->points)->toBe($points);
    })->with([
        'a coin flip' => [-1.5, -1.5, 2],
        'just under' => [-6.0, -5.5, 2],
        'right on it' => [-6.5, -6.5, 3],
        'a touchdown' => [-7.0, -6.5, 3],
        'the Gasparilla' => [-14.0, -13.5, 3],
    ]);

    it('pays no bonus until the game is complete, then adds it on the final regrade', function () {
        $slate = bowlSlate([6]);
        $slateGame = bowlClosed($slate->games()->first());
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24);
        expect($pick->fresh()->points)->toBe(2);

        bowlScore($slateGame, 14, 24, final: true);
        expect($pick->fresh()->points)->toBe(3);
    });

    /*
     * The line moves until kickoff, so the favorite on an unclosed row is
     * only where the book stood the last time we looked. Paying against it
     * would pay a bonus the close can take back.
     */
    it('pays no bonus against a line that has not closed, then adds it once it has', function () {
        $slate = bowlSlate([6]);
        $slateGame = $slate->games()->first();
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);
        expect($pick->fresh()->result)->toBe(Pick::WIN)
            ->and($pick->fresh()->points)->toBe(2);

        bowlClosed($slateGame);
        bowlScore($slateGame, 14, 24, final: true);
        expect($pick->fresh()->points)->toBe(3);
    });

    it('pays no bonus to a pick on the favorite', function () {
        $slate = bowlSlate([6]);
        $slateGame = bowlClosed($slate->games()->first());
        $pick = bowlPick($slateGame, home: true);

        bowlScore($slateGame, 24, 14, final: true);

        expect($pick->fresh()->points)->toBe(2);
    });

    it('pays no bonus where the line closed with nothing — skipped, never guessed', function () {
        $slate = bowlSlate([6], lined: false);
        $slateGame = bowlClosed($slate->games()->first());
        $pick = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($pick->fresh()->result)->toBe(Pick::WIN)
            ->and($pick->fresh()->points)->toBe(2);
    });

    it('pays no bonus on a game that closed a pick\'em: nobody was the underdog', function () {
        $slate = bowlSlate([6]);
        $slateGame = bowlClosed($slate->games()->first(), ['spread' => null, 'market_spread' => 0.0, 'favorite_team_id' => null]);
        $home = bowlPick($slateGame, home: true);
        $away = bowlPick($slateGame, home: false);

        bowlScore($slateGame, 14, 24, final: true);

        expect($away->fresh()->points)->toBe(2)
            ->and($home->fresh()->points)->toBe(0);
    });

    it('judges the underdog by the CLOSING favorite, not by the sign of the spread', function () {
        $slate = bowlSlate([6]);
        $slateGame = $slate->games()->first();

        // Away favored, stored as a positive home handicap (contests.md).
        $slateGame = bowlClosed($slateGame, ['spread' => 7.5, 'market_spread' => 7.5, 'favorite_team_id' => $slateGame->game->away_team_id]);
        $pick = bowlPick($slateGame, home: true);

        bowlScore($slateGame, 20, 17, final: true);

        expect($pick->fresh()->points)->toBe(3);
    });
});
