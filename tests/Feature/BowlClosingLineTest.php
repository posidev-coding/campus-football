<?php

use App\Actions\CloseBowlLine;
use App\Enums\ContestMode;
use App\Jobs\GradeGamePicks;
use App\Models\FeedRun;
use App\Models\Game;
use App\Models\GameOdd;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Models\User;
use App\Services\Espn\Sync\SyncOdds;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;

/*
 * THE CLOSING LINE (bowl-pickem.md, "The line moves until kickoff"; decided
 * 2026-12-11).
 *
 * A bowl line moves with the book until kickoff, and the Undercard's upset
 * bonus is paid against where it CLOSED. The scoreboard cannot say where
 * that was — its odds block is gone at kickoff — so once a game is final
 * pickem:bowl-close asks ESPN's per-game odds resource, writes the close
 * onto the slate game, stamps line_closed_at and regrades.
 *
 * The payloads below are the shape ESPN really returns for a finished game,
 * read off three of them on 2026-12-11: each side carries its own
 * open/close/current blocks with the number in pointSpread.american, the
 * top-level open/close/current blocks hold totals only, and the `favorite`
 * flags are not phase-specific.
 */

/**
 * One provider block from events/{id}/competitions/{id}/odds for a finished
 * game. `$homeClose` is the home side's closing number as ESPN prints it
 * ("-6.5", "+1.5", "EVEN"); null leaves the close blocks out entirely.
 */
function bowlEspnOdds(?string $homeClose, string $homeOpen = '-6.5', array $overrides = []): array
{
    $turn = fn (string $number) => match (true) {
        str_starts_with($number, '-') => '+'.substr($number, 1),
        str_starts_with($number, '+') => '-'.substr($number, 1),
        default => $number,
    };

    $side = fn (string $open, ?string $close) => [
        'open' => ['favorite' => str_starts_with($open, '-'), 'pointSpread' => ['american' => $open], 'moneyLine' => ['american' => '-110']],
        ...($close === null ? [] : ['close' => ['pointSpread' => ['alternateDisplayValue' => $close, 'american' => $close], 'moneyLine' => ['american' => '-110']]]),
        'current' => ['pointSpread' => ['american' => $close ?? $open], 'moneyLine' => ['american' => '-110']],
    ];

    return array_replace_recursive([
        'provider' => ['id' => '100', 'name' => 'DraftKings', 'priority' => 1],
        'details' => 'HOME '.$homeOpen,
        'overUnder' => 52.5,
        // Home-relative, and on a finished game it carries the close.
        'spread' => is_numeric($homeClose) ? (float) $homeClose : (float) $homeOpen,
        // Not phase-specific: these still describe the OPEN on a flipped game.
        'homeTeamOdds' => ['favorite' => str_starts_with($homeOpen, '-'), 'underdog' => ! str_starts_with($homeOpen, '-'), ...$side($homeOpen, $homeClose)],
        'awayTeamOdds' => ['favorite' => ! str_starts_with($homeOpen, '-'), 'underdog' => str_starts_with($homeOpen, '-'), ...$side($turn($homeOpen), $homeClose === null ? null : $turn($homeClose))],
        // Totals only. A parser that read the spread from here would find none.
        'open' => ['over' => ['american' => '-110'], 'under' => ['american' => '-110'], 'total' => ['american' => '51.5']],
        'close' => ['over' => ['american' => '-110'], 'under' => ['american' => '-110'], 'total' => ['american' => '52.5']],
        'current' => ['over' => ['american' => '-110'], 'under' => ['american' => '-110'], 'total' => ['american' => '52.5']],
    ], $overrides);
}

/** Answer ESPN's odds resource for one game with these provider blocks. */
function bowlEspnAnswers(Game $game, array ...$blocks): void
{
    Http::fake(["*events/{$game->id}/competitions/{$game->id}/odds*" => Http::response(['count' => count($blocks), 'items' => $blocks])]);
}

