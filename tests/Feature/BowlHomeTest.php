<?php

use App\Enums\ContentRating;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use App\Support\Voice;
use Livewire\Livewire;

/*
 * Home while the bowl pick'em is open (bowl-season-refresh.md, checkpoint 3).
 * The clock is bowlScreen()'s: Dec 13, two days before the first kickoff, with
 * one game a day from Dec 15.
 */

/** @return list<SlateGame> in kickoff order */
function homeGames(Slate $slate): array
{
    return $slate->games->sortBy('position')->values()->all();
}

/** A reader in the plain register, seated. */
function homePlayer(array $attributes = [], ?string $joined = null): User
{
    return bowlScreenPlayer(['content_rating' => ContentRating::Pg, ...$attributes], $joined);
}

function homePick(User $user, SlateGame $slateGame, ?string $result = null, int $points = 2): Pick
{
    SlateEntry::query()->firstOrCreate(['slate_id' => $slateGame->slate_id, 'user_id' => $user->id]);

    return Pick::factory()->create([
        'user_id' => $user->id,
        'slate_game_id' => $slateGame->id,
        'picked_team_id' => $slateGame->game->home_team_id,
        'result' => $result,
        'points' => $result === null ? null : ($result === Pick::WIN ? $points : 0),
    ]);
}

function homeFinal(SlateGame $slateGame): void
{
    $slateGame->game->update(['kickoff_at' => now()->subDay(), 'status' => 'post', 'completed' => true, 'home_score' => 24, 'away_score' => 10]);
}

function homeLive(SlateGame $slateGame): void
{
    $slateGame->game->update(['kickoff_at' => now()->subHour(), 'status' => 'in', 'completed' => false, 'home_score' => 7, 'away_score' => 3]);
}

/** @return list<int> the slate games drawn as cards, top down */
function homeCards(string $html): array
{
    preg_match_all('/data-bowl-game="(\d+)"/', $html, $found);

    return array_map(intval(...), $found[1]);
}

function homeExpect(User $user, string $state, string $line, string $button, string $href): void
{
    Livewire::actingAs($user)->test('bowl-home')
        ->assertOk()
        ->assertSeeHtml('data-bowl-headline="'.$state.'"')
        ->assertSee($line)
        ->assertSeeHtmlInOrder(['href="'.$href.'"', 'data-bowl-action', $button]);
}

