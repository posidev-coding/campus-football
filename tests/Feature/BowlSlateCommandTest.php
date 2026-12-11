<?php

use App\Actions\BuildBowlSlate;
use App\Enums\ContestMode;
use App\Exceptions\BowlSlateRefused;
use App\Models\Contest;
use App\Models\FeedRun;
use App\Models\Game;
use App\Models\GameOdd;
use App\Models\Group;
use App\Models\Pick;
use App\Models\Ranking;
use App\Models\Season;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\Team;
use App\Models\User;
use App\Models\Week;
use App\Services\CfbCalendar;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

/*
 * pickem:bowl-slate (bowl-pickem.md, slice 4): the house slate built from
 * the postseason games, tiered once, topped up daily, zero ESPN requests.
 *
 * The fixture is the real shape, in miniature: ESPN's one postseason week
 * holding the playoff rounds and the bowls, the Celebration Bowl with no
 * teams (FCS, never in the FBS feed), a quarterfinal waiting on a
 * first-round winner, and the final CFP release filed under the regular
 * season's last week (week 15, Army–Navy week).
 */

/** The selection-day CFP release, filed under the regular season's final week. */
function bowlCfpRelease(array $teamIds): void
{
    [$season] = pickemSeasonWeek();
    $final = Week::query()->where(['season_id' => $season->id, 'number' => 15])->sole();

    foreach (array_values($teamIds) as $i => $teamId) {
        Ranking::factory()->create([
            'season_id' => $season->id, 'week_id' => $final->id, 'poll' => BuildBowlSlate::CFP_POLL,
            'team_id' => $teamId, 'rank' => $i + 1,
        ]);
    }
}

/** A current line on a postseason game, home favored unless told otherwise. */
function bowlLine(Game $game, float $spread = -6.5, ?int $favorite = null): GameOdd
{
    return pickemOdd($game, [
        'spread' => $spread,
        'favorite_team_id' => $favorite ?? $game->home_team_id,
        'captured_at' => '2026-12-08 09:00:00',
    ]);
}

/**
 * The postseason in miniature, keyed by what each game is for.
 *
 * @return array<string, Game>
 */
function bowlSeason(): array
{
    $at = fn (string $when) => CarbonImmutable::parse($when, config('cfb.timezone'))->utc();

    $games = [
        'celebration' => bowlGame(['note' => 'Cricket Celebration Bowl', 'home_team_id' => null, 'away_team_id' => null, 'week_id' => null, 'kickoff_at' => $at('2026-12-12 12:00')]),
        'undercard' => bowlGame(['note' => 'Myrtle Beach Bowl', 'kickoff_at' => $at('2026-12-15 17:30')]),
        'main' => bowlGame(['note' => 'Valero Alamo Bowl', 'kickoff_at' => $at('2026-12-29 21:30')]),
        'unlined' => bowlGame(['note' => 'Famous Idaho Potato Bowl', 'kickoff_at' => $at('2026-12-22 15:30')]),
        'first' => bowlGame(['note' => 'College Football Playoff First Round Game', 'kickoff_at' => $at('2026-12-19 12:00')]),
        'quarter' => bowlGame(['note' => 'College Football Playoff Quarterfinal at the Vrbo Fiesta Bowl', 'away_team_id' => null, 'kickoff_at' => $at('2026-12-31 19:30')]),
        'semi' => bowlGame(['note' => 'College Football Playoff Semifinal at the Capital One Orange Bowl', 'home_team_id' => null, 'away_team_id' => null, 'kickoff_at' => $at('2027-01-08 19:30')]),
        'title' => bowlGame(['note' => 'College Football Playoff National Championship Presented by AT&T', 'home_team_id' => null, 'away_team_id' => null, 'kickoff_at' => $at('2027-01-25 19:30')]),
        'fcs' => bowlGame(['note' => 'FCS Championship', 'kickoff_at' => $at('2027-01-05 19:00')]),
    ];

    foreach (['undercard', 'main', 'first'] as $lined) {
        bowlLine($games[$lined]);
    }

    // The Alamo Bowl carries a CFP-ranked team; nothing else does.
    bowlCfpRelease([$games['main']->away_team_id, $games['first']->home_team_id]);

    return $games;
}

