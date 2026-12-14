<?php

use App\Actions\MakeBowlPick;
use App\Actions\MakePick;
use App\Actions\SettleSlate;
use App\Enums\ActivityFeature;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\User;
use App\Models\UserDay;
use App\Support\AnalyticsCatalog;
use App\Support\LiveState;
use Carbon\CarbonImmutable;

/*
 * CFB-162: `picks.updated_at` is the player's clock. Grading used to move it,
 * so every scoring drive made everybody with a pick on the game a daily
 * active, on a day they may never have opened the app.
 *
 * Grading runs here through `pickemScore()`, which is the job the score
 * events dispatch. Each test reads the grade back first, because a grader
 * that wrote nothing would leave these numbers still too.
 */

/** The actives section after the hourly pass has rolled today. */
function activesNow(): array
{
    test()->artisan('cfb:activity-rollup', ['--today' => true])->assertSuccessful();

    return app(AnalyticsCatalog::class)->actives();
}

/** The league day's presence row for one person, or null when they have none. */
function presenceOn(User $user, string $day): ?UserDay
{
    return UserDay::query()->where('user_id', $user->id)->where('day', $day)->first();
}

/** A bowl slate of two games: Tue Dec 15 and Wed Dec 16, both 5:30pm ET. */
function gradedBowl(): Slate
{
    return bowlScreen([6, 6]);
}

function bowlPickFor(User $user, SlateGame $slateGame, bool $home = true): Pick
{
    $game = $slateGame->game;

    return app(MakeBowlPick::class)->handle($user, $slateGame, $home ? $game->home_team_id : $game->away_team_id);
}

describe('a graded pick', function () {
    it('makes nobody active on the day the game is scored', function () {
        $slate = gradedBowl();
        $players = collect(range(1, 3))->map(fn (): User => bowlScreenPlayer());

        // Everybody picks on Monday the 14th.
        $this->travelTo('2026-12-14 18:00:00');
        $players->each(fn (User $user) => bowlPickFor($user, $slate->games->first()));
        expect(activesNow()['dau'])->toBe(3);

        // Tuesday night: the lead changes hands, then the game goes final.
        // Nobody opens the app.
        $this->travelTo('2026-12-15 23:00:00');
        pickemScore($slate, 1, 7, 0);
        $this->travelTo('2026-12-15 23:40:00');
        pickemScore($slate, 1, 7, 14);
        $this->travelTo('2026-12-16 02:00:00');
        pickemScore($slate, 1, 21, 14, final: true);

        expect(Pick::query()->pluck('result')->unique()->all())->toBe([Pick::WIN]);

        $actives = activesNow();

        expect($actives['dau_day'])->toBe('2026-12-15')
            ->and($actives['dau'])->toBe(0)
            ->and(UserDay::query()->where('day', '2026-12-15')->count())->toBe(0)
            // The day they did pick is still theirs.
            ->and(ActivityFeature::Picked->in(presenceOn($players[0], '2026-12-14')->features))->toBeTrue();
    });

    it('keeps the stamp, the late share and the pick timing through live grading and settlement', function () {
        [$slate, $alice, $bob] = pickemContestants();
        $slateGame = $slate->games()->with('game')->orderBy('position')->first();
        $kickoff = CarbonImmutable::parse($slate->load('games.game')->firstKickoff());

        // One early pick, one inside the last-call window.
        $this->travelTo($kickoff->subDay());
        app(MakePick::class)->handle($alice, $slateGame, $slateGame->game->home_team_id);
        $this->travelTo($kickoff->subMinutes(10));
        app(MakePick::class)->handle($bob, $slateGame, $slateGame->game->away_team_id);

        $read = fn (): array => [
            'stamps' => Pick::query()->orderBy('id')->get()->map(fn (Pick $pick): string => (string) $pick->updated_at)->all(),
            'late' => collect(app(LiveState::class)->build(CarbonImmutable::parse($slate->saturday), names: false)['contests'])
                ->firstWhere('slate_id', $slate->id)['late_share'],
            'last_at' => app(AnalyticsCatalog::class)->pickTiming($slate->id)['last_at'],
        ];

        $before = $read();

        expect($before['late'])->toBe(0.5)
            ->and($before['last_at'])->toBe($kickoff->subMinutes(10)->format('Y-m-d H:i:s'));

        $this->travelTo($kickoff->addHours(3));

        foreach ($slate->games()->pluck('position') as $position) {
            pickemScore($slate, $position, 40, 3, final: true);
        }

        expect(Pick::query()->whereNull('result')->count())->toBe(0)
            ->and($read())->toBe($before);

        // A score corrected before the official regrade: settlement grades
        // the same picks again, through its own door.
        $slateGame->game->update(['home_score' => 3, 'away_score' => 40]);
        $this->travelTo($kickoff->addDays(2));

        expect(app(SettleSlate::class)->handle($slate->fresh()))->toBeTrue()
            ->and(Pick::query()->where('user_id', $alice->id)->sole()->result)->toBe(Pick::LOSS)
            ->and($read())->toBe($before);
    });
});

describe('a pick somebody made', function () {
    it('still counts a new pick and a changed one on a day games are being graded', function () {
        $slate = gradedBowl();
        [$idle, $newcomer, $changer] = [bowlScreenPlayer(), bowlScreenPlayer(), bowlScreenPlayer()];
        [$tuesday, $wednesday] = [$slate->games[0], $slate->games[1]];

        $this->travelTo('2026-12-14 18:00:00');
        bowlPickFor($idle, $tuesday);
        bowlPickFor($changer, $tuesday);
        bowlPickFor($changer, $wednesday);

        // Tuesday night: one person picks Wednesday's game, one switches
        // sides on it, and Tuesday's game is scored around them.
        $this->travelTo('2026-12-15 23:00:00');
        bowlPickFor($newcomer, $wednesday);
        $this->travelTo('2026-12-15 23:30:00');
        bowlPickFor($changer, $wednesday, home: false);
        $this->travelTo('2026-12-16 02:00:00');
        pickemScore($slate, 1, 21, 14, final: true);

        expect(activesNow()['dau'])->toBe(2)
            ->and(presenceOn($idle, '2026-12-15'))->toBeNull()
            ->and(presenceOn($newcomer, '2026-12-15')->last_seen_at->toDateTimeString())->toBe('2026-12-15 23:00:00')
            // The moment they switched, not the moment the game was graded.
            ->and(presenceOn($changer, '2026-12-15')->last_seen_at->toDateTimeString())->toBe('2026-12-15 23:30:00')
            ->and(ActivityFeature::Picked->in(presenceOn($changer, '2026-12-15')->features))->toBeTrue();
    });
});
