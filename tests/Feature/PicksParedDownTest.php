<?php

use App\Actions\PublishSlate;
use App\Actions\SpawnPublicContest;
use App\Enums\ActivityArea;
use App\Enums\ContentRating;
use App\Enums\ContestMode;
use App\Models\Contest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Season;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use App\Models\Week;
use App\Support\Bowl;
use App\Support\Cadence;
use App\Support\HelpTopics;
use App\Support\Navigation;
use App\Support\PickemPulse;
use App\Support\Seats;
use App\Support\SlateFeasibility;
use App\Support\Voice;
use Livewire\Livewire;

/*
 * THE PICKS AREA, PARED DOWN (bowl-pickem.md, slice 9).
 *
 * Hide, never delete, on the two gates that already existed:
 *
 *   App\Support\Bowl::isOpen() — BOWL_OPEN and the postseason in view — for
 *   the doors and the navigation: the Picks tab is the bowl screen, the
 *   strip is gone, the hidden screens' old addresses land on /bowl, and
 *   Home, the group switcher, the tour, Account and the help topics stop
 *   offering the Lobby, a room, "start a group" and "how it works".
 *
 *   App\Support\SlateFeasibility::postseason() — the calendar alone — for
 *   the clubhouse, which becomes a record: final standings, played cards,
 *   the roster and the thread.
 *
 * Every surface is proven twice. Once with its gate ON, and once with it
 * OFF from BOTH sides — the postseason with BOWL_OPEN off, and an ordinary
 * week with BOWL_OPEN on — where it has to be exactly what it was before
 * this slice. The fixtures turn the real predicates on (a postseason season
 * row and a travelled clock, or the regular season's final week) rather
 * than mocking either one.
 */

/** Both gates on: the bowl pick'em open in the postseason proper. */
function paredBowlOpen(): void
{
    bowlSlate([6]);

    test()->travelTo('2026-12-20 12:00:00');
    config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
    Navigation::flush();

    expect(Bowl::isOpen())->toBeTrue()
        ->and(SlateFeasibility::postseason())->toBeTrue();
}

/** The calendar gate alone: the postseason, with BOWL_OPEN off. */
function paredPostseasonOnly(): void
{
    bowlPostseason();

    test()->travelTo('2026-12-20 12:00:00');
    config(['cfb.bowl_open' => false, 'cfb.pickem_open' => true]);
    Navigation::flush();

    expect(SlateFeasibility::postseason())->toBeTrue()
        ->and(Bowl::isOpen())->toBeFalse();
}

/** The switch alone: BOWL_OPEN on in an ordinary week of the regular season. */
function paredOrdinaryWeek(): void
{
    pickemSeasonWeek();

    config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
    Navigation::flush();

    expect(SlateFeasibility::postseason())->toBeFalse()
        ->and(Bowl::isOpen())->toBeFalse();
}

/** One of the two ways a gate is off, by name, for a dataset. */
function paredGateOff(string $how): void
{
    match ($how) {
        'postseason' => paredPostseasonOnly(),
        'ordinary' => paredOrdinaryWeek(),
    };
}

/**
 * Make $week the regular season's final week, which opens the postseason
 * gate over whatever was built in it. For the few fixtures that need
 * something only an ordinary week can make (a published weekly card, a
 * public room) and then the gate on top of it. Call after the last fixture
 * that goes through pickemSeasonWeek(), which restores the later week.
 */
function paredFinalWeek(Week $week): void
{
    Week::query()->where('season_id', $week->season_id)->where('number', '>', $week->number)->delete();

    expect(SlateFeasibility::postseason())->toBeTrue();
}

/** A verified member who is nobody's admin, so no answer rides the admin bypass. */
function paredMember(array $attributes = []): User
{
    return User::factory()->create(['admin' => false, ...$attributes]);
}

/**
 * A private weekly group with a season behind it: a commissioner, one
 * member, and one settled card per Saturday given.
 *
 * @param  array<string, array{0: int, 1: int}>  $cards  saturday => [commissioner's points, member's points]
 * @return array{0: User, 1: User, 2: Group, 3: Contest, 4: array<string, Slate>}
 */
function paredSeason(array $cards = ['2026-09-05' => [3, 10], '2026-09-12' => [20, 1]]): array
{
    [$commissioner, $group, $contest] = pickemContest(ContestMode::Classic);
    $member = paredMember(['handle' => 'shedhand']);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id]);

    [, $week] = pickemSeasonWeek();

    $slates = [];

    foreach ($cards as $saturday => [$mine, $theirs]) {
        $slate = Slate::factory()->create([
            'contest_id' => $contest->id, 'week_id' => $week->id, 'saturday' => $saturday,
            'status' => Slate::SETTLED, 'settled_at' => now(),
        ]);

        SlateEntry::factory()->create(['slate_id' => $slate->id, 'user_id' => $commissioner->id, 'final_points' => $mine, 'won' => $mine > $theirs]);
        SlateEntry::factory()->create(['slate_id' => $slate->id, 'user_id' => $member->id, 'final_points' => $theirs, 'won' => $theirs > $mine]);

        $slates[$saturday] = $slate;
    }

    return [$commissioner, $member, $group, $contest, $slates];
}

