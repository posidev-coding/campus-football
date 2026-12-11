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
use App\Services\CfbCalendar;
use App\Support\Bowl;
use App\Support\Cadence;
use App\Support\PickemPreflight;
use App\Support\PickemPulse;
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
        endTheSeasonAt($week);
    }

    return [$season, $week];
}

/**
 * Make $week its season's final week from here on — for a test that needs
 * something built in an ordinary week (a public room: SpawnPublicContest
 * publishes through SlateFeasibility, which is dark in the postseason) and
 * then the gate opened over it. pickemSeasonWeek() restores the later week,
 * so call it after the last fixture that goes through there.
 */
function endTheSeasonAt(Week $week): void
{
    Week::query()->where('season_id', $week->season_id)->where('number', '>', $week->number)->delete();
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
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week);

        // Opened while the week was ordinary, then the gate opens over it:
        // the room is there to fill, and its successor must not follow.
        $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);
        expect($room)->not->toBeNull();

        endTheSeasonAt($week);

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
        [$season, $week] = armyNavyWeek(final: false);
        stockDarkWeek($season, $week);

        $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);
        expect($room)->not->toBeNull();
        endTheSeasonAt($week);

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

describe('the weekly build door', function () {
    /*
     * A Saturday that COULD seat the mode — sixteen lined games against
     * Classic's ten — so that in an ordinary week every surface offers the
     * door, and the only thing closing it in the postseason is the gate.
     *
     * @return array{0: User, 1: Group}
     */
    function buildableWeek(bool $final): array
    {
        [$season, $week] = armyNavyWeek($final);
        stockDarkWeek($season, $week);
        [$commissioner, $group] = pickemContest(ContestMode::Classic);

        Cadence::flush();
        PickemPulse::flush();

        return [$commissioner, $group];
    }

    it('takes the clubhouse door away and names the postseason, for the commissioner and the members', function () {
        config()->set('cfb.pickem_open', true);
        [$commissioner, $group] = buildableWeek(final: true);
        $member = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id]);

        $this->actingAs($commissioner)->get(route('pickem.group', $group))
            ->assertOk()
            ->assertSeeHtml('data-postseason-dark')
            ->assertSee(Voice::line('group.slate.postseason', for: $commissioner))
            ->assertDontSee(route('pickem.build', $group), escape: false)
            // Never a next Saturday under the dark state.
            ->assertDontSee('The next slate can go up');

        // A member is not told the commissioner is on the clock.
        $this->actingAs($member)->get(route('pickem.group', $group))
            ->assertOk()
            ->assertSeeHtml('data-postseason-dark')
            ->assertDontSee(Voice::line('group.slate.waiting', for: $member));
    });

    it('keeps the clubhouse door in an ordinary week', function () {
        [$commissioner, $group] = buildableWeek(final: false);

        $this->actingAs($commissioner)->get(route('pickem.group', $group))
            ->assertOk()
            ->assertSee(route('pickem.build', $group), escape: false)
            ->assertDontSeeHtml('data-postseason-dark');
    });

    it('refuses the wizard by URL before a draft is written', function () {
        [$commissioner, $group] = buildableWeek(final: true);

        $this->actingAs($commissioner)->get(route('pickem.build', $group))
            ->assertOk()
            ->assertSeeHtml('data-postseason-dark')
            ->assertDontSee('The next slate can go up');

        expect(Slate::query()->count())->toBe(0);
    });

    it('opens the wizard, and writes its draft, in an ordinary week', function () {
        [$commissioner, $group] = buildableWeek(final: false);

        $this->actingAs($commissioner)->get(route('pickem.build', $group))
            ->assertOk()
            ->assertDontSeeHtml('data-postseason-dark');

        expect(Slate::query()->where('status', Slate::DRAFT)->count())->toBe(1);
    });

    it('turns the My Picks card from a build door into the postseason fact', function () {
        [$commissioner] = buildableWeek(final: true);

        $this->actingAs($commissioner)->get(route('pickem.home'))
            ->assertOk()
            ->assertSeeHtml('data-postseason-dark')
            ->assertDontSee('Build the slate');
    });

    it('never shows the bowl house on My Picks, dark or otherwise: it was never weekly', function () {
        // Published while its games are ahead, then a Sunday inside the
        // postseason: the house slate is open for picks.
        bowlSlate([6]);
        [$house] = bowlHouse();
        $this->travelTo('2026-12-20 12:00:00');
        config(['cfb.pickem_open' => true]);

        $member = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $member->id]);

        expect(app(CfbCalendar::class)->postseasonInView())->toBeTrue();

        // Slice 5: a bowl-kind seat is not a private weekly group, so it has
        // no card at all here (Seats reads weekly groups only) — and so it
        // can never be called dark. It lives on /bowl.
        $this->actingAs($member)->get(route('pickem.home'))
            ->assertOk()
            ->assertDontSeeHtml('wire:key="play-'.$house->id.'"')
            ->assertDontSeeHtml('data-postseason-dark');
    });

    it('keeps the My Picks build door in an ordinary week', function () {
        [$commissioner] = buildableWeek(final: false);

        $this->actingAs($commissioner)->get(route('pickem.home'))
            ->assertOk()
            ->assertSee('Build the slate')
            ->assertDontSeeHtml('data-postseason-dark');
    });

    it('sends nobody through Home\'s build nudge in the postseason', function () {
        [$commissioner] = buildableWeek(final: true);

        expect(PickemPulse::nudge($commissioner)['key'] ?? null)->not->toBe('picks.next.build');
    });

    it('still nudges a commissioner to build in an ordinary week', function () {
        [$commissioner] = buildableWeek(final: false);

        expect(PickemPulse::nudge($commissioner)['key'])->toBe('picks.next.build');
    });
});
