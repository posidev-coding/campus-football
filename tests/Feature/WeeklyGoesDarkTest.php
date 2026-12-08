<?php

use App\Actions\SpawnPublicContest;
use App\Enums\ContestMode;
use App\Jobs\SpawnSuccessorRoom;
use App\Models\FeedRun;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Season;
use App\Models\Slate;
use App\Models\User;
use App\Models\Week;
use App\Support\Bowl;
use App\Support\PickemPreflight;
use App\Support\Voice;
use Livewire\Livewire;

/*
 * THE WEEKLY CADENCE GOES DARK IN THE POSTSEASON (bowl-pickem.md, slice 2).
 *
 * One gate for all of it: CfbCalendar::postseasonInView(). The sweeps read
 * it alone; the doors and the clubhouse card read it beside BOWL_OPEN,
 * through App\Support\Bowl. The fixtures turn the REAL predicate on rather
 * than mocking it: week 1 becomes the regular season's final week —
 * Army–Navy week, where phase() still reads Regular and the gate is already
 * open — and the control is the shared fixture as it stands, an ordinary
 * week with the season's last one still ahead, which must behave exactly
 * as before.
 */

/**
 * The shared pick'em season, with week 1 its final week ($final) — Army–Navy
 * week, where postseasonInView() opens while phase() still reads Regular —
 * or the fixture as it stands, with Army–Navy week months away (not).
 *
 * @return array{0: Season, 1: Week}
 */
function armyNavyWeek(bool $final = true): array
{
    [$season, $week] = pickemSeasonWeek();

    expect($season->start_date)->not->toBeNull();

    if ($final) {
        Week::query()->where('season_id', $season->id)->where('number', '>', $week->number)->delete();
    }

    return [$season, $week];
}

/** Enough lined, ranked Saturday games for any mode's standard slate. */
function stockDarkWeek(Season $season, Week $week, int $games = 16): void
{
    foreach (range(1, $games) as $i) {
        $game = pickemGame($season, $week);
        pickemOdd($game, ['spread' => $i % 2 === 0 ? -7.0 : -6.5]);
        $game->predictor()->create(['matchup_quality' => 95 - $i]);
    }
}

/** The postseason proper: phase() reads Postseason. */
function inThePostseason(): void
{
    pickemSeasonWeek();

    Season::factory()->create([
        'year' => 2026, 'type' => Season::POSTSEASON, 'name' => 'Postseason',
        'start_date' => '2026-12-13', 'end_date' => '2027-01-26',
    ]);

    test()->travelTo('2026-12-20 12:00:00');
}

describe('the deadline sweep', function () {
    it('publishes nothing while the postseason is in view, and records the dark tick', function () {
        [, , $contest] = pickemContest();
        [$season, $week] = armyNavyWeek();
        stockDarkWeek($season, $week, 12);

        // An hour past Thursday's noon deadline: the regular season would
        // publish the standard card right now (the control below).
        $this->travelTo('2026-09-03 17:00:00');

        $this->artisan('pickem:publish-slates')
            ->expectsOutputToContain('weekly slates are dark')
            ->assertSuccessful();

        $run = FeedRun::latestFor('publish-slates');

        expect(Slate::query()->where('contest_id', $contest->id)->count())->toBe(0)
            // Not a draft either: the sweep never reached the builder.
            ->and(Slate::query()->count())->toBe(0)
            ->and($run->status)->toBe(FeedRun::COMPLETE)
            ->and((int) $run->records)->toBe(0);
    });

    it('publishes the standard card exactly as before in an ordinary week', function () {
        [, , $contest] = pickemContest();
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week, 12);

        $this->travelTo('2026-09-03 17:00:00');

        $this->artisan('pickem:publish-slates')
            ->doesntExpectOutputToContain('dark')
            ->assertSuccessful();

        expect(Slate::query()->where('contest_id', $contest->id)->sole()->status)->toBe(Slate::PUBLISHED)
            ->and((int) FeedRun::latestFor('publish-slates')->records)->toBe(1);
    });
});

describe('the lobby', function () {
    it('opens no public room while the postseason is in view', function () {
        [$season, $week] = armyNavyWeek();
        stockDarkWeek($season, $week);

        $this->artisan('pickem:open-lobbies')
            ->expectsOutputToContain('no public rooms')
            ->assertSuccessful();

        expect(Group::query()->where('kind', Group::KIND_LOBBY)->count())->toBe(0)
            ->and(Slate::query()->count())->toBe(0)
            ->and(FeedRun::latestFor('open-lobbies')->status)->toBe(FeedRun::COMPLETE);
    });

    it('stocks the shelf exactly as before in an ordinary week', function () {
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week);

        $this->artisan('pickem:open-lobbies')->assertSuccessful();

        expect(Group::query()->where('kind', Group::KIND_LOBBY)->count())->toBeGreaterThan(0);
    });

    it('spawns no successor for a room that fills while the postseason is in view', function () {
        [$season, $week] = armyNavyWeek();
        stockDarkWeek($season, $week);

        // Provisioned directly: the action does not ask the calendar, so the
        // room exists to fill even though the sweep would not have opened it.
        $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);
        expect($room)->not->toBeNull();

        dispatch_sync(new SpawnSuccessorRoom($room->id));

        expect(Group::query()->where('kind', Group::KIND_LOBBY)->count())->toBe(1);
    });

    it('spawns the successor exactly as before in an ordinary week', function () {
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week);

        $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);

        dispatch_sync(new SpawnSuccessorRoom($room->id));

        expect(Group::query()->where('kind', Group::KIND_LOBBY)->count())->toBe(2);
    });
});

