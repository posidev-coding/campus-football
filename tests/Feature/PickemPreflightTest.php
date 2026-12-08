<?php

use App\Actions\PublishSlate;
use App\Enums\ContestMode;
use App\Enums\LobbyFlavor;
use App\Models\Game;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Slate;
use App\Models\User;
use App\Models\Week;
use App\Support\Cadence;
use App\Support\LobbyCatalog;
use App\Support\PickemPreflight;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;

/*
 * THE FLIP CHECK. `pickem` is one line in AppServiceProvider, and flipping
 * it is the cheap part — everything underneath it has to already be true,
 * because a new user who lands on an empty lobby is a first
 * impression you do not get back.
 *
 * The discipline these hold: the command READS. It never stocks a room,
 * never publishes a slate, and above all never flips the flag it reports
 * on.
 */

function preflight(): array
{
    return collect(app(PickemPreflight::class)->checks())->keyBy('key')->all();
}

/**
 * Sixteen lined games on Sat Sep 5 — a card the specialty shelf can stock —
 * and the flavors that card can seat, in case order.
 *
 * @return array{0: Week, 1: CarbonImmutable, 2: Collection<int, LobbyFlavor>}
 */
function preflightSpecialtyCard(): array
{
    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 16) as $i) {
        $game = pickemGame($season, $week);
        pickemOdd($game);
        $game->predictor()->create(['matchup_quality' => 95 - $i]);
    }

    $saturday = Cadence::activeSaturday($week);

    $seatable = collect(LobbyFlavor::cases())
        ->filter(fn (LobbyFlavor $flavor) => LobbyCatalog::resolve($flavor->mode(), $flavor, $week, $saturday) !== null)
        ->values();

    return [$week, $saturday, $seatable];
}

/**
 * Every flavor had a room on each of the DEMAND_SATURDAYS before this one
 * and nobody took it — except $taken, which seated somebody last Saturday.
 * That rests every flavor but $taken and the rotation's turn.
 */
function preflightTakeUp(Week $week, CarbonImmutable $saturday, LobbyFlavor $taken): void
{
    foreach (range(1, LobbyCatalog::DEMAND_SATURDAYS) as $back) {
        foreach (LobbyFlavor::cases() as $flavor) {
            $room = Group::factory()->room($week->id)->create(['flavor' => $flavor->value]);
            $contest = $room->contests()->create(['season_year' => 2026, 'mode' => $flavor->mode(), 'settings' => $flavor->settings()]);

            Slate::factory()->create([
                'contest_id' => $contest->id, 'week_id' => $week->id,
                'saturday' => $saturday->subWeeks($back)->toDateString(),
                'status' => Slate::SETTLED, 'settled_at' => now(),
            ]);

            if ($flavor === $taken && $back === 1) {
                GroupMember::factory()->create(['group_id' => $room->id]);
            }
        }
    }
}

it('fails the calendar check rather than inventing a week', function () {
    /*
     * With no seasons at all there is no current week — and the honest answer
     * is a red row with the sync command beside it, never a substituted year.
     * This is the no-defaults rule at the top of the readiness report.
     */
    $checks = preflight();

    expect($checks['calendar']['status'])->toBe(PickemPreflight::FAIL)
        ->and($checks['calendar']['remedy'])->toStartWith('cfb:sync');

    // And the checks that hang off a week fail WITH it, rather than throwing.
    expect($checks['rooms']['status'])->toBe(PickemPreflight::FAIL)
        ->and($checks['lines']['status'])->toBe(PickemPreflight::FAIL);
});