/** A public room on week 1's Saturday, spawned the way the sweep spawns one. */
function paredRoom(): Group
{
    [$season, $week] = pickemSeasonWeek();

    foreach (range(1, 16) as $i) {
        $game = pickemGame($season, $week);
        pickemOdd($game, ['spread' => $i % 2 === 0 ? -7.0 : -6.5]);
        $game->predictor()->create(['matchup_quality' => 95 - $i]);
    }

    $room = app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);

    expect($room)->not->toBeNull();

    return $room;
}

/**
 * Every Picks tab on the page — the bottom bar's and the desktop header's —
 * as where it points and whether it is lit.
 *
 * @return list<array{href: string|null, current: bool}>
 */
function paredPicksTabs(string $html): array
{
    preg_match_all('/<a\b[^>]*data-tour="picks"[^>]*>/s', $html, $tags);

    return array_map(fn (string $tag): array => [
        'href' => preg_match('/href="([^"]*)"/', $tag, $href) === 1 ? $href[1] : null,
        'current' => str_contains($tag, 'aria-current="page"'),
    ], $tags[0]);
}

/** The clubhouse's strip, as the stops it renders, in order. */
function paredStops(string $html): array
{
    preg_match_all('/wire:key="group-tab-([a-z]+)"/', $html, $stops);

    return $stops[1];
}

/** The Picks area exactly as Navigation built it before this slice. */
const PARED_PICKS_ROUTES = [
    'pickem.home', 'pickem.lobby', 'pickem.group', 'pickem.room', 'pickem.create',
    'pickem.build', 'pickem.join', 'pickem.leaderboard', 'pickem.history', 'pickem.how',
];

const PARED_PICKS_SECTIONS = [
    ['route' => 'pickem.home', 'label' => 'My Picks', 'routes' => ['pickem.home', 'pickem.group', 'pickem.room', 'pickem.create', 'pickem.build', 'pickem.join', 'pickem.talk', 'pickem.how']],
    ['route' => 'pickem.lobby', 'label' => 'Lobby'],
    ['route' => 'pickem.leaderboard', 'label' => 'Leaderboard'],
    ['route' => 'pickem.history', 'label' => 'History'],
];

/** The four screens that gained a redirect, by route name. */
dataset('hidden screens', [
    'the Leaderboard' => ['pickem.leaderboard'],
    'History' => ['pickem.history'],
    'How this works' => ['pickem.how'],
    'Start a group' => ['pickem.create'],
]);

dataset('either gate off', [
    'in the postseason with BOWL_OPEN off' => ['postseason'],
    'in an ordinary week with BOWL_OPEN on' => ['ordinary'],
]);

describe('the Picks navigation', function () {
    it('makes the Picks tab the bowl screen, with no strip, while the bowl pick\'em is open', function (bool $admin) {
        paredBowlOpen();
        $this->actingAs(User::factory()->create(['admin' => $admin]));
        Navigation::flush();

        $picks = collect(Navigation::areas())->firstWhere('key', 'picks');

        expect($picks['route'])->toBe('bowl')
            ->and(Navigation::href($picks))->toBe(route('bowl'))
            // The weekly screens stay in the area: a clubhouse keeps the tab lit.
            ->and($picks['routes'])->toBe([...PARED_PICKS_ROUTES, 'bowl', 'bowl.group'])
            // No chip, for an admin either: every one of them lands on /bowl.
            ->and($picks['sections'])->toBe([]);
    })->with(['a member' => false, 'an admin' => true]);

    it('lights the Picks tab on /bowl and on /bowl/{code}', function () {
        paredBowlOpen();
        [$house] = bowlHouse();
        $player = paredMember();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $player->id]);
        $bowlGroup = Group::factory()->bowlGroup()->create();

        foreach ([route('bowl'), route('bowl.group', $bowlGroup->code)] as $address) {
            $tabs = paredPicksTabs($this->actingAs($player)->get($address)->assertOk()->getContent());

            expect($tabs)->toHaveCount(2)
                ->and(array_column($tabs, 'current'))->toBe([true, true])
                ->and(array_column($tabs, 'href'))->toBe([route('bowl'), route('bowl')]);
        }
    });

    it('keeps the Picks tab lit on a clubhouse, pointing at the bowl screen, with no chip over it', function () {
        paredBowlOpen();
        [$commissioner, , $group] = paredSeason();

        $html = $this->actingAs($commissioner)->get(route('pickem.group', $group))->assertOk()->getContent();

        expect(array_column(paredPicksTabs($html), 'current'))->toBe([true, true])
            ->and(array_column(paredPicksTabs($html), 'href'))->toBe([route('bowl'), route('bowl')])
            ->and($html)->not->toContain('href="'.route('pickem.leaderboard').'"')
            ->and($html)->not->toContain('href="'.route('pickem.history').'"')
            ->and($html)->not->toContain('href="'.route('pickem.lobby').'"');
    });

    it('is the navigation it always was', function (string $how) {
        paredGateOff($how);
        $this->actingAs(paredMember());
        Navigation::flush();

        $picks = collect(Navigation::areas())->firstWhere('key', 'picks');

        expect($picks['route'])->toBe('pickem.home')
            ->and(Navigation::href($picks))->toBe(route('pickem.home'))
            ->and($picks['routes'])->toBe(PARED_PICKS_ROUTES)
            ->and($picks['sections'])->toBe(PARED_PICKS_SECTIONS);
    })->with('either gate off');

    it('lights no tab on /bowl before the opening, as it never has', function () {
        // An admin's rehearsal is the one render /bowl has with the gate off.
        // The slate is published before the clock passes its first kickoff.
        bowlSlate([6]);
        paredPostseasonOnly();

        $tabs = paredPicksTabs($this->actingAs(pickemAdmin())->get(route('bowl'))->assertOk()->getContent());

        expect($tabs)->toHaveCount(2)
            ->and(array_column($tabs, 'current'))->toBe([false, false])
            ->and(array_column($tabs, 'href'))->toBe([route('pickem.home'), route('pickem.home')]);
    });

    it('files a bowl view under Picks for the rollup only while it is open, signed in or not', function () {
        paredBowlOpen();

        // Nobody signed in: the console's rollup reads the same list.
        expect(ActivityArea::forRoute('bowl'))->toBe(ActivityArea::Picks)
            ->and(ActivityArea::forRoute('bowl.group'))->toBe(ActivityArea::Picks)
            ->and(ActivityArea::forRoute('pickem.group'))->toBe(ActivityArea::Picks);

        config(['cfb.bowl_open' => false]);
        Navigation::flush();

        // Closed, a bowl view is in no area, which is what it was before.
        expect(ActivityArea::forRoute('bowl'))->toBeNull()
            ->and(ActivityArea::forRoute('bowl.group'))->toBeNull()
            ->and(ActivityArea::forRoute('pickem.group'))->toBe(ActivityArea::Picks);
    });
});