/** The house slate's games, keyed by game id. */
function bowlBuilt(): Collection
{
    return Slate::query()->whereNull('saturday')->sole()->games()->get()->keyBy('game_id');
}

beforeEach(function () {
    Http::preventStrayRequests();
});

describe('building', function () {
    it('creates the house group, its bowl contest and one published slate with no Saturday', function () {
        bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        $group = Group::query()->bowlHouse(2026)->sole();
        $contest = Contest::query()->where('group_id', $group->id)->sole();
        $slate = Slate::query()->where('contest_id', $contest->id)->sole();

        expect($group->name)->toBe("Bowl Pick'em")
            ->and($contest->mode)->toBe(ContestMode::Bowl)
            ->and($contest->season_year)->toBe(2026)
            ->and($slate->saturday)->toBeNull()
            ->and($slate->status)->toBe(Slate::PUBLISHED)
            ->and($slate->week_id)->toBe(bowlPostseason()[1]->id)
            ->and($group->members()->count())->toBe(0);
    });

    it('tiers every game once: playoff rounds by note, Main Card by the final CFP release, Undercard otherwise', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        $tiers = bowlBuilt()->map->tier;

        expect($tiers[$games['title']->id])->toBe(1)
            ->and($tiers[$games['semi']->id])->toBe(2)
            ->and($tiers[$games['quarter']->id])->toBe(3)
            ->and($tiers[$games['first']->id])->toBe(4)
            ->and($tiers[$games['main']->id])->toBe(5)
            ->and($tiers[$games['undercard']->id])->toBe(6)
            ->and($tiers[$games['unlined']->id])->toBe(6);
    });

    it('leaves off the Celebration Bowl and the FCS game, and says so', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')
            ->expectsOutputToContain('Left off: Cricket Celebration Bowl (TBD at TBD) has no teams in the feed')
            ->expectsOutputToContain('Left off: FCS Championship')
            ->assertSuccessful();

        expect(bowlBuilt()->keys()->all())
            ->not->toContain($games['celebration']->id)
            ->not->toContain($games['fcs']->id)
            ->and(bowlBuilt())->toHaveCount(7);
    });

    it('sets a line where one exists and leaves the rest unlined', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        $built = bowlBuilt();

        expect($built[$games['undercard']->id]->spread)->toBe(-6.5)
            ->and($built[$games['undercard']->id]->favorite_team_id)->toBe($games['undercard']->home_team_id)
            ->and($built[$games['undercard']->id]->odds_provider)->toBe('ESPN BET')
            ->and($built[$games['unlined']->id]->spread)->toBeNull()
            ->and($built[$games['unlined']->id]->favorite_team_id)->toBeNull()
            ->and($built[$games['quarter']->id]->favorite_team_id)->toBeNull();
    });

    it('spends no ESPN request and records its run', function () {
        bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        Http::assertNothingSent();

        $run = FeedRun::latestFor('bowl-slate');
        expect($run->status)->toBe('complete')
            ->and($run->requests)->toBe(0)
            ->and($run->records)->toBe(7 + 3);
    });

    it('builds and publishes while the weekly doors are closed', function () {
        /*
         * Army–Navy week: postseasonInView() is on, so the deadline sweep,
         * the lobby and SlateFeasibility's callers are all dark — and the
         * bowl slate must still build and publish.
         */
        bowlSeason();
        $this->travelTo('2026-12-08 12:00:00');

        expect(app(CfbCalendar::class)->postseasonInView())->toBeTrue();
        $this->artisan('pickem:publish-slates')->expectsOutputToContain('weekly slates are dark');

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        expect(Slate::query()->whereNull('saturday')->sole()->status)->toBe(Slate::PUBLISHED);
    });
});