it('passes the calendar and rooms checks once the lobby is actually stocked', function () {
    [$commissioner, $group, $contest] = pickemContest(ContestMode::Classic);
    $slate = pickemDraftSlate($contest);
    app(PublishSlate::class)->handle($commissioner, $slate);

    // Five more lined games so the FIFTEEN-game modes are feasible on this
    // Saturday — otherwise the check would EXEMPT them ("not enough games")
    // instead of naming them missing, and this test would pass hollow.
    [$season, $week] = pickemSeasonWeek();
    foreach (range(1, 5) as $i) {
        pickemOdd(pickemGame($season, $week));
    }

    // A published slate in a PRIVATE group is not a stocked lobby.
    expect(preflight()['rooms']['status'])->toBe(PickemPreflight::FAIL);

    // Turn the group into this week's open room for its mode; the other two
    // modes are still missing, so the row stays red and NAMES them.
    $group->update([
        'kind' => Group::KIND_LOBBY,
        'week_id' => $slate->week_id,
        'filled_at' => null,
    ]);

    $rooms = preflight()['rooms'];

    expect($rooms['status'])->toBe(PickemPreflight::FAIL)
        ->and($rooms['detail'])->toContain('Triple Option')
        ->and($rooms['detail'])->toContain('Woodshed')
        // The mode that IS stocked is not listed as missing.
        ->and($rooms['detail'])->not->toContain('Shotgun');
});

it('counts a full room as unavailable inventory', function () {
    [$commissioner, $group, $contest] = pickemContest(ContestMode::Classic);
    $slate = pickemDraftSlate($contest);
    app(PublishSlate::class)->handle($commissioner, $slate);

    $group->update([
        'kind' => Group::KIND_LOBBY,
        'week_id' => $slate->week_id,
        // filled_at is the spawn claim: a stamped room has no seats left, so
        // it is inventory that cannot be joined and must not count.
        'filled_at' => now(),
    ]);

    expect(preflight()['rooms']['detail'])->toContain('Shotgun');
});

it('counts the lined games on the card being played, not the whole split week', function () {
    /*
     * THE SPLIT-WEEK TRAP, on the row that gates the flip — the same bug
     * `slateDeadline` already had, one surface over. ESPN's opening week is
     * ONE week row spanning two Saturdays, so `where('week_id')` matches
     * both cards at once. Counting the week answered 19 lined games and lit
     * the row green, while 8/29 — the card actually in front of people, and
     * the one the rehearsal runs on — held seven.
     *
     * It fails in the safe-looking direction, which is why it survived: the
     * gate says GO on a number borrowed from a Saturday nobody is playing.
     */
    $this->travelTo('2026-08-26 16:00:00');

    [, $week] = splitPickemWeek();

    Game::query()->where('week_id', $week->id)->get()->each(fn (Game $game) => pickemOdd($game));

    $lines = preflight()['lines'];

    // Seven on 8/29, twelve on 9/5, nineteen in the week. Only one of those
    // three numbers is an answer to the question the row asks.
    expect($lines['detail'])->toContain('7 lined on Sat Aug 29')
        ->and($lines['detail'])->not->toContain('19')
        // Short of fifteen, but a Shotgun room still seats: that is a fact
        // about the opening Saturday, not a launch failure, so the row is
        // amber and says which shelves the card exempts.
        ->and($lines['status'])->toBe(PickemPreflight::WARN)
        ->and($lines['detail'])->toContain('exempt');
});

it('follows the card over the turnover, and goes green on a full board', function () {
    /*
     * Tuesday 9/1 is the flip's own morning AND the split boundary, so it is
     * the one day the two readings are guaranteed to disagree. The row has
     * to move with the lobby.
     */
    $this->travelTo('2026-08-26 16:00:00');

    [$season, $week] = splitPickemWeek();

    // Three more on 9/5 takes that card to fifteen — a full board — while
    // 8/29 is untouched at seven.
    foreach (range(1, 3) as $i) {
        pickemGame($season, $week, ['kickoff_at' => '2026-09-05 19:30:00']);
    }

    Game::query()->where('week_id', $week->id)->get()->each(fn (Game $game) => pickemOdd($game));

    expect(preflight()['lines']['detail'])->toContain('7 lined on Sat Aug 29');

    $this->travelTo('2026-09-01 16:00:00');
    Cadence::flush();

    $lines = preflight()['lines'];

    expect($lines['detail'])->toContain('15 lined on Sat Sep 5')
        ->and($lines['status'])->toBe(PickemPreflight::OK);
});