describe('the old addresses', function () {
    it('sends a hidden screen to the bowl pick\'em, temporarily', function (string $route) {
        paredBowlOpen();

        $response = $this->actingAs(paredMember())->get(route($route));

        // Never a 404 and never a 301: in January this address is itself again.
        $response->assertRedirect(Bowl::PATH);
        expect($response->getStatusCode())->toBe(302);
    })->with('hidden screens');

    it('still asks a guest to sign in first', function (string $route) {
        paredBowlOpen();

        $this->get(route($route))->assertRedirect(route('login'));
    })->with('hidden screens');

    it('renders the screen itself', function (string $route, string $how) {
        paredGateOff($how);

        $this->actingAs(paredMember())->get(route($route))->assertOk();
    })->with('hidden screens')->with('either gate off');

    it('keeps the clubhouse at its address, and its standings and thread addresses with it', function () {
        paredBowlOpen();
        [$commissioner, , $group] = paredSeason();
        $this->actingAs($commissioner);

        // The season's thank-you mail links here (slice 7).
        $this->get(route('pickem.group', [$group, 'view' => 'standings']))
            ->assertOk()
            ->assertSee('Season');

        $this->get(route('pickem.group', $group))->assertOk();

        // The thread's old address is still the permanent hop it was, and
        // where it lands still opens the thread.
        $this->get(route('pickem.talk', $group))
            ->assertMovedPermanently()
            ->assertRedirect(route('pickem.group', [$group, 'view' => 'talk']));

        Livewire::test('group', ['group' => $group, 'view' => 'talk'])->assertSet('view', 'talk');
    });

    it('keeps a public room at its own address', function () {
        config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
        $room = paredRoom();
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);
        expect(Bowl::isOpen())->toBeTrue();

        $player = paredMember();
        GroupMember::factory()->create(['group_id' => $room->id, 'user_id' => $player->id]);

        $this->actingAs($player)->get(route('pickem.room', $room))->assertOk();
    });
});