describe('refusing to guess', function () {
    it('stops when the final CFP release is not in rankings, and writes nothing', function () {
        bowlSeason();
        Ranking::query()->delete();

        $this->artisan('pickem:bowl-slate --force')
            ->expectsOutputToContain('The final CFP rankings are not in `rankings`')
            ->assertFailed();

        expect(Group::query()->where('kind', Group::KIND_BOWL)->exists())->toBeFalse()
            ->and(Slate::query()->whereNull('saturday')->exists())->toBeFalse()
            ->and(FeedRun::latestFor('bowl-slate')->status)->toBe('failed');
    });

    it('does not take an earlier CFP release as the final one', function () {
        bowlSeason();
        Ranking::query()->update(['week_id' => pickemSeasonWeek()[1]->id]);

        $this->artisan('pickem:bowl-slate --dry')
            ->expectsOutputToContain('The final CFP rankings are not in `rankings`')
            ->assertFailed();
    });

    it('stops on a playoff note naming no round it knows', function () {
        bowlSeason();
        bowlGame(['note' => 'College Football Playoff Play-In Game']);

        $this->artisan('pickem:bowl-slate --force')
            ->expectsOutputToContain('a playoff note with no round this knows')
            ->assertFailed();

        expect(Slate::query()->whereNull('saturday')->exists())->toBeFalse();
    });
});

describe('the dry run', function () {
    it('prints every game, its tier, its points and its line, and writes nothing', function () {
        bowlSeason();

        expect(Artisan::call('pickem:bowl-slate', ['--dry' => true]))->toBe(0);
        $output = Artisan::output();

        // One row per game, read off the row itself.
        $row = fn (string $needle) => collect(explode("\n", $output))->first(fn (string $line) => str_contains($line, $needle));

        expect($output)->toContain('DRY RUN: 2026 bowl slate — not created yet.')
            ->and($row('Valero Alamo Bowl'))->toContain('5 Main Card')->toContain('| 5 ')->toContain('| set ')
            ->and($row('Myrtle Beach Bowl'))->toContain('6 Undercard')->toContain('2 (+2 upset)')->toContain('−6.5')
            ->and($row('Famous Idaho Potato Bowl'))->toContain('6 Undercard')->toContain('| none')
            ->and($row('National Championship'))->toContain('1 Playoff — Title')->toContain('| 20 ')
            ->and($output)->toContain('9 postseason game(s): 7 on the slate after this run (7 to add), 2 left off. 54 points before upset bonuses.');

        expect(Group::query()->where('kind', Group::KIND_BOWL)->exists())->toBeFalse()
            ->and(SlateGame::query()->exists())->toBeFalse()
            ->and(FeedRun::latestFor('bowl-slate'))->toBeNull();
    });

    /*
     * The plan prints what the bowl card will state: the BOOK's number. The
     * burden stored beside it is a whole number shaded down a half point,
     * and a straight-up pick carries none.
     */
    it('prints the book\'s number, never the half-point burden stored beside it', function () {
        $games = bowlSeason();
        bowlLine($games['unlined'], -7.0);

        $potato = function (): string {
            expect(Artisan::call('pickem:bowl-slate', ['--dry' => true]))->toBe(0);

            return collect(explode("\n", Artisan::output()))
                ->first(fn (string $line) => str_contains($line, 'Famous Idaho Potato Bowl'));
        };

        // The trailing space is the cell's padding: −7, not −7.5.
        expect($potato())->toContain('| set ')->toContain('−7 ')->not->toContain('−6.5');

        expect(Artisan::call('pickem:bowl-slate', ['--force' => true]))->toBe(0);

        // What is stored is the burden beside the book's number.
        expect(bowlBuilt()[$games['unlined']->id]->spread)->toBe(-6.5)
            ->and(bowlBuilt()[$games['unlined']->id]->market_spread)->toBe(-7.0);

        // The same line still standing: stated, with nothing to do to it.
        expect($potato())->not->toContain('set ')->not->toContain('move ')->toContain('−7 ')->not->toContain('−6.5');
    });

    it('names a stored favorite with no book number without one', function () {
        $games = bowlSeason();

        expect(Artisan::call('pickem:bowl-slate', ['--force' => true]))->toBe(0);

        // The row keeps a favorite and loses its number, and the book has
        // gone quiet, so nothing rewrites it.
        SlateGame::query()->where('game_id', $games['undercard']->id)->update(['market_spread' => null]);
        GameOdd::query()->where('game_id', $games['undercard']->id)->delete();

        expect(Artisan::call('pickem:bowl-slate', ['--dry' => true]))->toBe(0);

        $row = collect(explode("\n", Artisan::output()))
            ->first(fn (string $line) => str_contains($line, 'Myrtle Beach Bowl'));

        // No number at all: the stored −6.5 burden never stands in.
        expect($row)->toContain('no book number')->not->toContain('−');
    });

    it('says what a run will do to each line: set it, move it, or leave a closed one alone', function () {
        $games = bowlSeason();

        expect(Artisan::call('pickem:bowl-slate', ['--force' => true]))->toBe(0);

        // The book moves the Myrtle Beach Bowl across to the road team.
        GameOdd::query()->where('game_id', $games['undercard']->id)->update([
            'spread' => 3.0, 'favorite_team_id' => $games['undercard']->away_team_id, 'captured_at' => '2026-12-14 09:00:00',
        ]);
        // The Alamo Bowl's line has closed; the book's later number is not its line.
        SlateGame::query()->where('game_id', $games['main']->id)->update(['line_closed_at' => '2026-12-30 01:00:00']);
        GameOdd::query()->where('game_id', $games['main']->id)->update(['spread' => -9.5, 'captured_at' => '2026-12-14 09:00:00']);
        // The Potato Bowl gets its first line, and it is a pick'em.
        pickemOdd($games['unlined'], ['spread' => 0, 'favorite_team_id' => null, 'captured_at' => '2026-12-14 09:00:00']);

        expect(Artisan::call('pickem:bowl-slate', ['--dry' => true]))->toBe(0);
        $output = Artisan::output();
        $row = fn (string $needle) => collect(explode("\n", $output))->first(fn (string $line) => str_contains($line, $needle));

        expect($row('Myrtle Beach Bowl'))->toContain('| move to ')->toContain('−3 (was ')->toContain('−6.5)')
            ->and($row('Valero Alamo Bowl'))->toContain('| closed ')->toContain('−6.5')->not->toContain('−9.5')
            ->and($row('Famous Idaho Potato Bowl'))->toContain("| set pick'em");

        // A dry run: every row is still exactly as it was.
        expect(bowlBuilt()[$games['undercard']->id]->favorite_team_id)->toBe($games['undercard']->home_team_id)
            ->and(bowlBuilt()[$games['unlined']->id]->market_spread)->toBeNull();
    });

    it('names a kickoff that reads exactly midnight Eastern', function () {
        bowlSeason();
        bowlGame([
            'note' => 'College Football Playoff Quarterfinal at the Rose Bowl Presented by Prudential',
            'kickoff_at' => CarbonImmutable::parse('2027-01-01 00:00', config('cfb.timezone'))->utc(),
        ]);

        $this->artisan('pickem:bowl-slate --dry')
            ->expectsOutputToContain('Placeholder kickoff? College Football Playoff Quarterfinal at the Rose Bowl')
            ->assertSuccessful();
    });
});