/**
 * One Undercard bowl game, final, with a pick on each side. The row carries
 * bowlSlate()'s line: the home team −6.5, seen Dec 8.
 *
 * @return array{0: SlateGame, 1: Pick, 2: Pick} the slate game, the home pick, the away pick
 */
function bowlFinal(int $home, int $away, bool $lined = true, int $hoursSinceKickoff = 4): array
{
    $slateGame = bowlSlate([6], $lined)->games()->with('game')->first();

    $picks = collect([true, false])->map(fn (bool $onHome) => Pick::factory()->create([
        'slate_game_id' => $slateGame->id,
        'user_id' => User::factory()->create()->id,
        'picked_team_id' => $onHome ? $slateGame->game->home_team_id : $slateGame->game->away_team_id,
    ]));

    test()->travelTo($slateGame->game->kickoff_at->addHours($hoursSinceKickoff));
    $slateGame->game->update(['home_score' => $home, 'away_score' => $away, 'status' => 'post', 'completed' => true]);

    // The grade the final itself fires, before any close has been read.
    GradeGamePicks::dispatchSync($slateGame->game_id);

    return [$slateGame->fresh()->load('game.odds'), ...$picks->all()];
}

beforeEach(function () {
    Http::preventStrayRequests();
});

describe('ESPN\'s closing line', function () {
    beforeEach(function () {
        $this->game = bowlSlate([6])->games()->with('game')->first()->game;
    });

    it('reads the home side\'s close, and the favorite off its sign', function () {
        bowlEspnAnswers($this->game, bowlEspnOdds('-6.5', homeOpen: '-21.5'));

        expect(app(SyncOdds::class)->closingLine($this->game))->toBe([
            'spread' => -6.5,
            'favorite_team_id' => $this->game->home_team_id,
            'provider' => 'DraftKings',
        ]);

        Http::assertSentCount(1);

        // Read and returned: the caller decides what a close settles.
        expect(GameOdd::query()->count())->toBe(0);
    });

    it('follows a favorite that flipped between the open and the close', function () {
        // MTSU opened −2.5 at home and closed a 1.5-point underdog (probed
        // 2026-12-11). The `favorite` flag still says home; the close does not.
        $odds = bowlEspnOdds('+1.5', homeOpen: '-2.5');

        expect($odds['homeTeamOdds']['favorite'])->toBeTrue();

        bowlEspnAnswers($this->game, $odds);

        expect(app(SyncOdds::class)->closingLine($this->game))->toMatchArray([
            'spread' => 1.5,
            'favorite_team_id' => $this->game->away_team_id,
        ]);
    });

    it('turns the away side\'s close when the home side carries none', function () {
        $odds = bowlEspnOdds('-3');
        unset($odds['homeTeamOdds']['close']);

        bowlEspnAnswers($this->game, $odds);

        expect(app(SyncOdds::class)->closingLine($this->game))->toMatchArray([
            'spread' => -3.0,
            'favorite_team_id' => $this->game->home_team_id,
        ]);
    });

    it('reads a closing pick\'em as a line with no favorite', function () {
        bowlEspnAnswers($this->game, bowlEspnOdds('EVEN'));

        expect(app(SyncOdds::class)->closingLine($this->game))->toMatchArray([
            'spread' => 0.0,
            'favorite_team_id' => null,
        ]);
    });

    it('is null without a close block — the current line is never taken for a close', function () {
        // Everything else about the line is present: details, the top-level
        // spread, both sides' open and current numbers, the totals' close.
        $odds = bowlEspnOdds(null);

        expect($odds['spread'])->toBe(-6.5)
            ->and($odds['homeTeamOdds']['current']['pointSpread']['american'])->toBe('-6.5')
            ->and($odds['close'])->not->toBeEmpty();

        bowlEspnAnswers($this->game, $odds);

        expect(app(SyncOdds::class)->closingLine($this->game))->toBeNull();
    });

    it('takes the first provider that carries a close', function () {
        bowlEspnAnswers(
            $this->game,
            bowlEspnOdds(null, overrides: ['provider' => ['id' => '58', 'name' => 'ESPN BET']]),
            bowlEspnOdds('-4.5'),
        );

        expect(app(SyncOdds::class)->closingLine($this->game))->toMatchArray(['spread' => -4.5, 'provider' => 'DraftKings']);
    });

    it('follows a $ref stub when the collection is not expanded', function () {
        Http::fake([
            "*events/{$this->game->id}/competitions/{$this->game->id}/odds/100*" => Http::response(bowlEspnOdds('-7')),
            "*events/{$this->game->id}/competitions/{$this->game->id}/odds*" => Http::response(['count' => 1, 'items' => [
                ['$ref' => "http://sports.core.api.espn.com/v2/sports/football/leagues/college-football/events/{$this->game->id}/competitions/{$this->game->id}/odds/100"],
            ]]),
        ]);

        expect(app(SyncOdds::class)->closingLine($this->game))->toMatchArray(['spread' => -7.0]);

        Http::assertSentCount(2);
    });

    it('is null when ESPN has nothing for the game', function () {
        bowlEspnAnswers($this->game);

        expect(app(SyncOdds::class)->closingLine($this->game))->toBeNull();
    });
});