describe('the clubhouse as a record', function () {
    it('opens on the final standings, with Slate, Invite, the mode brief and the cog put away', function () {
        // BOWL_OPEN is OFF here on purpose: the clubhouse reads the calendar
        // gate alone, so the season is a record whether or not the bowl
        // pick'em was ever switched on.
        paredPostseasonOnly();
        [$commissioner, , $group] = paredSeason();

        $html = $this->actingAs($commissioner)->get(route('pickem.group', $group))->assertOk()->getContent();

        expect(paredStops($html))->toBe(['standings', 'members', 'talk'])
            // Said once, at the head of the tab a bare visit opens to.
            ->and(substr_count($html, 'data-postseason-dark'))->toBe(1)
            ->and($html)->toContain(e(Voice::line('group.slate.postseason', for: $commissioner)))
            // The standings are what rendered under it.
            ->and($html)->toContain('data-you-strip')
            // The cog and its modal, the brief and its frame line, the invite.
            ->and($html)->not->toContain("Change the group's game")
            ->and($html)->not->toContain('Change the game')
            ->and($html)->not->toContain(e(Voice::line('group.private.frame', for: $commissioner)))
            ->and($html)->not->toContain('Invite someone you play with')
            ->and($html)->not->toContain(route('pickem.build', $group));
    });

    it('folds the Slate and Invite addresses to the standings, however they arrive', function () {
        paredPostseasonOnly();
        [$commissioner, , $group] = paredSeason();

        foreach (['slate', 'invite'] as $address) {
            Livewire::actingAs($commissioner)->test('group', ['group' => $group, 'view' => $address])
                ->assertSet('view', 'standings')
                ->assertSeeHtml('data-postseason-dark');
        }

        // And from a tab switch: a public property is whatever the browser sends.
        Livewire::actingAs($commissioner)->test('group', ['group' => $group])
            ->set('view', 'invite')->assertSet('view', 'standings')
            ->set('view', 'slate')->assertSet('view', 'standings')
            ->set('view', 'members')->assertSet('view', 'members')
            ->set('view', 'talk')->assertSet('view', 'talk')
            ->set('view', 'standings')->assertSet('view', 'standings');
    });

    it('drops the columns that can only read a dash, and keeps the season\'s numbers', function () {
        paredPostseasonOnly();
        [$commissioner, $member, $group] = paredSeason();

        $page = Livewire::actingAs($commissioner)->test('group', ['group' => $group]);

        // One win each; 23 points to 11.
        expect(array_column($page->instance()->youStrip['stats'], 'label'))->toBe(['Wins', 'Pts'])
            ->and(array_column($page->instance()->youStrip['stats'], 'value'))->toBe(['1', '23'])
            ->and($page->instance()->seasonStandings->map(fn (array $row) => [$row['user']->id, $row['cells']])->all())
            ->toBe([[$commissioner->id, [1, 23]], [$member->id, [1, 11]]]);

        $page->assertSeeHtml('data-you-strip')
            ->assertDontSee('Wk place')
            ->assertDontSee('Wk pts')
            // "This week" was the season table's third heading and the week
            // table's title: neither says it in a record.
            ->assertDontSee('This week');
    });

    it('opens the week table on the last card played, and still pages back', function () {
        paredPostseasonOnly();
        [$commissioner, $member, $group, , $cards] = paredSeason();
        [, $week] = pickemSeasonWeek();

        $page = Livewire::actingAs($commissioner)->test('group', ['group' => $group]);

        $last = Cadence::displayWeekLabel($week, $cards['2026-09-12']->saturday).' · Sep 12';
        $first = Cadence::displayWeekLabel($week, $cards['2026-09-05']->saturday).' · Sep 5';

        expect($page->instance()->shownCard?->id)->toBe($cards['2026-09-12']->id)
            ->and($page->instance()->shownTitle)->toBe($last)
            ->and($page->instance()->shownStandings->first()['user']->id)->toBe($commissioner->id);

        $page->assertSeeHtml('data-card-pager')->assertSee($last);

        $page->call('selectWeek', $cards['2026-09-05']->id);

        expect($page->instance()->shownTitle)->toBe($first)
            ->and($page->instance()->shownStandings->first()['user']->id)->toBe($member->id);

        // Back to the last one, which in a record is a card like any other.
        $page->call('selectWeek', $cards['2026-09-12']->id);

        expect($page->instance()->shownCard?->id)->toBe($cards['2026-09-12']->id)
            ->and($page->instance()->shownTitle)->toBe($last);
    });

    it('titles a one-card season by its own date, never "This week"', function () {
        // One card is on no pager, so the title has to come off the card.
        paredPostseasonOnly();
        [$commissioner, , $group, , $cards] = paredSeason(['2026-09-05' => [9, 2]]);
        [, $week] = pickemSeasonWeek();

        $title = Cadence::displayWeekLabel($week, $cards['2026-09-05']->saturday).' · Sep 5';

        Livewire::actingAs($commissioner)->test('group', ['group' => $group])
            ->assertDontSeeHtml('data-card-pager')
            ->assertSee($title)
            ->assertDontSee('This week');
    });

    it('says so plainly when no card was ever played', function () {
        paredPostseasonOnly();
        [$commissioner, $group] = pickemContest();

        $page = Livewire::actingAs($commissioner)->test('group', ['group' => $group])
            ->assertSet('view', 'standings')
            ->assertSeeHtml('data-postseason-dark')
            ->assertSee(Voice::line('group.season.empty', for: $commissioner));

        expect($page->instance()->shownCard)->toBeNull();
    });

    it('stays a full clubhouse while a card is still in play', function () {
        // Published in an ordinary week, then the gate opened over it: the
        // card is asked before the calendar, and a card in play wins.
        [$commissioner, $group, $contest] = pickemContest(ContestMode::Classic);
        app(PublishSlate::class)->handle($commissioner, pickemDraftSlate($contest));
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);

        $html = $this->actingAs($commissioner)->get(route('pickem.group', $group))->assertOk()->getContent();

        expect(paredStops($html))->toBe(['slate', 'standings', 'members', 'invite', 'talk'])
            ->and($html)->toContain("Change the group's game")
            ->and($html)->not->toContain('data-postseason-dark');
    });

    it('is the clubhouse it always was in an ordinary week', function () {
        paredOrdinaryWeek();
        [$commissioner, , $group] = paredSeason();

        $html = $this->actingAs($commissioner)->get(route('pickem.group', $group))->assertOk()->getContent();

        expect(paredStops($html))->toBe(['slate', 'standings', 'members', 'invite', 'talk'])
            // A bare visit is the pick surface, the brief over the build door.
            ->and($html)->toContain(e(Voice::line('group.private.frame', for: $commissioner)))
            ->and($html)->toContain(e(Voice::line('group.slate.build_prompt', for: $commissioner)))
            ->and($html)->toContain(route('pickem.build', $group))
            ->and($html)->toContain("Change the group's game")
            ->and($html)->toContain('Change the game')
            ->and($html)->not->toContain('data-postseason-dark');

        $page = Livewire::actingAs($commissioner)->test('group', ['group' => $group])
            ->assertSet('view', 'slate')
            ->set('view', 'invite')->assertSet('view', 'invite')
            ->assertSee('Invite someone you play with')
            ->set('view', 'standings')
            ->assertSee('Wk place')
            ->assertSee('Wk pts')
            ->assertSee('This week');

        expect(array_column($page->instance()->youStrip['stats'], 'label'))->toBe(['Wk place', 'Wk pts', 'Wins', 'Pts'])
            ->and($page->instance()->seasonStandings->first()['cells'])->toBe([1, 23, '—'])
            // No card in play, and no record either: the table opens on nothing.
            ->and($page->instance()->shownCard)->toBeNull()
            ->and($page->instance()->isRecord)->toBeFalse();
    });

    it('leaves a public room alone in the postseason', function () {
        // A room that has played out: no card on the current Saturday, in the
        // postseason. Only a private group becomes a record.
        paredPostseasonOnly();
        $room = Group::factory()->lobby()->create();
        Contest::factory()->create(['group_id' => $room->id]);
        $player = paredMember();
        GroupMember::factory()->create(['group_id' => $room->id, 'user_id' => $player->id]);

        $page = Livewire::actingAs($player)->test('group', ['group' => $room])
            ->assertSet('view', 'slate')
            ->assertDontSeeHtml('data-postseason-dark');

        expect(array_keys($page->instance()->tabs))->toBe(['slate', 'standings', 'members', 'talk'])
            ->and($page->instance()->isRecord)->toBeFalse();
    });
});