describe('the pick\'em doors', function () {
    it('sends a guest from /picks and /lobby to the bowl pick\'em', function (string $when) {
        config()->set('cfb.pickem_open', true);
        config()->set('cfb.bowl_open', true);

        match ($when) {
            'army-navy' => armyNavyWeek(),
            'postseason' => inThePostseason(),
        };

        $this->get(route('pickem.home'))->assertRedirect(Bowl::PATH);
        $this->get(route('pickem.lobby'))->assertRedirect(Bowl::PATH);
    })->with([
        'in Army–Navy week' => 'army-navy',
        'in the postseason proper' => 'postseason',
    ]);

    it('sends a member there before the economy starts, never as a permanent redirect', function () {
        config()->set('cfb.bowl_open', true);
        armyNavyWeek();
        $member = pickemAdmin();

        $picks = $this->actingAs($member)->get(route('pickem.home'));
        $lobby = $this->actingAs($member)->get(route('pickem.lobby'));

        $picks->assertRedirect(Bowl::PATH);
        $lobby->assertRedirect(Bowl::PATH);

        // A 301 is cached by the browser forever, and in January these
        // doors have to be themselves again.
        expect($picks->getStatusCode())->not->toBe(301)
            ->and($lobby->getStatusCode())->not->toBe(301)
            // mount() returned before EnterPicks: the visit paid nobody.
            ->and($member->fresh()->picks_first_seen_at)->toBeNull();
    });

    it('keeps both doors while BOWL_OPEN is off, even in the postseason', function () {
        config()->set('cfb.bowl_open', false);
        armyNavyWeek();
        $member = pickemAdmin();

        $this->actingAs($member)->get(route('pickem.home'))->assertOk();
        $this->actingAs($member)->get(route('pickem.lobby'))->assertOk();

        // The control for the economy assertion above: a real visit stamps.
        expect($member->fresh()->picks_first_seen_at)->not->toBeNull();
    });

    it('keeps both doors in an ordinary week, even with BOWL_OPEN on', function () {
        config()->set('cfb.bowl_open', true);
        armyNavyWeek(final: false);

        $this->actingAs(pickemAdmin())->get(route('pickem.home'))->assertOk();
        $this->actingAs(pickemAdmin())->get(route('pickem.lobby'))->assertOk();
    });
});

describe('the clubhouse', function () {
    it('gains one bowl card while the bowl pick\'em is open, and keeps its season', function () {
        config()->set('cfb.bowl_open', true);
        armyNavyWeek();
        [$commissioner, $group] = pickemContest();

        $html = $this->actingAs($commissioner)->get(route('pickem.group', $group))
            ->assertOk()
            ->getContent();

        expect(substr_count($html, 'data-bowl-door='))->toBe(1)
            ->and($html)->toContain('href="'.Bowl::PATH.'"')
            ->and($html)->toContain(e(Voice::line('group.bowl.door', for: $commissioner)))
            // The season is still there: the tab strip is untouched.
            ->and($html)->toContain('Standings');
    });

    it('carries no bowl card while BOWL_OPEN is off', function () {
        config()->set('cfb.bowl_open', false);
        armyNavyWeek();
        [$commissioner, $group] = pickemContest();

        $this->actingAs($commissioner)->get(route('pickem.group', $group))
            ->assertOk()
            ->assertDontSee('data-bowl-door', escape: false);
    });

    it('carries no bowl card in an ordinary week', function () {
        config()->set('cfb.bowl_open', true);
        armyNavyWeek(final: false);
        [$commissioner, $group] = pickemContest();

        $this->actingAs($commissioner)->get(route('pickem.group', $group))
            ->assertOk()
            ->assertDontSee('data-bowl-door', escape: false);
    });

    it('puts no bowl card in a public room', function () {
        config()->set('cfb.bowl_open', true);
        [$season, $week] = armyNavyWeek();
        stockDarkWeek($season, $week);

        $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);
        $player = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $room->id, 'user_id' => $player->id]);

        Livewire::actingAs($player)->test('group', ['group' => $room])
            ->assertOk()
            ->assertDontSeeHtml('data-bowl-door');
    });
});

describe('the preflight', function () {
    /** @return array<string, array{key: string, status: string, detail: string}> */
    function darkPreflight(): array
    {
        return collect(app(PickemPreflight::class)->checks())->keyBy('key')->all();
    }

    it('says the weekly rows are dark while the postseason is in view, instead of filing them red', function () {
        [$season, $week] = armyNavyWeek();
        stockDarkWeek($season, $week);
        pickemContest();

        $rows = darkPreflight();

        foreach (['rooms', 'flavors', 'groups', 'lines'] as $key) {
            expect($rows[$key]['status'])->toBe(PickemPreflight::OK, $key)
                ->and($rows[$key]['detail'])->toContain('Dark for the postseason');
        }

        // The rows that do not measure the weekly cadence still measure.
        expect($rows['calendar']['detail'])->not->toContain('Dark')
            ->and($rows['schedule']['detail'])->not->toContain('Dark');
    });

    it('still fails an unstocked shelf in an ordinary week', function () {
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week);
        pickemContest();

        $rows = darkPreflight();

        expect($rows['rooms']['status'])->toBe(PickemPreflight::FAIL)
            ->and($rows['rooms']['detail'])->not->toContain('Dark');
    });
});