describe('closing a line', function () {
    it('writes ESPN\'s close onto the row, stamps it, and states the book\'s number', function () {
        [$slateGame] = bowlFinal(14, 24);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds('-7'));

        expect(app(CloseBowlLine::class)->handle($slateGame))->toBe(CloseBowlLine::CLOSED);

        $closed = $slateGame->fresh();

        expect($closed->market_spread)->toBe(-7.0)
            // The burden beside it, never read by a bowl surface.
            ->and($closed->spread)->toBe(-6.5)
            ->and($closed->favorite_team_id)->toBe($slateGame->game->home_team_id)
            ->and($closed->odds_provider)->toBe('DraftKings')
            ->and($closed->odds_captured_at->equalTo(now()))->toBeTrue()
            ->and($closed->line_closed_at->equalTo(now()))->toBeTrue();

        Http::assertSentCount(1);
    });

    it('pays the upset bonus only once the line has closed', function () {
        // The road underdog wins. The final's own grade pays the plain 2.
        [$slateGame, $onHome, $onAway] = bowlFinal(14, 24);

        expect($onAway->fresh()->points)->toBe(2)
            ->and($onHome->fresh()->points)->toBe(0);

        // The close agrees the home team was well favored: the bonus lands.
        bowlEspnAnswers($slateGame->game, bowlEspnOdds('-7'));
        app(CloseBowlLine::class)->handle($slateGame);

        expect($onAway->fresh()->points)->toBe(3)
            ->and($onHome->fresh()->points)->toBe(0);
    });

    /*
     * The whole reason for the close. The card read "home −6.5" the last
     * time we looked; by kickoff the book had the road team favored.
     */
    it('grades against the closing favorite when it flipped after we last looked', function (int $home, int $away, int $homePoints, int $awayPoints) {
        [$slateGame, $onHome, $onAway] = bowlFinal($home, $away);

        bowlEspnAnswers($slateGame->game, bowlEspnOdds('+7.5'));
        app(CloseBowlLine::class)->handle($slateGame);

        expect($slateGame->fresh()->favorite_team_id)->toBe($slateGame->game->away_team_id)
            ->and($slateGame->fresh()->market_spread)->toBe(7.5)
            ->and($onHome->fresh()->points)->toBe($homePoints)
            ->and($onAway->fresh()->points)->toBe($awayPoints);
    })->with([
        'the home team wins: it closed the underdog, so it is the upset' => [24, 14, 3, 0],
        'the road team wins: it closed the favorite, so no upset' => [14, 24, 0, 2],
    ]);

    it('closes a pick\'em with no favorite and pays nobody an upset', function () {
        [$slateGame, , $onAway] = bowlFinal(14, 24);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds('EVEN'));

        expect(app(CloseBowlLine::class)->handle($slateGame))->toBe(CloseBowlLine::CLOSED);

        expect($slateGame->fresh()->market_spread)->toBe(0.0)
            ->and($slateGame->fresh()->favorite_team_id)->toBeNull()
            ->and($slateGame->fresh()->spread)->toBeNull()
            ->and($slateGame->fresh()->line_closed_at)->not->toBeNull()
            ->and($onAway->fresh()->points)->toBe(2);
    });

    it('waits when ESPN has no close yet: nothing written, no bonus paid', function () {
        [$slateGame, , $onAway] = bowlFinal(14, 24, hoursSinceKickoff: CloseBowlLine::GIVE_UP_AFTER_HOURS - 1);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds(null));
        $before = (string) $slateGame->fresh()->updated_at;

        expect(app(CloseBowlLine::class)->handle($slateGame))->toBe(CloseBowlLine::WAITING);

        expect($slateGame->fresh()->line_closed_at)->toBeNull()
            ->and((string) $slateGame->fresh()->updated_at)->toBe($before)
            // The last line seen is NOT quietly promoted to a close.
            ->and($onAway->fresh()->points)->toBe(2);
    });

    it('gives up on ESPN after the clock and lets the last line we saw before kickoff stand', function () {
        [$slateGame, , $onAway] = bowlFinal(14, 24, hoursSinceKickoff: CloseBowlLine::GIVE_UP_AFTER_HOURS + 1);

        // Fresher than the row: the book moved after the morning top-up.
        pickemOdd($slateGame->game, [
            'spread' => -8.0, 'favorite_team_id' => $slateGame->game->home_team_id,
            'captured_at' => $slateGame->game->kickoff_at->subHour(),
        ]);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds(null));

        expect(app(CloseBowlLine::class)->handle($slateGame->fresh()->load('game.odds')))->toBe(CloseBowlLine::LAST_SEEN);

        expect($slateGame->fresh()->market_spread)->toBe(-8.0)
            ->and($slateGame->fresh()->odds_captured_at->equalTo($slateGame->game->kickoff_at->subHour()))->toBeTrue()
            ->and($slateGame->fresh()->line_closed_at)->not->toBeNull()
            ->and($onAway->fresh()->points)->toBe(3);
    });

    it('lets the row\'s own line stand when the book shows nothing fresher', function () {
        [$slateGame, , $onAway] = bowlFinal(14, 24, hoursSinceKickoff: CloseBowlLine::GIVE_UP_AFTER_HOURS + 1);
        bowlEspnAnswers($slateGame->game);

        expect(app(CloseBowlLine::class)->handle($slateGame))->toBe(CloseBowlLine::LAST_SEEN);

        expect($slateGame->fresh()->market_spread)->toBe(-6.5)
            ->and($slateGame->fresh()->favorite_team_id)->toBe($slateGame->game->home_team_id)
            ->and($slateGame->fresh()->odds_captured_at->toDateTimeString())->toBe('2026-12-08 09:00:00')
            ->and($slateGame->fresh()->line_closed_at)->not->toBeNull()
            ->and($onAway->fresh()->points)->toBe(3);
    });

    it('closes with no line when there never was one — no line, no bonus, never a guess', function () {
        [$slateGame, , $onAway] = bowlFinal(14, 24, lined: false, hoursSinceKickoff: CloseBowlLine::GIVE_UP_AFTER_HOURS + 1);
        bowlEspnAnswers($slateGame->game);

        expect(app(CloseBowlLine::class)->handle($slateGame))->toBe(CloseBowlLine::NO_LINE);

        expect($slateGame->fresh()->market_spread)->toBeNull()
            ->and($slateGame->fresh()->favorite_team_id)->toBeNull()
            ->and($slateGame->fresh()->spread)->toBeNull()
            ->and($slateGame->fresh()->line_closed_at)->not->toBeNull()
            ->and($onAway->fresh()->points)->toBe(2);
    });

    it('asks nothing about a game that is not final', function () {
        $slateGame = bowlSlate([6])->games()->with('game.odds')->first();

        $this->travelTo($slateGame->game->kickoff_at->addHour());
        $slateGame->game->update(['home_score' => 7, 'away_score' => 3, 'status' => 'in']);

        expect(app(CloseBowlLine::class)->handle($slateGame->fresh()->load('game.odds')))->toBe(CloseBowlLine::SKIPPED)
            ->and($slateGame->fresh()->line_closed_at)->toBeNull();

        Http::assertNothingSent();
    });

    it('never asks again about a line that has closed, and never rewrites it', function () {
        [$slateGame] = bowlFinal(14, 24);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds('-7'));
        app(CloseBowlLine::class)->handle($slateGame);

        Http::assertSentCount(1);

        // ESPN would now say something else. Faking again clears the record,
        // so anything sent from here is the second ask.
        $closed = $slateGame->fresh()->load('game.odds');
        bowlEspnAnswers($slateGame->game, bowlEspnOdds('+3'));

        $this->travel(10)->minutes();

        expect(app(CloseBowlLine::class)->handle($closed))->toBe(CloseBowlLine::SKIPPED)
            ->and($slateGame->fresh()->market_spread)->toBe(-7.0)
            ->and($slateGame->fresh()->line_closed_at->equalTo($closed->line_closed_at))->toBeTrue();

        Http::assertNothingSent();
    });
});