describe('the group switcher', function () {
    /** A member holding one of everything the menu lists: a group, a room, a table. */
    $seated = function (): array {
        $room = paredRoom();
        $member = paredMember();
        $group = Group::factory()->create(['name' => 'Rocky Top Regulars']);
        $table = Group::factory()->lobby()->create(['name' => 'The Open Table']);

        foreach ([$group, $room, $table] as $seat) {
            GroupMember::factory()->create(['group_id' => $seat->id, 'user_id' => $member->id]);
        }

        return [$member, $group, $room, $table];
    };

    // Called with ->call($this, ...): blade() is the test case's own.
    $menu = function (User $member, Group $current): string {
        return (string) $this->actingAs($member)->blade(
            '<x-group-switcher :seats="$seats" :current="$current" variant="hero" />',
            ['seats' => Seats::for($member), 'current' => $current],
        );
    };

    it('leads with the bowl pick\'em and lists only season-long groups while it is open', function () use ($seated, $menu) {
        config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
        [$member, $group, $room, $table] = $seated();
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);
        expect(Bowl::isOpen())->toBeTrue();

        $html = $menu->call($this, $member, $group);

        expect($html)->toContain('href="'.Bowl::PATH.'"')
            ->and($html)->toContain(e("Bowl Pick'em"))
            ->and($html)->toContain('Rocky Top Regulars')
            ->and($html)->toContain(route('pickem.group', $group))
            ->and($html)->not->toContain('All my groups and rooms')
            ->and($html)->not->toContain(route('pickem.home'))
            ->and($html)->not->toContain('Browse the Lobby')
            ->and($html)->not->toContain(route('pickem.lobby'))
            ->and($html)->not->toContain(e($room->name))
            ->and($html)->not->toContain(route('pickem.room', $room))
            ->and($html)->not->toContain('The Open Table')
            ->and($html)->not->toContain('Always open');
    });

    it('is the menu it always was with the switch off', function () use ($seated, $menu) {
        config(['cfb.bowl_open' => false, 'cfb.pickem_open' => true]);
        [$member, $group, $room] = $seated();
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);

        $html = $menu->call($this, $member, $group);

        expect($html)->toContain('All my groups and rooms')
            ->and($html)->toContain('href="'.route('pickem.home').'"')
            ->and($html)->toContain('Rocky Top Regulars')
            ->and($html)->toContain(e($room->name))
            ->and($html)->toContain(route('pickem.room', $room))
            ->and($html)->toContain('The Open Table')
            ->and($html)->toContain('Always open')
            ->and($html)->toContain('Browse the Lobby')
            ->and($html)->toContain('href="'.route('pickem.lobby').'"')
            ->and($html)->not->toContain('href="'.Bowl::PATH.'"');
    });

    it('is the menu it always was in an ordinary week', function () use ($seated, $menu) {
        config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
        [$member, $group, $room] = $seated();
        expect(Bowl::isOpen())->toBeFalse();

        $html = $menu->call($this, $member, $group);

        expect($html)->toContain('All my groups and rooms')
            ->and($html)->toContain(e($room->name))
            ->and($html)->toContain('Browse the Lobby')
            ->and($html)->not->toContain('href="'.Bowl::PATH.'"');
    });
});