describe('topping up', function () {
    it('creates nothing on the scheduled run before a person has built the slate', function () {
        bowlSeason();

        $this->artisan('pickem:bowl-slate')
            ->expectsOutputToContain('No bowl slate yet')
            ->assertSuccessful();

        expect(Group::query()->where('kind', Group::KIND_BOWL)->exists())->toBeFalse();
    });

    it('refuses to create the house group from apply() itself without --force', function () {
        // The command asks first; this is the action's own backstop.
        bowlSeason();
        $builder = app(BuildBowlSlate::class);

        expect(fn () => $builder->apply($builder->plan(), create: false))
            ->toThrow(BowlSlateRefused::class, 'A person creates it');

        expect(Group::query()->where('kind', Group::KIND_BOWL)->exists())->toBeFalse();
    });

    it('is idempotent: a second run adds nothing and creates nothing', function () {
        bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();
        $snapshot = fn () => bowlBuilt()->map(fn (SlateGame $g) => [
            $g->id, $g->tier, $g->position, $g->spread, $g->favorite_team_id, (string) $g->updated_at,
        ])->all();
        $before = $snapshot();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();
        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        expect(Group::query()->bowlHouse(2026)->count())->toBe(1)
            ->and(Contest::query()->where('mode', ContestMode::Bowl)->count())->toBe(1)
            ->and(Slate::query()->whereNull('saturday')->count())->toBe(1)
            ->and($snapshot())->toBe($before);
    });

    it('adds a bowl once its teams land, and sets a line that appears later', function () {
        $games = bowlSeason();
        $late = bowlGame(['note' => 'Las Vegas Bowl', 'away_team_id' => null, 'kickoff_at' => '2026-12-27 01:30:00']);

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();
        expect(bowlBuilt()->keys())->not->toContain($late->id);

        $late->update(['away_team_id' => Team::factory()->create()->id]);
        bowlLine($games['unlined'], -3.0);

        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        $built = bowlBuilt();
        expect($built[$late->id]->tier)->toBe(6)
            ->and($built[$late->id]->position)->toBe(8)
            // Whole numbers shade to the half, the way every slate seeds.
            ->and($built[$games['unlined']->id]->spread)->toBe(-2.5)
            ->and($built[$games['unlined']->id]->market_spread)->toBe(-3.0);
    });

    /*
     * THE LINE MOVES UNTIL KICKOFF (decided 2026-12-11, reversing "frozen
     * once"). This test used to pin the opposite — a line written on Dec 8
     * and never rewritten — and a favorite that flipped left the upset chip
     * on the team the books now favored.
     */
    it('moves a line with the book until kickoff, across to the other team if the favorite flips', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        GameOdd::query()->where('game_id', $games['undercard']->id)->update([
            'spread' => 3.0, 'favorite_team_id' => $games['undercard']->away_team_id, 'captured_at' => '2026-12-14 09:00:00',
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 04:25', config('cfb.timezone')));
        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        $moved = bowlBuilt()[$games['undercard']->id];

        expect($moved->favorite_team_id)->toBe($games['undercard']->away_team_id)
            ->and($moved->market_spread)->toBe(3.0)
            // The burden beside it, still shaded to the half.
            ->and($moved->spread)->toBe(2.5)
            ->and($moved->odds_captured_at->toDateTimeString())->toBe('2026-12-14 09:00:00')
            // Moving is not closing: nothing has settled this line.
            ->and($moved->line_closed_at)->toBeNull();
    });

    it('keeps the last line seen when the book shows nothing — a blank is never written over a line', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();
        $before = bowlBuilt()[$games['undercard']->id];

        GameOdd::query()->where('game_id', $games['undercard']->id)->delete();

        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        $after = bowlBuilt()[$games['undercard']->id];

        expect($after->favorite_team_id)->toBe($games['undercard']->home_team_id)
            ->and($after->market_spread)->toBe(-6.5)
            ->and((string) $after->updated_at)->toBe((string) $before->updated_at);
    });

    it('writes a pick\'em as a line with no favorite', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        pickemOdd($games['unlined'], ['spread' => 0, 'favorite_team_id' => null, 'captured_at' => '2026-12-14 09:00:00']);

        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        $pickem = bowlBuilt()[$games['unlined']->id];

        // Zero is the book's number here, not a default: there IS a line.
        expect($pickem->market_spread)->toBe(0.0)
            ->and($pickem->favorite_team_id)->toBeNull()
            ->and($pickem->spread)->toBeNull()
            ->and($pickem->odds_captured_at)->not->toBeNull();
    });

    it('never writes a line after kickoff: not a first one, and not a move', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        // Past both kickoffs. The close is CloseBowlLine's to write, once.
        $this->travelTo($games['unlined']->kickoff_at->addMinute());
        bowlLine($games['unlined'], -3.5);
        GameOdd::query()->where('game_id', $games['undercard']->id)->update([
            'spread' => 3.0, 'favorite_team_id' => $games['undercard']->away_team_id, 'captured_at' => '2026-12-22 09:00:00',
        ]);

        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        expect(bowlBuilt()[$games['unlined']->id]->favorite_team_id)->toBeNull()
            ->and(bowlBuilt()[$games['unlined']->id]->market_spread)->toBeNull()
            ->and(bowlBuilt()[$games['undercard']->id]->favorite_team_id)->toBe($games['undercard']->home_team_id)
            ->and(bowlBuilt()[$games['undercard']->id]->market_spread)->toBe(-6.5);
    });

    it('never moves a line that has closed', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        // Closed while the kickoff clock still reads "upcoming" — a moved
        // kickoff, a bad clock — so only the close itself is the guard.
        SlateGame::query()->where('game_id', $games['undercard']->id)->update(['line_closed_at' => '2026-12-10 12:00:00']);
        GameOdd::query()->where('game_id', $games['undercard']->id)->update([
            'spread' => 3.0, 'favorite_team_id' => $games['undercard']->away_team_id, 'captured_at' => '2026-12-11 09:00:00',
        ]);

        $this->travelTo(CarbonImmutable::parse('2026-12-11 04:25', config('cfb.timezone')));
        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        expect(bowlBuilt()[$games['undercard']->id]->favorite_team_id)->toBe($games['undercard']->home_team_id)
            ->and(bowlBuilt()[$games['undercard']->id]->market_spread)->toBe(-6.5);
    });

    it('sets the line on a playoff game once both teams land', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        $games['quarter']->update(['away_team_id' => Team::factory()->create()->id]);
        bowlLine($games['quarter']->fresh(), -4.5);

        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        expect(bowlBuilt()[$games['quarter']->id]->spread)->toBe(-4.5)
            ->and(bowlBuilt()[$games['quarter']->id]->tier)->toBe(3);
    });

    it('never changes the tier of a game that has picks, and re-tiers one that has none', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        $picked = bowlBuilt()[$games['undercard']->id];
        Pick::factory()->create([
            'slate_game_id' => $picked->id, 'user_id' => User::factory()->create()->id,
            'picked_team_id' => $games['undercard']->home_team_id,
        ]);

        // Both bowls now read Main Card: a team of each in the CFP release.
        bowlCfpRelease([$games['undercard']->home_team_id, $games['unlined']->home_team_id]);

        $this->artisan('pickem:bowl-slate')
            ->expectsOutputToContain('now reads tier 5, keeps tier 6: it has picks')
            ->assertSuccessful();

        expect(bowlBuilt()[$games['undercard']->id]->tier)->toBe(6)
            ->and(bowlBuilt()[$games['unlined']->id]->tier)->toBe(5);
    });

    it('never removes a game', function () {
        $games = bowlSeason();

        $this->artisan('pickem:bowl-slate --force')->assertSuccessful();

        // The feed loses a team again; the game stays as it was.
        $games['undercard']->update(['away_team_id' => null]);
        $this->artisan('pickem:bowl-slate')->assertSuccessful();

        expect(bowlBuilt()->keys())->toContain($games['undercard']->id)
            ->and(bowlBuilt()[$games['undercard']->id]->tier)->toBe(6);
    });
});