it('stays red only when the Saturday can seat no room at all', function () {
    /*
     * Red has to keep meaning something. Below the catalog's flex minimum
     * nothing can publish — no downsized Shotgun, no themed room — and that
     * IS a launch failure. Three lined games is that Saturday.
     */
    $this->travelTo('2026-09-02 16:00:00');

    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 3) as $i) {
        pickemOdd(pickemGame($season, $week, ['kickoff_at' => '2026-09-05 19:30:00']));
    }

    $lines = preflight()['lines'];

    expect($lines['status'])->toBe(PickemPreflight::FAIL)
        ->and($lines['detail'])->toContain('3 lined on Sat Sep 5')
        ->and($lines['detail'])->toContain('not enough for any room to publish')
        ->and($lines['remedy'])->toBe('cfb:games --tier=current --year=current');
});

it('never calls an empty shelf healthy — the rooms and flavors rows tell the lines story', function () {
    /*
     * Sat Sep 26, 2026: a full card, four lines. Every mode was exempt, so
     * rooms read "0 of 0 possible modes stocked" and flavors read "0 of 0
     * possible specialty rooms" — two greens beside a red for the same card,
     * on the Saturday somebody needed to see it (CFB-99).
     */
    $this->travelTo('2026-09-02 16:00:00');

    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 20) as $i) {
        $game = pickemGame($season, $week, ['kickoff_at' => '2026-09-05 19:30:00']);

        if ($i <= 4) {
            pickemOdd($game);
        }
    }

    $checks = preflight();

    expect($checks['rooms']['status'])->toBe(PickemPreflight::WARN)
        ->and($checks['rooms']['detail'])->toBe('No mode can be seated for Sat Sep 5 — only 4 lined games.')
        ->and($checks['rooms']['remedy'])->toBe('cfb:games --tier=current --year=current')
        // The specialty shelf never blocks, so WARN is its ceiling.
        ->and($checks['flavors']['status'])->toBe(PickemPreflight::WARN)
        ->and($checks['flavors']['detail'])->toBe('No specialty room can be seated for Sat Sep 5 — only 4 lined games.')
        // And the row that was already right stays right.
        ->and($checks['lines']['status'])->toBe(PickemPreflight::FAIL)
        ->and($checks['lines']['detail'])->toContain('4 lined on Sat Sep 5');
});

it('counts only the shelf in its fraction, and names a room still open for a flavor that has since rested', function () {
    /*
     * CFB-104. Sat Sep 26 in production: all ten specialty rooms were
     * stocked on the 23rd, CFB-100's take-up gate merged on the 24th, and
     * four of those flavors went to rest with their rooms already open. The
     * row read "10 of 6 possible specialty rooms stocked" — every open room
     * over the shelf. Same order here: stock first, then the history that
     * rests them.
     */
    [$week, $saturday, $seatable] = preflightSpecialtyCard();

    $this->artisan('pickem:open-lobbies')->assertSuccessful();

    $taken = $seatable->first();
    preflightTakeUp($week, $saturday, $taken);

    $offered = collect(LobbyCatalog::offeredFlavors($saturday));
    $onShelf = $seatable->filter(fn (LobbyFlavor $flavor) => $offered->contains($flavor));
    $rested = $seatable->reject(fn (LobbyFlavor $flavor) => $offered->contains($flavor));

    // The shape under test has to exist, or every assertion below is hollow.
    expect($onShelf)->toContain($taken)
        ->and($rested)->not->toBeEmpty();

    $flavors = preflight()['flavors'];

    expect($flavors['detail'])->toStartWith($onShelf->count().' of '.$onShelf->count().' possible specialty rooms stocked.')
        ->and($flavors['detail'])->toContain(' Resting but still open: '.$rested->map->label()->implode(', ').'.')
        // A reporting fix, not a verdict: everything the shelf offers is stocked.
        ->and($flavors['status'])->toBe(PickemPreflight::OK);
});