describe('the bowl screen\'s Groups tab', function () {
    /** Seated in the bowl house and in one weekly group. */
    $player = function (): array {
        [$house] = bowlHouse();
        $user = paredMember();
        $group = Group::factory()->create(['name' => 'Rocky Top Regulars']);

        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);

        return [$user, $group];
    };

    it('offers each regular-season group one row, at the foot, named as the regular season', function () use ($player) {
        paredBowlOpen();
        [$user, $group] = $player();

        // A table the reader also sits at: a lobby is never a row here.
        $table = Group::factory()->lobby()->create(['name' => 'The Open Table']);
        GroupMember::factory()->create(['group_id' => $table->id, 'user_id' => $user->id]);

        $html = Livewire::actingAs($user)->test('bowl', ['view' => 'groups'])->assertOk()->html();

        expect(substr_count($html, 'data-bowl-season-group='))->toBe(1)
            ->and($html)->toContain('data-bowl-season-group="'.$group->id.'"')
            ->and($html)->toContain('href="'.route('pickem.group', $group).'"')
            ->and($html)->toContain('Rocky Top Regulars')
            ->and($html)->toContain(e(Voice::line('bowl.groups.season', for: $user)))
            ->and($html)->not->toContain('The Open Table')
            // At the foot: under the tab's own business, starting a Bowl Group.
            ->and(strpos($html, 'data-bowl-season'))->toBeGreaterThan(strpos($html, 'data-bowl-start'));
    });

    it('shows no row to a player with no weekly group', function () {
        paredBowlOpen();
        [$house] = bowlHouse();
        $user = paredMember();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

        Livewire::actingAs($user)->test('bowl', ['view' => 'groups'])
            ->assertSeeHtml('data-bowl-start')
            ->assertDontSeeHtml('data-bowl-season');
    });

    it('is the tab it always was before the opening, for the admin rehearsing on it', function () use ($player) {
        bowlSlate([6]);
        paredPostseasonOnly();
        [, $group] = $player();
        $admin = pickemAdmin();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $admin->id]);

        Livewire::actingAs($admin)->test('bowl', ['view' => 'groups'])
            ->assertSeeHtml('data-bowl-start')
            ->assertDontSeeHtml('data-bowl-season');
    });
});

describe('Home', function () {
    it('turns the pick\'em card into the bowl pick\'em\'s door, and the foot door to the League', function () {
        paredBowlOpen();
        $member = paredMember();

        $html = $this->actingAs($member)->get(route('home'))->assertOk()->getContent();

        expect(substr_count($html, 'data-bowl-teaser'))->toBe(1)
            ->and($html)->toContain("Bowl Pick'em")
            ->and($html)->toContain(e(Voice::line('home.pickem.bowl', for: $member)))
            ->and($html)->not->toContain(e(Voice::line('home.pickem.live', for: $member)))
            // No room to get into, so nothing wears the tour's room anchor
            // and the walk steps over that stop.
            ->and($html)->not->toContain('data-tour="room"')
            ->and($html)->not->toContain('Find a room')
            ->and($html)->not->toContain('href="'.route('pickem.lobby').'"')
            // The card itself goes to the bowl screen, not to My Picks.
            ->and($html)->toMatch('/<a\s+href="'.preg_quote(Bowl::PATH, '/').'"[^>]*data-bowl-teaser/s')
            ->and($html)->toContain('Standings and rankings');
    });

    it('leads the page with that door, drawn as one', function () {
        paredBowlOpen();

        // A guest: the sign-up callout, the tagline and GameDay are all under it.
        $html = $this->get(route('home'))->assertOk()->getContent();
        $door = substr($html, strrpos(substr($html, 0, strpos($html, 'data-bowl-teaser')), '<a'));
        $door = substr($door, 0, strpos($door, '</a>'));

        expect(strpos($html, 'data-bowl-teaser'))
            ->toBeLessThan(strpos($html, e(Voice::line('onboarding.guest.heading'))))
            ->toBeLessThan(strpos($html, 'Scores, stats and standings'))
            // The same band the bowl screen wears, not a dashed row built to look inert.
            ->and($door)->toContain('bg-zinc-900')
            ->not->toContain('border-dashed')
            // One link, one destination: nothing inside it is a second control.
            ->and(substr_count($door, '<a'))->toBe(1)
            ->and($door)->not->toContain('<button')
            ->toContain('>Live</span>')
            // Its own pill: Flux's light-mode green is dark type for a light page.
            ->not->toContain('data-flux-badge');

        // A member with a team: above the swiper too.
        $member = paredMember();

        $html = $this->actingAs($member)->get(route('home'))->assertOk()->getContent();

        expect(strpos($html, 'data-bowl-teaser'))->toBeLessThan(strpos($html, e(Voice::line('onboarding.member.heading', for: $member))));
    });

    it('is the bowl door for a guest too', function () {
        paredBowlOpen();
        config(['cfb.pickem_open' => false]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSeeHtml('data-bowl-teaser')
            ->assertSee('Live')
            ->assertDontSee('Coming soon');
    });

    it('puts the picks strip away, even over a weekly card that is still published', function () {
        // The strongest case: a card PickemPulse would list. Published in an
        // ordinary week, then the gate opened over it.
        config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
        [$commissioner, , $contest] = pickemContest(ContestMode::Classic);
        app(PublishSlate::class)->handle($commissioner, pickemDraftSlate($contest));
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);
        expect(Bowl::isOpen())->toBeTrue()
            ->and(PickemPulse::cards($commissioner))->toHaveCount(1);

        $this->actingAs($commissioner)->get(route('home'))
            ->assertOk()
            ->assertDontSee('Your picks')
            ->assertDontSee('All your picks')
            ->assertSeeHtml('data-bowl-teaser');
    });

    it('is the Home it always was', function (string $how) {
        paredGateOff($how);
        $member = paredMember();

        $html = $this->actingAs($member)->get(route('home'))->assertOk()->getContent();

        expect($html)->not->toContain('data-bowl-teaser')
            ->and($html)->not->toContain("Bowl Pick'em")
            // In its own slot, under the member's callout, dashed as ever.
            ->and(preg_match('/<a\s+href="'.preg_quote(route('pickem.home'), '/').'"[^>]*border-dashed/s', $html, $teaser, PREG_OFFSET_CAPTURE))->toBe(1)
            ->and($teaser[0][1])->toBeGreaterThan(strpos($html, e(Voice::line('onboarding.member.heading', for: $member))))
            // The teaser, its Live badge, its line and its tour anchor.
            ->and($html)->toContain('href="'.route('pickem.home').'"')
            ->and($html)->toContain(e(Voice::line('home.pickem.live', for: $member)))
            ->and($html)->toContain('data-tour="room"')
            // And the foot door is the Lobby's.
            ->and($html)->toContain('Find a room')
            ->and($html)->toContain('href="'.route('pickem.lobby').'"')
            ->and($html)->not->toContain('Standings and rankings');
    })->with('either gate off');

    it('keeps the picks strip with the switch off, in the same final week', function () {
        config(['cfb.bowl_open' => false, 'cfb.pickem_open' => true]);
        [$commissioner, $group, $contest] = pickemContest(ContestMode::Classic);
        app(PublishSlate::class)->handle($commissioner, pickemDraftSlate($contest));
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);

        $this->actingAs($commissioner)->get(route('home'))
            ->assertOk()
            ->assertSee('Your picks')
            ->assertSee($group->name)
            ->assertSee('All your picks')
            ->assertSee('data-tour="room"', escape: false);
    });
});