describe('the sweep', function () {
    it('closes every finished bowl game, leaves the rest alone, and records its run', function () {
        $slate = bowlSlate([6, 6, 5]);
        [$final, $live, $upcoming] = $slate->games()->with('game')->get()->all();

        $this->travelTo($live->game->kickoff_at->addHour());
        $final->game->update(['home_score' => 14, 'away_score' => 24, 'status' => 'post', 'completed' => true]);
        $live->game->update(['home_score' => 7, 'away_score' => 3, 'status' => 'in']);

        bowlEspnAnswers($final->game, bowlEspnOdds('-7'));

        $this->artisan('pickem:bowl-close')
            ->expectsOutputToContain('Bowl lines: 1 closed from ESPN, 0 on the last line seen, 0 with no line, 0 still waiting on ESPN.')
            ->assertSuccessful();

        expect($final->fresh()->line_closed_at)->not->toBeNull()
            ->and($final->fresh()->market_spread)->toBe(-7.0)
            ->and($live->fresh()->line_closed_at)->toBeNull()
            ->and($upcoming->fresh()->line_closed_at)->toBeNull();

        // One request, for the one finished game.
        Http::assertSentCount(1);

        $run = FeedRun::latestFor('bowl-close');

        expect($run->status)->toBe(FeedRun::COMPLETE)
            ->and($run->records)->toBe(1)
            ->and($run->requests)->toBe(1);
    });

    it('spends no ESPN request when no finished bowl game is waiting on a close', function () {
        $slate = bowlSlate([6, 6]);
        [$closed, $upcoming] = $slate->games()->with('game')->get()->all();

        $this->travelTo($closed->game->kickoff_at->addHours(5));
        $closed->game->update(['home_score' => 14, 'away_score' => 24, 'status' => 'post', 'completed' => true]);
        bowlClosed($closed);

        $this->artisan('pickem:bowl-close')->assertSuccessful();

        Http::assertNothingSent();

        expect(FeedRun::latestFor('bowl-close')->requests)->toBe(0)
            ->and($upcoming->fresh()->line_closed_at)->toBeNull();
    });

    it('counts a game still waiting on ESPN without calling it done', function () {
        [$slateGame] = bowlFinal(14, 24, hoursSinceKickoff: 4);
        bowlEspnAnswers($slateGame->game, bowlEspnOdds(null));

        $this->artisan('pickem:bowl-close')
            ->expectsOutputToContain('0 closed from ESPN, 0 on the last line seen, 0 with no line, 1 still waiting on ESPN.')
            ->assertSuccessful();

        expect($slateGame->fresh()->line_closed_at)->toBeNull()
            ->and(FeedRun::latestFor('bowl-close')->records)->toBe(0);
    });

    it('never touches a weekly slate: its line was frozen at publish', function () {
        [, , $contest] = pickemContest(ContestMode::Classic);
        $weekly = pickemDraftSlate($contest)->games()->with('game')->first();

        $this->travelTo($weekly->game->kickoff_at->addHours(5));
        $weekly->game->update(['home_score' => 14, 'away_score' => 24, 'status' => 'post', 'completed' => true]);

        $this->artisan('pickem:bowl-close')->assertSuccessful();

        Http::assertNothingSent();

        expect($weekly->fresh()->line_closed_at)->toBeNull();
    });

    it('closes the rest when one game throws, then fails naming it', function () {
        $slate = bowlSlate([6, 6]);
        [$bad, $good] = $slate->games()->with('game')->get()->all();

        $this->travelTo($good->game->kickoff_at->addHours(5));

        foreach ([$bad, $good] as $slateGame) {
            $slateGame->game->update(['home_score' => 14, 'away_score' => 24, 'status' => 'post', 'completed' => true]);
        }

        $this->mock(SyncOdds::class)
            ->shouldReceive('closingLine')
            ->andReturnUsing(fn (Game $game) => $game->id === $bad->game_id
                ? throw new RuntimeException('ESPN answered with something else entirely')
                : ['spread' => -7.0, 'favorite_team_id' => $game->home_team_id, 'provider' => 'DraftKings']);

        expect(fn () => $this->artisan('pickem:bowl-close')->run())
            ->toThrow(RuntimeException::class, "1 of 2 bowl lines failed to close. game {$bad->game_id}: ESPN answered with something else entirely");

        expect($good->fresh()->line_closed_at)->not->toBeNull()
            ->and($bad->fresh()->line_closed_at)->toBeNull()
            ->and(FeedRun::latestFor('bowl-close')->status)->toBe(FeedRun::FAILED);
    });
});