describe('the one headline and its one button', function () {
    it('says nothing is picked', function () {
        bowlScreen([6, 6, 6]);

        homeExpect(homePlayer(), 'none', '3 games. None picked.', 'Make your picks', route('bowl'));
    });

    it('counts what is lit and what is left', function () {
        [$first] = homeGames(bowlScreen([6, 6, 6]));
        $me = homePlayer();
        homePick($me, $first);

        homeExpect($me, 'some', '1 lit. 2 to go.', 'Keep picking', route('bowl'));
    });

    it('leaves a game with no teams out of the count, as the pick list does', function () {
        [$first, $tbd] = homeGames(bowlScreen([6, 6, 6]));
        $tbd->game->update(['home_team_id' => null]);
        $me = homePlayer();
        homePick($me, $first);

        homeExpect($me, 'some', '1 lit. 1 to go.', 'Keep picking', route('bowl'));
    });

    it('never shows two totals: the games waiting on teams are explained beside the count', function () {
        [$first, , $tbd, $other] = homeGames(bowlScreen([6, 6, 6, 6]));
        $me = homePlayer();

        // Every game has its teams: there is nothing to explain.
        Livewire::actingAs($me)->test('bowl-home')->assertDontSee('once teams are set');

        collect([$tbd, $other])->each(fn (SlateGame $slateGame) => $slateGame->game->update(['home_team_id' => null]));

        $page = Livewire::actingAs($me)->test('bowl-home')
            ->assertSee('2 games. None picked.')
            ->assertSee('2 more once teams are set')
            ->assertSee('See every game')
            ->assertDontSee('4 games');

        // A tap changes the count and never this, so nothing under it moves.
        $page->call('pick', $first->id, $first->game->home_team_id)
            ->assertSee('1 lit. 1 to go.')
            ->assertSee('2 more once teams are set');
    });

    it('turns to the reader\'s people once everything is lit', function () {
        $slate = bowlScreen([6, 6]);
        $me = homePlayer();
        collect(homeGames($slate))->each(fn (SlateGame $slateGame) => homePick($me, $slateGame));

        homeExpect($me, 'all', 'All 2 lit.', 'Invite your people', '#bowl-people');
        Livewire::actingAs($me)->test('bowl-home')->assertSeeHtml('id="bowl-people"');
    });

    it('says a game is on over everything else', function () {
        [$final, $live] = homeGames(bowlScreen([6, 6, 6]));
        homeFinal($final);
        homeLive($live);
        $me = homePlayer();
        homePick($me, $final, Pick::WIN);

        homeExpect($me, 'live', '1 game on right now.', 'Follow along', route('bowl'));
    });

    it('is a record and a place once results are in and games are open', function () {
        [$one, $two, $three] = homeGames(bowlScreen([6, 6, 6, 6]));
        $me = homePlayer();
        $better = homePlayer(['first_name' => 'Dana']);
        collect([$one, $two, $three])->each(homeFinal(...));
        homePick($me, $one, Pick::WIN);
        homePick($me, $two, Pick::WIN);
        homePick($me, $three, Pick::LOSS);
        collect([$one, $two, $three])->each(fn (SlateGame $slateGame) => homePick($better, $slateGame, Pick::WIN));

        homeExpect($me, 'results', '2-1. 2nd of 2.', 'Pick the next games', route('bowl'));
        Livewire::actingAs($me)->test('bowl-home')->assertSee('0 of 1 picked · Next kickoff Friday, 5:30pm ET');
    });

    it('sends a reader with nothing left to pick to the standings', function (bool $pickedTheRest) {
        [$one, $two] = homeGames(bowlScreen([6, 6]));
        homeFinal($one);
        $me = homePlayer();
        homePick($me, $one, Pick::WIN);
        $pickedTheRest ? homePick($me, $two) : $two->game->update(['home_team_id' => null]);

        // A field of one has no place to state.
        homeExpect($me, 'idle', '1-0.', 'See the standings', route('bowl.standings'));
        Livewire::actingAs($me)->test('bowl-home')->assertDontSee('1st of 1');
    })->with(['the rest is picked' => true, 'the rest has no teams' => false]);

    it('never makes a record out of an ungraded final', function () {
        [$one] = homeGames(bowlScreen([6, 6]));
        homeFinal($one);
        $me = homePlayer();
        homePick($me, $one);

        homeExpect($me, 'none', '1 game. None picked.', 'Make your picks', route('bowl'));
    });

    it('does not count a push as a loss', function () {
        [$one, $two] = homeGames(bowlScreen([6, 6, 6]));
        homeFinal($one);
        homeFinal($two);
        $me = homePlayer();
        homePick($me, $one, Pick::WIN);
        homePick($me, $two, Pick::PUSH);

        homeExpect($me, 'results', '1-0.', 'Pick the next games', route('bowl'));
    });

    it('says the next kickoff in Eastern time, and none when there is none', function () {
        $slate = bowlScreen([6]);
        $me = homePlayer();

        Livewire::actingAs($me)->test('bowl-home')->assertSee('First kickoff Tuesday, 5:30pm ET');

        homeFinal($slate->games->first());

        Livewire::actingAs($me)->test('bowl-home')->assertSeeHtml('data-bowl-headline="idle"')->assertDontSeeHtml('data-bowl-under');
    });

    it('opens every register with the same plain fact', function (ContentRating $rating) {
        $me = User::factory()->make(['content_rating' => $rating]);

        expect(Voice::line('bowl.home.none', ['games' => '37 games'], $me))->toStartWith('37 games. None picked.')
            ->and(Voice::line('bowl.home.some', ['lit' => '12', 'left' => '25'], $me))->toStartWith('12 lit. 25 to go.')
            ->and(Voice::line('bowl.home.all', ['all' => 'All 37'], $me))->toStartWith('All 37 lit.')
            ->and(Voice::line('bowl.home.live', ['games' => '2 games'], $me))->toStartWith('2 games on right now.')
            ->and(Voice::line('bowl.home.results', ['standing' => '11-3. 3rd of 24.'], $me))->toStartWith('11-3. 3rd of 24.')
            ->and(Voice::line('bowl.home.idle', ['standing' => '11-3. 3rd of 24.'], $me))->toStartWith('11-3. 3rd of 24.')
            ->and(Voice::line('bowl.home.groups', for: $me))->not->toBe('');
    })->with(ContentRating::cases());
});