describe('the next-up nudge', function () {
    /** A commissioner alone in a group made today: the "send the invite" rung's reader. */
    $thin = function (): User {
        [$commissioner] = pickemContest();

        return $commissioner;
    };

    it('stops asking a commissioner to send the invite in the postseason', function () use ($thin) {
        // A bowl on the calendar, so the pulse resolves a week and reaches
        // the rung: without one it is silent for want of a week, and this
        // would pass whether or not the rung was gated.
        bowlSlate([6]);
        paredPostseasonOnly();
        $commissioner = $thin();

        expect(PickemPulse::nudge($commissioner))->toBeNull();
    });

    it('still asks in an ordinary week', function () use ($thin) {
        paredOrdinaryWeek();
        $commissioner = $thin();
        [$season, $week] = pickemSeasonWeek();
        pickemGame($season, $week);

        // Past Thursday's slate deadline, so the build rung above it is shut
        // and this one is what the ladder reaches.
        $this->travelTo('2026-09-03 20:00:00');
        Cadence::flush();
        PickemPulse::flush();

        expect(PickemPulse::nudge($commissioner)['key'] ?? null)->toBe('picks.next.invite');
    });

    it('stops pointing a seatless reader at the Lobby while the bowl pick\'em is open', function () {
        config(['cfb.bowl_open' => true, 'cfb.pickem_open' => true]);
        paredRoom();
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);
        expect(Bowl::isOpen())->toBeTrue();

        expect(PickemPulse::nudge(paredMember()))->toBeNull();
    });

    it('still points them there with the switch off, over the same open room', function () {
        config(['cfb.bowl_open' => false, 'cfb.pickem_open' => true]);
        paredRoom();
        [, $week] = pickemSeasonWeek();
        paredFinalWeek($week);

        $nudge = PickemPulse::nudge(paredMember());

        expect($nudge['key'] ?? null)->toBe('picks.next.join')
            ->and($nudge['href'] ?? null)->toBe(route('pickem.lobby'));
    });
});

describe('the tour', function () {
    it('describes the bowl pick\'em at the Picks stop while it is open', function () {
        paredBowlOpen();
        $reader = paredMember();

        Livewire::actingAs($reader)->test('tour')
            ->assertSee(Voice::line('tour.picks_bowl.heading', for: $reader))
            ->assertSee(Voice::line('tour.picks_bowl.body', for: $reader))
            ->assertDontSee(Voice::line('tour.picks_live.heading', for: $reader))
            ->assertDontSee(Voice::line('tour.picks_live.body', for: $reader));
    });

    it('says what it always said at that stop', function (string $how) {
        paredGateOff($how);
        $reader = paredMember();

        Livewire::actingAs($reader)->test('tour')
            ->assertSee(Voice::line('tour.picks_live.heading', for: $reader))
            ->assertSee(Voice::line('tour.picks_live.body', for: $reader))
            ->assertDontSee(Voice::line('tour.picks_bowl.heading', for: $reader))
            ->assertDontSee(Voice::line('tour.picks_bowl.body', for: $reader));
    })->with('either gate off');
});