it('leaves the still-open clause out when nothing is open off the shelf, rather than printing a zero', function () {
    [$week, $saturday, $seatable] = preflightSpecialtyCard();

    // The history first this time, so the sweep only ever stocks the shelf.
    preflightTakeUp($week, $saturday, $seatable->first());

    $this->artisan('pickem:open-lobbies')->assertSuccessful();

    $flavors = preflight()['flavors'];

    expect($flavors['status'])->toBe(PickemPreflight::OK)
        // Flavors are resting, so that clause stays...
        ->and($flavors['detail'])->toContain('resting (no take-up in')
        // ...and the one about rooms left open is absent, not zero.
        ->and($flavors['detail'])->not->toContain('still open');
});

it('reports the flag as closed, and never resolves Pennant to find out', function () {
    User::factory()->create(['admin' => false]);

    $flag = preflight()['flag'];

    expect($flag['status'])->toBe(PickemPreflight::WARN)
        ->and($flag['detail'])->toContain('PICKEM_OPEN');

    /*
     * The report is a READ. Resolving the flag would PERSIST a features row
     * as a side effect of asking a question — which is why the check reads
     * config instead, and why this assertion is the point of the test.
     */
    expect(DB::table('features')->count())->toBe(0);
});

it('reports the flag as open once the config actually says so', function () {
    config(['cfb.pickem_open' => true]);

    expect(preflight()['flag']['status'])->toBe(PickemPreflight::OK)
        ->and(DB::table('features')->count())->toBe(0);
});

it('opens the real surfaces to a non-admin AND to a guest when the config is flipped', function () {
    /*
     * The config is not decoration on the flag — it IS the flag, and this is
     * the assertion that would fail if the two ever drifted apart.
     *
     * The GUEST half is the one that matters commercially. Pennant resolves a
     * signed-out visitor to a null scope, and /join/{CODE} bounces its whole
     * screen when this flag is inactive — so a flag that excluded the null
     * scope would send everybody who clicked a shared invite link to the
     * coming-soon page. Open means open. InviteTest holds the other end.
     */
    $ordinary = User::factory()->create(['admin' => false]);

    expect(Feature::for($ordinary)->active('pickem'))->toBeFalse()
        ->and(Feature::for(null)->active('pickem'))->toBeFalse();

    config(['cfb.pickem_open' => true]);

    // Asking the two questions above PERSISTED both answers — so this test
    // has to purge for the same reason launch does. Without it the flip
    // reaches neither of them and this assertion fails, which is precisely
    // the production failure the next test pins.
    $this->artisan('pennant:purge', ['features' => ['pickem']])->assertSuccessful();
    Feature::flushCache();

    expect(Feature::for($ordinary)->active('pickem'))->toBeTrue()
        ->and(Feature::for(null)->active('pickem'))->toBeTrue();
});

it('does NOT reach somebody whose value was already persisted — the flip landmine', function () {
    /*
     * Pennant's database driver stores every resolved value, so the closure
     * runs once per user and the answer is read from a row after that.
     * Flipping the config therefore reaches nobody who has already loaded a
     * page: they keep the false stored for them, and the launch silently does
     * nothing for exactly the people who were already here.
     *
     * This is pinned rather than fixed because it is Pennant working as
     * designed. The preflight's `stored` row is what says so out loud, and
     * pennant:purge is the remedy it prints.
     */
    $ordinary = User::factory()->create(['admin' => false]);

    expect(Feature::for($ordinary)->active('pickem'))->toBeFalse();

    config(['cfb.pickem_open' => true]);
    Feature::flushCache();

    expect(Feature::for($ordinary)->active('pickem'))->toBeFalse();

    // The preflight sees the stored row and names the command that clears it.
    $stored = preflight()['stored'];

    expect($stored['status'])->toBe(PickemPreflight::WARN)
        ->and($stored['remedy'])->toBe('pennant:purge pickem');

    $this->artisan('pennant:purge', ['features' => ['pickem']])->assertSuccessful();
    Feature::flushCache();

    // Checked BEFORE resolving again — asking re-persists, so the clean row
    // is only observable in the gap between the purge and the next read.
    expect(preflight()['stored']['status'])->toBe(PickemPreflight::OK);

    // And now the flip actually reaches them.
    expect(Feature::for($ordinary)->active('pickem'))->toBeTrue();
});