describe('the schedule', function () {
    $entry = fn () => collect(app(Schedule::class)->events())
        ->filter(fn (Event $event) => str_contains($event->command ?? '', 'pickem:bowl-slate'))
        ->values();

    it('tops up daily after the morning postseason sync, never with --force', function () use ($entry) {
        expect($entry())->toHaveCount(1)
            ->and($entry()->sole()->expression)->toBe('25 4 * * *')
            ->and($entry()->sole()->command)->not->toContain('--force')->not->toContain('--dry');
    });

    it('runs on the postseason gate and not before it', function () use ($entry) {
        pickemSeasonWeek();
        bowlPostseason();

        $this->travelTo(CarbonImmutable::parse('2026-12-08 04:25', config('cfb.timezone')));
        expect($entry()->sole()->filtersPass(app()))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-12-20 04:25', config('cfb.timezone')));
        expect($entry()->sole()->filtersPass(app()))->toBeTrue();

        $this->travelTo(CarbonImmutable::parse('2026-11-10 04:25', config('cfb.timezone')));
        expect($entry()->sole()->filtersPass(app()))->toBeFalse();
    });
});

it('pins the house season to the calendar, never to a literal year', function () {
    bowlSeason();
    Season::query()->where(['year' => 2026, 'type' => Season::POSTSEASON])->update(['year' => 2031]);

    // The calendar still reports 2026; there is no 2026 postseason row now.
    $this->artisan('pickem:bowl-slate --dry')
        ->expectsOutputToContain('There is no 2026 postseason season row')
        ->assertFailed();
});