describe('Account', function () {
    it('puts the Picks tour\'s replay away while the bowl pick\'em is open', function () {
        paredBowlOpen();

        Livewire::actingAs(paredMember())->test('account')
            ->assertSee('Replay the tour')
            ->assertDontSee('Replay the Picks tour');
    });

    it('offers the replay as it always did', function (string $how) {
        paredGateOff($how);

        Livewire::actingAs(paredMember())->test('account')
            ->assertSee('Replay the tour')
            ->assertSee('Replay the Picks tour')
            ->assertSeeHtml('href="'.route('pickem.home', ['tour' => 1]).'"');
    })->with('either gate off');
});

describe('the help topics', function () {
    it('withholds the seven put-away doors from every reader of the list', function () {
        paredBowlOpen();
        $reader = paredMember();

        $withheld = ['picks.lock_wager', 'picks.tallboy', 'picks.scoring', 'groups.create', 'lobby.rooms', 'lobby.cost', 'wallet.tallboys'];

        expect(HelpTopics::BOWL_WITHHELD)->toEqualCanonicalizing($withheld)
            // The schema enum, the prompt, the examples and the resolver.
            ->and(array_intersect(HelpTopics::keys(), $withheld))->toBe([])
            ->and(HelpTopics::keys())->toHaveCount(count(HelpTopics::TOPICS) - 7)
            ->and(array_column(HelpTopics::examples(), 'topic'))->toBe(['picks.lock', 'groups.join']);

        foreach ($withheld as $key) {
            expect(HelpTopics::vocabulary())->not->toContain("`{$key}`")
                ->and(HelpTopics::answer($key, $reader))->toBeNull();
        }

        // One list feeds both ends: a line in the prompt for every key in the enum.
        expect(substr_count(HelpTopics::vocabulary(), "\n") + 1)->toBe(count(HelpTopics::keys()));

        // What stays still answers.
        expect(HelpTopics::answer('picks.lock', $reader)['title'] ?? null)->toBe('When picks lock')
            ->and(HelpTopics::answer('account.tours', $reader))->not->toBeNull();
    });

    it('answers an example by its place in the shorter list', function () {
        config()->set('cfb.ai_enabled', true);
        config()->set('cfb.ai_help', true);
        paredBowlOpen();

        $page = Livewire::actingAs(pickemAdmin())->test('help-sheet')
            ->assertSee('When do my picks lock?')
            ->assertSee('How do I join a group?')
            ->assertDontSee('What does a room cost?')
            ->call('askExample', 1);

        expect($page->get('answer')['topic'] ?? null)->toBe('groups.join');

        // The third place is empty now, and an empty place asks nothing.
        $page->call('askExample', 2);

        expect($page->get('answer')['topic'] ?? null)->toBe('groups.join');
    });

    it('offers every topic, as it always did', function (string $how) {
        paredGateOff($how);
        $reader = paredMember();

        expect(HelpTopics::offered())->toBe(HelpTopics::TOPICS)
            ->and(HelpTopics::keys())->toBe(array_keys(HelpTopics::TOPICS))
            ->and(HelpTopics::examples())->toBe(HelpTopics::EXAMPLES)
            ->and(substr_count(HelpTopics::vocabulary(), "\n") + 1)->toBe(count(HelpTopics::TOPICS));

        foreach (HelpTopics::BOWL_WITHHELD as $key) {
            expect(HelpTopics::vocabulary())->toContain("`{$key}`")
                ->and(HelpTopics::answer($key, $reader))->not->toBeNull();
        }
    })->with('either gate off');
});

describe('the new lines', function () {
    it('are written in all three registers, each its own sentence', function (string $key) {
        $lines = (new ReflectionClass(Voice::class))->getConstant('LINES');

        expect($lines)->toHaveKey($key)
            ->and(array_keys($lines[$key]))->toBe(['pg', 'pg13', 'r'])
            ->and(array_unique($lines[$key]))->toHaveCount(3);

        foreach (ContentRating::cases() as $rating) {
            $line = Voice::line($key, for: User::factory()->make(['content_rating' => $rating]));

            expect($line)->toBe($lines[$key][$rating->value])
                ->and($line)->not->toBe('')
                // The vocabulary law, and the one school this audience never reads.
                ->and($line)->not->toMatch('/\bboards?\b|\bfloors?\b|georgia/i')
                // No token left standing: none of these takes a replacement.
                ->and($line)->not->toMatch('/:[a-z_]+/');
        }
    })->with([
        'bowl.groups.season',
        'home.pickem.bowl',
        'tour.picks_bowl.heading',
        'tour.picks_bowl.body',
    ]);

    it('names the regular season on the bowl screen\'s row, in every register', function () {
        foreach (ContentRating::cases() as $rating) {
            expect(Voice::line('bowl.groups.season', for: User::factory()->make(['content_rating' => $rating])))
                ->toContain('regular-season');
        }
    });
});