describe('up next', function () {
    it('offers three games, live ones first, then the ones still to pick', function () {
        [$picked, $tbd, $live, $a, $b] = homeGames(bowlScreen([6, 6, 6, 6, 6, 6]));
        $tbd->game->update(['home_team_id' => null]);
        homeLive($live);
        $me = homePlayer();
        homePick($me, $picked);

        expect(homeCards(Livewire::actingAs($me)->test('bowl-home')->html()))->toBe([$live->id, $a->id, $b->id]);
    });

    it('fills up with picked games when nothing is left', function () {
        [$one, $two] = homeGames(bowlScreen([6, 6]));
        $me = homePlayer();
        homePick($me, $one);

        expect(homeCards(Livewire::actingAs($me)->test('bowl-home')->html()))->toBe([$two->id, $one->id]);
    });

    it('saves a tap, lights its bulb and moves nothing', function () {
        [$one, $two, $three] = homeGames(bowlScreen([6, 6, 6, 6]));
        $me = homePlayer();

        $home = Livewire::actingAs($me)->test('bowl-home');
        expect(substr_count($home->html(), 'data-light="picked"'))->toBe(0);

        $home->call('pick', $one->id, $one->game->home_team_id)
            ->assertSee('1 lit. 3 to go.')
            ->assertSeeHtml('data-light="picked"');

        expect(homeCards($home->html()))->toBe([$one->id, $two->id, $three->id])
            ->and($me->fresh()->id)->toBe(Pick::query()->where('slate_game_id', $one->id)->sole()->user_id);

        // A kickoff in the middle of the visit moves nothing either.
        homeLive($three);
        expect(homeCards($home->refresh()->html()))->toBe([$one->id, $two->id, $three->id]);
    });

    it('seats nobody for reading, and seats them on the first pick', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $member = User::factory()->create();

        $home = Livewire::actingAs($member)->test('bowl-home');
        expect(Bowl::seatOf($member))->toBeNull();

        $home->call('pick', $slateGame->id, $slateGame->game->home_team_id);
        expect(Bowl::seatOf($member))->not->toBeNull()
            ->and(Pick::query()->where('user_id', $member->id)->count())->toBe(1);
    });

    it('refuses a pick on a kicked game and says so on the card', function () {
        $slateGame = bowlScreen([6])->games->first();
        $home = Livewire::actingAs($me = homePlayer())->test('bowl-home');
        homeLive($slateGame);

        $home->call('pick', $slateGame->id, $slateGame->game->home_team_id)
            ->assertSee(Voice::line('bowl.pick.locked', for: $me));
        expect(Pick::query()->count())->toBe(0);
    });
});