describe('the schedule', function () {
    $entry = fn () => collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains($event->command ?? '', 'pickem:bowl-close'))
        ->values();

    it('sweeps every five minutes, on a mutex that cannot outlive two of them', function () use ($entry) {
        expect($entry())->toHaveCount(1)
            ->and($entry()->sole()->expression)->toBe('*/5 * * * *')
            ->and($entry()->sole()->expiresAt)->toBe(10);
    });

    it('runs inside the live window, when bowls finish', function () {
        // Rebuilt rather than read off the schedule: between() captures the
        // clock when the entry is defined (SyncScheduleTest says why).
        $window = fn () => app(Schedule::class)
            ->exec('pickem:bowl-close')
            ->timezone(config('cfb.timezone'))
            ->between('11:00', '03:00');

        $this->travelTo(CarbonImmutable::parse('2026-12-19 23:40', config('cfb.timezone')));
        expect($window()->filtersPass(app()))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 01:15', config('cfb.timezone')));
        expect($window()->filtersPass(app()))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 07:00', config('cfb.timezone')));
        expect($window()->filtersPass(app()))->toBeFalse();

        // And the real entry carries that window: the same filter count as
        // the summary sweep beside it, plus the postseason gate.
        $source = file_get_contents(base_path('routes/console.php'));
        $block = substr($source, strpos($source, "Schedule::command('pickem:bowl-close')"), 260);

        expect($block)->toContain("->between('11:00', '03:00')")
            ->toContain('->when($inSeason)')
            ->toContain('->when($postseasonInView)');
    });
});