/**
 * Persist a `pickem` value the way Pennant's database driver does — the value
 * `json_encode`d, which is what makes `false` and "could not be read"
 * distinguishable at all.
 */
function storeFlagValue(mixed $value, string $scope): void
{
    DB::table(config('pennant.stores.database.table', 'features'))->insert([
        'name' => 'pickem',
        'scope' => $scope,
        'value' => is_string($value) ? $value : json_encode($value),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

describe('the stored-values row', function () {
    /*
     * IT MEASURES DISAGREEMENT, NOT PRESENCE. Warning on any row at all was
     * right for about an hour: after the flip the rows are SUPPOSED to exist
     * and supposed to be true, so the row warned permanently while nothing was
     * wrong — and a stored `false` under an OPEN flag, the one state it was
     * built to catch, read exactly the same as the all-clear.
     */
    it('reads OK when every stored value agrees with the flag', function () {
        config(['cfb.pickem_open' => true]);

        storeFlagValue(true, 'App\\Models\\User|1');
        storeFlagValue(true, 'App\\Models\\User|2');

        $stored = preflight()['stored'];

        expect($stored['status'])->toBe(PickemPreflight::OK)
            ->and($stored['detail'])->toContain('2 persisted')
            ->and($stored['remedy'])->toBeNull();
    });

    it('warns and counts when one stored value contradicts an OPEN flag', function () {
        // The landmine: a user silently locked out of the whole product while
        // every screen says the flag is open.
        config(['cfb.pickem_open' => true]);

        storeFlagValue(true, 'App\\Models\\User|1');
        storeFlagValue(false, 'App\\Models\\User|2');
        storeFlagValue(true, 'App\\Models\\User|3');

        $stored = preflight()['stored'];

        expect($stored['status'])->toBe(PickemPreflight::WARN)
            ->and($stored['detail'])->toContain('1 of 3')
            ->and($stored['detail'])->toContain('OPEN')
            ->and($stored['remedy'])->toBe('pennant:purge pickem');
    });

    it('warns the same way when the flag is closed and a true is stored', function () {
        // Symmetrical on purpose: the row compares against the config, not
        // against `true`, so it is a check rather than a launch checklist item.
        config(['cfb.pickem_open' => false]);

        storeFlagValue(true, 'App\\Models\\User|1');

        $stored = preflight()['stored'];

        expect($stored['status'])->toBe(PickemPreflight::WARN)
            ->and($stored['detail'])->toContain('closed');
    });

    it('calls an undecodable value no data, never a false', function () {
        /*
         * THE NON-NEGOTIABLE, in the one place it is easiest to break: a bare
         * `json_decode` answers `false` for both a stored false and a value it
         * could not read. Reading the second as the first would invent a
         * lockout; reading it as agreement would hide one. It is counted and
         * named as neither.
         */
        config(['cfb.pickem_open' => true]);

        storeFlagValue(true, 'App\\Models\\User|1');
        storeFlagValue('{not json', 'App\\Models\\User|2');

        $stored = preflight()['stored'];

        expect($stored['status'])->toBe(PickemPreflight::WARN)
            ->and($stored['detail'])->toContain('1 of 2 could not be read')
            ->and($stored['remedy'])->toBe('pennant:purge pickem');
    });

    it('still reads OK with nothing persisted at all', function () {
        // The early return that says a flip takes effect immediately, which
        // is the state before anybody has loaded a page.
        config(['cfb.pickem_open' => true]);

        $stored = preflight()['stored'];

        expect($stored['status'])->toBe(PickemPreflight::OK)
            ->and($stored['detail'])->toContain('None');
    });
});

it('holds the three sweeps that keep a live league honest', function () {
    // A flag flipped without these looks fine for a day and then quietly
    // stops publishing slates on the Tuesday nobody was watching.
    //
    // NOTE this only proves the CONSOLE path. Pest boots the console kernel
    // before the first test, so the schedule is already populated here and
    // this passed throughout the bug below.
    expect(preflight()['schedule']['status'])->toBe(PickemPreflight::OK);
});

it('finds the sweeps over HTTP, where the schedule starts out empty', function () {
    /*
     * THE BUG THIS EXISTS FOR. routes/console.php loads only when the CONSOLE
     * kernel bootstraps, so in an HTTP request `app(Schedule::class)` resolves
     * with no events at all — and a raw read of it concluded that all four
     * sweeps were unscheduled. Every admin page load showed a red launch gate
     * over a schedule that was entirely correct, a week before the flip.
     *
     * The empty case cannot occur naturally in Pest: the kernel is bootstrapped
     * before the first test, and `commandsLoaded` stops a second bootstrap()
     * from re-reading the file. So it is STAGED — an empty Schedule, plus a
     * kernel that populates it when asked to bootstrap, which is precisely
     * what happens on the HTTP path.
     */
    $schedule = new Schedule;
    app()->instance(Schedule::class, $schedule);

    $kernel = Mockery::mock(Kernel::class)->shouldIgnoreMissing();
    $kernel->shouldReceive('bootstrap')->once()->andReturnUsing(function () use ($schedule): void {
        foreach (['pickem:publish-slates', 'pickem:settle', 'pickem:open-lobbies', 'pickem:remind'] as $command) {
            $schedule->command($command)->weekly();
        }
    });
    app()->instance(Kernel::class, $kernel);

    expect(preflight()['schedule']['status'])->toBe(PickemPreflight::OK);
});

it('reports the league clock from Cadence, not from a hardcoded weekday', function () {
    // The founders' cycle: the card is available by Thursday, results turn
    // official Sunday. Moved off Tuesday end-of-day 2026-08-20.
    $settings = preflight()['settings'];

    expect($settings['status'])->toBe(PickemPreflight::OK)
        ->and($settings['detail'])->toContain('Thu')
        ->and($settings['detail'])->toContain('Sun');
});

it('exits non-zero while anything is blocking, and says not to flip', function () {
    $this->artisan('pickem:preflight')
        ->expectsOutputToContain('do not flip the flag yet')
        ->assertExitCode(1);
});

/**
 * Sat Sep 5 played out: sixteen lined games, all kicked, and the five
 * public rooms' slates for it settled.
 */
function preflightPlayedCard(): void
{
    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 16) as $i) {
        pickemOdd(pickemGame($season, $week, ['kickoff_at' => '2026-09-05 19:30:00']));
    }

    foreach (ContestMode::cases() as $mode) {
        $room = Group::factory()->room($week->id)->create();
        $contest = $room->contests()->create(['season_year' => 2026, 'mode' => $mode]);

        Slate::factory()->create([
            'contest_id' => $contest->id, 'week_id' => $week->id,
            'saturday' => '2026-09-05', 'status' => Slate::SETTLED, 'settled_at' => now(),
        ]);
    }
}

it('calls a played Saturday closed rather than warning that it cannot be seated', function (string $at) {
    /*
     * CFB-141: Cadence keeps Sunday and Monday on the Saturday just played,
     * so both shelf rows asked whether a finished card could still be
     * seated, and warned every Sunday and Monday of the season with a
     * remedy that could do nothing.
     */
    preflightPlayedCard();

    $this->travelTo($at);

    $checks = preflight();

    expect($checks['rooms']['status'])->toBe(PickemPreflight::OK)
        ->and($checks['rooms']['detail'])->toBe('Sat Sep 5 is played; the shelf turns over Tue Sep 8.')
        ->and($checks['rooms']['remedy'])->toBeNull()
        ->and($checks['flavors']['status'])->toBe(PickemPreflight::OK)
        ->and($checks['flavors']['detail'])->toBe('Sat Sep 5 is played; the shelf turns over Tue Sep 8.')
        ->and($checks['flavors']['remedy'])->toBeNull();
})->with([
    'Sunday' => '2026-09-06 16:00:00',
    'Monday' => '2026-09-07 16:00:00',
]);

it('names a private group that has no slate and cannot have one', function () {
    /*
     * CFB-170: the Woodshed had no Dec 5 slate and could not have one, and
     * the only trace was a log line. A group never downsizes, so the sweep
     * is right to publish nothing — but the operator has to be able to see
     * it without reading logs.
     */
    [, $thin, $stranded] = pickemContest(ContestMode::Woodshed);
    [, , $fits] = pickemContest(ContestMode::Classic);
    [$season, $week] = pickemSeasonWeek();

    $woodshed = $stranded->mode->engine($stranded->settings)->slateSize();
    $classic = $fits->mode->engine($fits->settings)->slateSize();

    // Enough for the smaller mode, not the larger one.
    expect($classic)->toBeLessThan($woodshed);

    foreach (range(1, $classic) as $i) {
        $game = pickemGame($season, $week);
        pickemOdd($game);
        $game->predictor()->create(['matchup_quality' => 90 - $i]);
    }

    $groups = preflight()['groups'];

    expect($groups['status'])->toBe(PickemPreflight::WARN)
        ->and($groups['detail'])->toBe("{$thin->name} cannot field Sat Sep 5 — {$classic} of {$woodshed} games.")
        ->and($groups['remedy'])->toBeNull();

    // Once the Woodshed is no longer waiting, nobody is named.
    Slate::factory()->create([
        'contest_id' => $stranded->id, 'week_id' => $week->id, 'status' => Slate::PUBLISHED,
    ]);

    $groups = preflight()['groups'];

    expect($groups['status'])->toBe(PickemPreflight::OK)
        ->and($groups['detail'])->toBe('1 group still building Sat Sep 5; every one can.');
});

it('closes the group row on a played Saturday', function () {
    preflightPlayedCard();
    pickemContest(ContestMode::Woodshed);

    $this->travelTo('2026-09-06 16:00:00');

    expect(preflight()['groups']['status'])->toBe(PickemPreflight::OK)
        ->and(preflight()['groups']['detail'])->toBe('Sat Sep 5 is played; the shelf turns over Tue Sep 8.');
});

it('keeps a Saturday open while any of its games is still to kick', function () {
    /*
     * Played means EVERY kickoff has passed. Mid-afternoon on the Saturday
     * itself, with the night games still ahead, the card is not closed.
     */
    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 20) as $i) {
        $game = pickemGame($season, $week, ['kickoff_at' => $i <= 10 ? '2026-09-05 16:00:00' : '2026-09-05 23:30:00']);

        if ($i <= 4) {
            pickemOdd($game);
        }
    }

    $this->travelTo('2026-09-05 20:00:00');

    $checks = preflight();

    expect($checks['rooms']['status'])->toBe(PickemPreflight::WARN)
        ->and($checks['rooms']['detail'])->toBe('No mode can be seated for Sat Sep 5 — only 4 lined games.')
        ->and($checks['flavors']['status'])->toBe(PickemPreflight::WARN);
});

it('still fails a stockable Saturday that has no rooms open for it', function () {
    // The closed-card exit must not swallow the red line it sits above.
    $this->travelTo('2026-09-03 16:00:00');

    preflightSpecialtyCard();

    $rooms = preflight()['rooms'];

    expect($rooms['status'])->toBe(PickemPreflight::FAIL)
        ->and($rooms['detail'])->toStartWith('No open room with a published slate for:')
        ->and($rooms['remedy'])->toBe('pickem:open-lobbies');
});