describe('the confirmation band', function () {
    it('names the deadline inside the window', function () {
        bowlScreen([6]);
        $me = homePlayer(['email_verified_at' => null], '2026-12-13 10:00:00');

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSeeHtml('data-bowl-confirm="window"')
            ->assertSeeHtml('tap(slateGameId');
    });

    it('says picks are on hold past it, and takes none', function () {
        bowlScreen([6]);
        $me = homePlayer(['email_verified_at' => null], '2026-12-01 10:00:00');

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSeeHtml('data-bowl-confirm="lapsed"')
            ->assertDontSeeHtml('tap(slateGameId');
    });

    it('is not there for a confirmed reader, who is told once that it worked', function () {
        bowlScreen([6]);
        $me = homePlayer();

        $this->actingAs($me)->get(route('home'))->assertOk()
            ->assertDontSeeHtml('data-bowl-confirm=')
            ->assertDontSeeHtml('data-bowl-verified>');

        $this->withSession(['verify.moment' => true])->get(route('home'))->assertOk()
            ->assertSeeHtml('data-bowl-verified>')
            ->assertSee(Voice::line('verify.celebration.bowl', for: $me));
    });
});

describe('the standings and the groups', function () {
    it('prints no order before the first final', function () {
        [$one] = homeGames(bowlScreen([6, 6]));
        $me = homePlayer();
        homePick($me, $one);

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSee('1 player in')
            ->assertSeeHtml('data-bowl-standings-waiting')
            ->assertDontSeeHtml('data-bowl-row');
    });

    it('lists the top three and the reader under them', function () {
        [$one] = homeGames(bowlScreen([6, 6]));
        homeFinal($one);
        $rivals = collect(['Ann', 'Bea', 'Cal', 'Dee'])->map(fn (string $name) => homePlayer(['first_name' => $name]));
        $rivals->each(fn (User $rival, int $i) => homePick($rival, $one, Pick::WIN, 9 - $i));
        $me = homePlayer();
        homePick($me, $one, Pick::LOSS);

        $html = Livewire::actingAs($me)->test('bowl-home')->html();
        preg_match_all('/data-bowl-row="(\d+)"/', $html, $rows);

        expect(array_map(intval(...), $rows[1]))->toBe([...$rivals->take(3)->pluck('id')->all(), $me->id])
            ->and($html)->toContain('data-bowl-me')
            ->and($html)->toContain('href="'.route('bowl.standings').'"');
    });

    it('starts a group and lands on its standings', function () {
        bowlScreen([6]);

        $home = Livewire::actingAs($me = homePlayer())->test('bowl-home')
            ->assertSee(Voice::line('bowl.home.groups', for: $me))
            ->set('groupName', 'Rocky Top Regulars')
            ->call('createGroup');

        $home->assertRedirect(route('bowl.standings', ['group' => Group::query()->where('name', 'Rocky Top Regulars')->sole()->code]));
    });

    it('offers the link instead to somebody who has a group', function () {
        bowlScreen([6]);
        $me = homePlayer();
        $group = Group::factory()->bowl()->create(['name' => 'Rocky Top Regulars']);
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $me->id]);

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSeeHtml('data-bowl-group="'.$group->code.'"')
            ->assertSee($group->code)
            ->assertDontSeeHtml('data-bowl-start');
    });
});

describe('a guest', function () {
    it('gets the pitch, one door, three read-only games and the way to the rest', function () {
        bowlScreen([6, 6, 6, 6]);

        $html = $this->get(route('home'))->assertOk()
            ->assertSee(Voice::line('bowl.pitch'))
            ->assertSee('See every game')
            ->assertDontSeeHtml('data-bowl-action')
            ->assertDontSeeHtml('data-bowl-home-standings')
            ->assertDontSeeHtml('data-bowl-people')
            ->getContent();

        expect(substr_count($html, 'data-bowl-door'))->toBe(1)
            ->and(homeCards($html))->toHaveCount(3)
            ->and($html)->not->toContain('tap(slateGameId')
            // The door leads the games.
            ->and(strpos($html, 'data-bowl-door'))->toBeLessThan(strpos($html, 'data-bowl-up-next'))
            // And nothing else on the page signs anybody up.
            ->and($html)->not->toContain('href="'.route('register').'"')
            ->and($html)->not->toContain('start-onboarding');
    });

    it('joins from Home and lands on Home, seated', function () {
        bowlScreen([6]);

        Livewire::test('bowl-home')
            ->set('firstName', 'Pat')->set('lastName', 'Sample')->set('email', 'new.player@example.com')
            ->call('enter')
            ->assertHasNoErrors()
            ->assertRedirect(route('home', absolute: false));

        $user = User::query()->where('email', 'new.player@example.com')->sole();

        expect(auth()->id())->toBe($user->id)
            ->and(Bowl::seatOf($user))->not->toBeNull();
    });

    it('cannot pick', function () {
        $slateGame = bowlScreen([6])->games->first();

        Livewire::test('bowl-home')->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(Pick::query()->count())->toBe(0);
    });
});

describe('what it replaces', function () {
    it('renders nothing of the regular-season Home, and no chips or tour', function () {
        config(['cfb.pickem_open' => true]);
        bowlScreen([6]);

        $html = $this->actingAs(homePlayer())->get(route('home'))->assertOk()
            ->assertSeeHtml('data-bowl-home')
            ->getContent();

        expect($html)->not->toContain('data-tour="wallet"')
            ->not->toContain('data-home-swiper')
            ->not->toContain('Find a room')
            ->not->toContain('data-skin-chrome="brand"')
            ->and(array_map(fn (string $snapshot) => json_decode(html_entity_decode($snapshot, ENT_QUOTES), true)['memo']['name'],
                preg_match_all('/wire:snapshot="([^"]+)"/', $html, $found) ? $found[1] : []))
            ->toContain('bowl-home', 'search-panel')
            ->not->toContain('onboarding')
            ->not->toContain('tour');

        // The rest of the app, once and quietly.
        foreach (['news', 'teams', 'stats'] as $route) {
            expect($html)->toContain('href="'.route($route).'"');
        }
    });

    it('is the Home it always was while the bowl is closed', function () {
        bowlSlate([6]);
        test()->travelTo('2026-12-13 12:00:00');

        $html = $this->actingAs(homePlayer())->get(route('home'))->assertOk()->getContent();

        expect($html)->not->toContain('data-bowl-home')
            ->not->toContain('data-bowl-scene')
            ->not->toContain('data-search-compact')
            ->toContain('data-tour="wallet"');
    });

    it('has no rail of its own while open, and keeps it while closed', function () {
        bowlScreen([6]);
        $aside = 'sticky top-[calc(var(--chrome-offset)+1rem)] flex max-h-';

        $this->get(route('home'))->assertDontSee($aside, escape: false);

        config(['cfb.bowl_open' => false]);
        $this->get(route('home'))->assertSee($aside, escape: false);
    });

    it('sends both sign-up links to the bowl door, and leaves /register working', function () {
        bowlScreen([6]);

        expect($this->get(route('scoreboard'))->assertOk()->getContent())
            ->toMatch('/href="'.preg_quote(route('bowl'), '/').'"[^>]*>\s*Sign up/s')
            ->not->toContain('href="'.route('register').'"');

        $this->get(route('login'))->assertOk()->assertDontSee('href="'.route('register').'"', escape: false);
        $this->get(route('register'))->assertOk();

        config(['cfb.bowl_open' => false]);

        $this->get(route('scoreboard'))->assertSee('href="'.route('register').'"', escape: false);
        $this->get(route('login'))->assertSee('href="'.route('register').'"', escape: false);
    });

    it('gives the plain line when the bowl is open and no slate is built', function () {
        bowlPostseason();
        test()->travelTo('2026-12-13 12:00:00');
        config(['cfb.bowl_open' => true]);

        $this->get(route('home'))->assertOk()->assertSee(Voice::line('bowl.closed'))->assertDontSeeHtml('data-bowl-door');
        $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()->assertDontSeeHtml('data-bowl-action');
    });
});
