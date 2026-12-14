<?php

use App\Enums\ContentRating;
use App\Models\Game;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\Team;
use App\Models\User;
use App\Services\Contests\BowlLine;
use App\Support\Bowl;
use App\Support\Voice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * THE BOWL SCREEN (bowl-pickem.md, slice 6): the pick list, with a read-only
 * slate under the guest's door. Slice 5's tests own the door and the seat;
 * these own what a seated reader does next. The standings and the groups are
 * their own screen (bowl-season-refresh.md, checkpoint 2) and their cases are
 * in BowlStandingsTest.
 *
 * Every card assertion is scoped to that card's own HTML (bowlCardHtml), so
 * a needle can only be satisfied by the game it names.
 */

/** One zone's own HTML: `played`, `on-now` or `ahead`. */
function bowlZoneHtml(string $html, string $zone): string
{
    $marker = 'data-bowl-zone="'.$zone.'"';

    if (! str_contains($html, $marker)) {
        return '';
    }

    $at = strpos($html, $marker);
    $from = substr($html, strrpos(substr($html, 0, $at), '<'));
    $next = strpos($from, 'data-bowl-zone="', strpos($from, $marker) + strlen($marker));

    return $next === false ? $from : substr($from, 0, $next);
}

/** The slate game ids a stretch of HTML renders, in page order. */
function bowlCardOrder(string $html): array
{
    preg_match_all('/data-bowl-game="(\d+)"/', $html, $matches);

    return array_map('intval', $matches[1]);
}

/**
 * The quick filters over Coming up, as they read.
 *
 * @return list<string>
 */
function bowlFilters(string $html): array
{
    preg_match_all('/wire:key="bowl-view-(?!says)[^"]+".*?>([^<]+)<\/button>/s', $html, $matches);

    return array_map('trim', $matches[1]);
}

/** How many sides of a card render as picked. */
function bowlPickedSides(string $card): int
{
    return substr_count($card, 'data-picked="true"');
}

describe('a guest', function () {
    it('gets the pitch, the door and the slate beneath it, read-only', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();

        $html = $this->get(route('bowl'))->assertOk()->getContent();

        expect($html)->toContain('data-bowl-door')
            ->toContain(e(Voice::line('bowl.pitch')))
            ->toContain('data-bowl-preview')
            // No tabs, no seat and no standings for somebody with no name yet.
            ->not->toContain('data-bowl-bar>')
            ->not->toContain('data-bowl-seated')
            ->not->toContain('data-bowl-row');

        $card = bowlCardHtml($html, $slateGame);

        // Read-only: nothing to tap, and no pressed state to read.
        expect($card)->not->toContain('tap(')
            ->not->toContain('aria-pressed')
            ->and(substr_count($card, ' disabled'))->toBeGreaterThanOrEqual(2);
    });

    it('reads the group\'s name when the code is live', function () {
        bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();

        $this->get(route('bowl.group', ['code' => $group->code]))
            ->assertOk()
            ->assertSee('UT Work')
            ->assertSee(Voice::line('bowl.pitch_group', ['group' => 'UT Work']))
            ->assertSeeHtml('data-bowl-door')
            ->assertSeeHtml('data-bowl-preview');
    });

    it('cannot save a pick through a forged call', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();

        Livewire::test('bowl')->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(Pick::query()->exists())->toBeFalse();
    });
});

describe('the pick list', function () {
    it('is the whole screen: no tabs, no standings and no groups on it', function () {
        bowlScreen([6]);

        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'slate_entries') ? 1 : 0;
        });

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();

        expect($html)->toContain('data-bowl-picks')
            ->not->toContain('bowl-view-')
            ->not->toContain('data-bowl-standings')
            ->not->toContain('data-bowl-row')
            ->not->toContain('data-bowl-start')
            // And it pays for none of them.
            ->and($reads)->toBe(0);
    });

    it('says which screen this is at the top of the page, in one bar', function () {
        bowlScreen([6]);

        $html = $this->actingAs(bowlScreenPlayer())->get(route('bowl'))->assertOk()->getContent();

        expect(substr_count($html, 'data-bowl-bar>'))->toBe(1)
            ->and($html)->toMatch('/data-bowl-bar-title>Picks</')
            ->and(strpos($html, 'data-bowl-bar>'))->toBeLessThan(strpos($html, 'data-bowl-picks'));
    });
});

describe('an old link to a tab', function () {
    it('goes to the Standings screen', function (string $view) {
        bowlScreen([6]);

        // Signed in or not: a guest reads the table too.
        $this->get(route('bowl', ['view' => $view]))->assertRedirect(route('bowl.standings'));
        $this->actingAs(bowlScreenPlayer())->get(route('bowl', ['view' => $view]))->assertRedirect(route('bowl.standings'));
    })->with(['standings', 'groups']);

    it('keeps its Bowl Group, and seats the reader in it on the way', function (string $view) {
        bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();
        $user = bowlScreenPlayer();

        $this->actingAs($user)->get(route('bowl.group', ['code' => $group->code, 'view' => $view]))
            ->assertRedirect(route('bowl.standings', ['group' => $group->code]));

        expect($group->memberships()->where('user_id', $user->id)->exists())->toBeTrue();

        $this->get(route('bowl.standings', ['group' => $group->code]))
            ->assertOk()
            ->assertSeeHtml('data-bowl-group="'.$group->code.'"');
    })->with(['standings', 'groups']);

    it('still opens the door for a guest on a group\'s link, who has to be asked in', function () {
        bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();

        $this->get(route('bowl.group', ['code' => $group->code, 'view' => 'groups']))
            ->assertOk()
            ->assertSeeHtml('data-bowl-door')
            ->assertSee('UT Work');
    });

    it('still says a dead code is dead, to a guest and to a player', function () {
        bowlScreen([6]);

        $link = route('bowl.group', ['code' => 'NOSUCH1', 'view' => 'groups']);

        $this->get($link)->assertOk()->assertSeeHtml('data-bowl-dead-code');
        $this->actingAs(bowlScreenPlayer())->get($link)->assertOk()->assertSeeHtml('data-bowl-dead-code');
    });

    it('is the pick list when it names Picks or nothing real', function (string $view) {
        bowlScreen([6]);

        $this->actingAs(bowlScreenPlayer())->get(route('bowl', ['view' => $view]))
            ->assertOk()
            ->assertSeeHtml('data-bowl-picks');
    })->with(['picks', 'nonsense']);

    it('goes nowhere while the bowl is closed', function () {
        bowlSlate([6]);

        $this->get(route('bowl', ['view' => 'standings']))->assertOk()->assertSeeHtml('data-bowl-closed');
    });
});

describe('a tap', function () {
    it('saves through the screen and prints the picked side', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        // Before the tap: tappable, and nothing picked.
        $card = bowlCardHtml($component->html(), $slateGame);

        expect($card)->toContain('x-on:click="tap('.$slateGame->id.', '.$slateGame->game->home_team_id.')"')
            ->toContain('x-on:click="tap('.$slateGame->id.', '.$slateGame->game->away_team_id.')"')
            ->and(bowlPickedSides($card))->toBe(0);

        $component->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        $pick = Pick::query()->where('user_id', $user->id)->sole();
        $card = bowlCardHtml($component->html(), $slateGame);

        expect($pick->picked_team_id)->toBe($slateGame->game->home_team_id)
            ->and(bowlPickedSides($card))->toBe(1)
            // The server's truth rides the binding, so the morph and Alpine agree.
            ->and($card)->toContain('shows('.$slateGame->game->home_team_id.', true)')
            ->toContain('shows('.$slateGame->game->away_team_id.', false)')
            ->not->toContain('data-bowl-refusal');
    });

    it('changes a pick in place', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl')
            ->call('pick', $slateGame->id, $slateGame->game->home_team_id)
            ->call('pick', $slateGame->id, $slateGame->game->away_team_id);

        $card = bowlCardHtml($component->html(), $slateGame);

        expect(Pick::query()->where('user_id', $user->id)->sole()->picked_team_id)->toBe($slateGame->game->away_team_id)
            ->and(bowlPickedSides($card))->toBe(1)
            ->and($card)->toContain('shows('.$slateGame->game->away_team_id.', true)');
    });

    it('carries the optimistic machinery only on a card that can save', function () {
        $slate = bowlScreen([6, 6]);
        [$open, $kicked] = $slate->games->all();
        $kicked->game->update(['kickoff_at' => now()->subHour()]);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();

        // Tappable: the fill follows `pending`, and a failed request has a line to show.
        expect(bowlCardHtml($html, $open))->toContain('x-bind:data-picked="shows(')
            ->toContain('.catch(() => { this.failed = true })')
            ->toContain('data-bowl-failed')
            ->toContain(e(Voice::line('bowl.pick.failed')));

        // Kicked off: the same card, with no way to tap it.
        expect(bowlCardHtml($html, $kicked))->not->toContain('x-on:click="tap(');
    });
});

describe('a refused save', function () {
    it('leaves a kicked-off game as stored and says why on that card', function () {
        $slate = bowlScreen([6, 6]);
        [$slateGame, $other] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl')
            ->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        // The page is still open when the game kicks. The tap goes for the other side.
        $this->travelTo($slateGame->game->kickoff_at);

        $component->call('pick', $slateGame->id, $slateGame->game->away_team_id);

        $html = $component->html();
        $card = bowlCardHtml($html, $slateGame);

        // Stored: still the home side, and only the home side.
        expect(Pick::query()->where('user_id', $user->id)->sole()->picked_team_id)->toBe($slateGame->game->home_team_id)
            ->and(bowlPickedSides($card))->toBe(1)
            ->and($card)->toContain('data-bowl-refusal')
            ->toContain(e(Voice::line('bowl.pick.locked')))
            // Rendered locked now: nothing left to tap.
            ->not->toContain('x-on:click="tap(')
            // The reason is on the card that was tapped, and no other.
            ->and(bowlCardHtml($html, $other))->not->toContain('data-bowl-refusal');
    });

    it('refuses a first pick on a kicked-off game and stores nothing', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        $this->travelTo($slateGame->game->kickoff_at);

        $component->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        $card = bowlCardHtml($component->html(), $slateGame);

        expect(Pick::query()->exists())->toBeFalse()
            ->and(bowlPickedSides($card))->toBe(0)
            ->and($card)->toContain(e(Voice::line('bowl.pick.locked')));
    });

    it('refuses an entry that stopped counting while the page was open', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer(['email_verified_at' => null]);

        // Opened inside the window: the card can be tapped.
        $component = Livewire::actingAs($user)->test('bowl');

        expect(bowlCardHtml($component->html(), $slateGame))->toContain('x-on:click="tap(');

        // The window closes under the open page. The game has not kicked.
        $slateGame->game->update(['kickoff_at' => now()->addDays(30)]);
        $this->travelTo(now()->addDays(Bowl::CONFIRMATION_DAYS)->addMinute());

        $component->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        $html = $component->html();
        $card = bowlCardHtml($html, $slateGame);

        expect(Pick::query()->exists())->toBeFalse()
            ->and(SlateEntry::query()->exists())->toBeFalse()
            ->and(bowlPickedSides($card))->toBe(0)
            ->and($card)->toContain('data-bowl-refusal')
            ->toContain(e(Voice::line('bowl.pick.unconfirmed', for: $user)))
            // And the screen now reads the way it would on a fresh load.
            ->not->toContain('x-on:click="tap(')
            ->and($html)->toContain('data-bowl-confirm="lapsed"');
    });

    it('says a stale card changed, and clears the reason when the next tap saves', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $home = $slateGame->game->home_team_id;
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        // The feed takes a team back between the render and the tap.
        $slateGame->game->update(['home_team_id' => null]);
        $component->call('pick', $slateGame->id, $home);

        expect(Pick::query()->exists())->toBeFalse()
            ->and(bowlCardHtml($component->html(), $slateGame))->toContain(e(Voice::line('bowl.pick.changed')));

        $slateGame->game->update(['home_team_id' => $home]);
        $component->call('pick', $slateGame->id, $home);

        expect(Pick::query()->where('user_id', $user->id)->sole()->picked_team_id)->toBe($home)
            ->and(bowlCardHtml($component->html(), $slateGame))->not->toContain('data-bowl-refusal');
    });

    it('says so when the seat is gone', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        GroupMember::query()->where('user_id', $user->id)->delete();

        $component->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(Pick::query()->exists())->toBeFalse()
            ->and(bowlCardHtml($component->html(), $slateGame))->toContain(e(Voice::line('bowl.pick.no_seat')));
    });

    it('never lets the browser write a reason of its own', function () {
        bowlScreen([6]);

        // Locked: a forged reason is a refused commit, not a line on a card.
        Livewire::actingAs(bowlScreenPlayer())->test('bowl')
            ->set('refusals', [1 => 'bowl.closed']);
    })->throws(Exception::class);
});

describe('a TBD game', function () {
    it('says its teams are not set, cannot be tapped, and names no date for them', function () {
        $slate = bowlScreen([3]);
        $slateGame = $slate->games->first();
        $slateGame->game->update(['away_team_id' => null, 'note' => 'College Football Playoff Quarterfinal at the Vrbo Fiesta Bowl']);
        $slateGame->update(['spread' => null, 'market_spread' => null, 'favorite_team_id' => null, 'odds_provider' => null, 'odds_captured_at' => null]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);

        expect($card)->toContain('data-bowl-tbd')
            ->toContain(e(Voice::line('bowl.tbd')))
            ->toContain('TBD')
            ->not->toContain('x-on:click="tap(')
            ->and(substr_count($card, ' disabled'))->toBeGreaterThanOrEqual(2);
    });

    it('never claims a date in any register', function (ContentRating $rating) {
        $line = Voice::line('bowl.tbd', for: User::factory()->make(['content_rating' => $rating]));

        // No day, no month, no "after the first round": the app holds none of it.
        expect($line)->toStartWith('Teams not set yet.')
            ->and(preg_match('/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun|Jan|Dec|\d{1,2}(st|nd|rd|th)?|decided|after|by)\b/i', $line))->toBe(0);
    })->with(ContentRating::cases());

    it('refuses a forged pick on it', function () {
        $slate = bowlScreen([3]);
        $slateGame = $slate->games->first();
        $home = $slateGame->game->home_team_id;
        $slateGame->game->update(['away_team_id' => null]);

        Livewire::actingAs(bowlScreenPlayer())->test('bowl')->call('pick', $slateGame->id, $home);

        expect(Pick::query()->exists())->toBeFalse();
    });

    it('stays out of the running count until its teams land', function () {
        $slate = bowlScreen([6, 3]);
        [$bowl, $quarterfinal] = $slate->games->all();
        $away = $quarterfinal->game->away_team_id;
        $quarterfinal->game->update(['away_team_id' => null]);
        $user = bowlScreenPlayer();

        $count = fn (string $html): string => trim(preg_replace('/\s+/', ' ', strip_tags(
            substr($html, strpos($html, 'data-bowl-count'), 600)
        )));

        expect($count(Livewire::actingAs($user)->test('bowl')->html()))->toContain('0 of 1 picked');

        $quarterfinal->game->update(['away_team_id' => $away]);

        expect($count(Livewire::actingAs($user)->test('bowl')->html()))->toContain('0 of 2 picked');
    });
});

describe('the line', function () {
    it('shows the line and its date, and the upset chip on the big underdog only', function () {
        $slate = bowlScreen([6, 5, 6, 4]);
        [$undercard, $mainCard, $close, $playoff] = $slate->games->all();
        $close->update(['spread' => -2.5, 'market_spread' => -3.0]);
        Team::query()->whereKey($undercard->game->home_team_id)->update(['location' => 'Tulsa']);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();
        $card = bowlCardHtml($html, $undercard);

        // bowlSlate() lines the home team at −6.5, captured Dec 8.
        expect(preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line')))))
            ->toContain('Line: Tulsa −6.5 · as of Dec 8');

        // One chip, and it sits on the away side: the team that is not the favorite.
        $awaySide = substr($card, strpos($card, 'wire:key="bowl-side-'.$undercard->id.'-'.$undercard->game->away_team_id.'"'));
        $homeSide = substr($card, strpos($card, 'wire:key="bowl-side-'.$undercard->id.'-'.$undercard->game->home_team_id.'"'));

        expect(substr_count($card, 'data-bowl-upset'))->toBe(1)
            ->and($card)->toContain('+1 upset')
            ->and(strpos($awaySide, 'data-bowl-upset'))->toBeLessThan(strpos($awaySide, '</button>'))
            ->and(str_contains(substr($homeSide, 0, strpos($homeSide, '</button>')), 'data-bowl-upset'))->toBeFalse();

        // A ranked bowl's big underdog has the chip too.
        expect(substr_count(bowlCardHtml($html, $mainCard), 'data-bowl-upset'))->toBe(1);

        // A close line and a playoff game state their line and promise nothing.
        expect(bowlCardHtml($html, $close))->toContain('data-bowl-line')->not->toContain('data-bowl-upset')
            ->and(bowlCardHtml($html, $playoff))->toContain('data-bowl-line')->not->toContain('data-bowl-upset')
            ->not->toContain('data-bowl-upset');
    });

    /*
     * The card states the BOOK's number. `spread` beside it is the contest
     * burden — a whole number shaded down a half point so a weekly pick
     * cannot push — and a straight-up pick carries none. Each line here is
     * written the way pickem:bowl-slate writes one (BowlLine::current), so on
     * a whole number the two columns really do disagree.
     */
    it('states the book\'s number, never the half-point burden stored beside it', function (float $book, float $burden, string $favored, string $reads) {
        $slate = bowlScreen([6], lined: false);
        $slateGame = $slate->games->first();
        $game = $slateGame->game;
        Team::query()->whereKey($game->home_team_id)->update(['location' => 'Tulsa']);
        Team::query()->whereKey($game->away_team_id)->update(['location' => 'Toledo']);

        pickemOdd($game, [
            'spread' => $book,
            'favorite_team_id' => $game->{$favored.'_team_id'},
            'captured_at' => '2026-12-08 09:00:00',
        ]);

        $line = BowlLine::current($game->fresh()->load('odds'));

        expect($line['market_spread'])->toBe($book)
            ->and($line['spread'])->toBe($burden);

        $slateGame->update($line);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);

        // The " · as of" after the number is what makes −7 mean −7, not −7.5.
        expect($card)->toContain('data-bowl-line')
            ->and(preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line')))))
            ->toContain($reads);
    })->with([
        'a whole number: book −7, burden −6.5' => [-7.0, -6.5, 'home', 'Line: Tulsa −7 · as of Dec 8'],
        'a half point: book and burden agree' => [-5.5, -5.5, 'home', 'Line: Tulsa −5.5 · as of Dec 8'],
        'a whole number on the road favorite' => [7.0, 6.5, 'away', 'Line: Toledo −7 · as of Dec 8'],
    ]);

    it('states no line when the book\'s number is missing — the burden never stands in', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        Team::query()->whereKey($slateGame->game->home_team_id)->update(['location' => 'Tulsa']);
        Team::query()->whereKey($slateGame->game->away_team_id)->update(['location' => 'Toledo']);

        // A favorite and a burden are stored; only the book's number is gone.
        $slateGame->update(['market_spread' => null]);

        expect($slateGame->fresh()->spread)->toBe(-6.5)
            ->and($slateGame->fresh()->favorite_team_id)->toBe($slateGame->game->home_team_id);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);
        $text = preg_replace('/\s+/', ' ', strip_tags($card));

        expect($card)->not->toContain('data-bowl-line')
            ->not->toContain('data-bowl-upset')
            ->and($text)->not->toContain('Line')
            ->not->toContain('6.5')
            ->not->toContain('−0')
            // Still a game that can be picked, and still worth its tier.
            ->toContain('2 pts')
            ->and($card)->toContain('x-on:click="tap(');
    });

    it('shows no line and no upset chip where there is none — never a zero', function () {
        $slate = bowlScreen([6], lined: false);
        $slateGame = $slate->games->first();

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);
        $text = preg_replace('/\s+/', ' ', strip_tags($card));

        expect($card)->not->toContain('data-bowl-line')
            ->not->toContain('data-bowl-upset')
            ->and($text)->not->toContain('Line')
            ->not->toContain('upset')
            ->not->toContain('−0')
            ->not->toContain('pending')
            // Still a game that can be picked, and still worth its tier.
            ->toContain('2 pts')
            ->and($card)->toContain('x-on:click="tap(');
    });

    it('states no line when the stored favorite is not one of the two teams', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $slateGame->update(['favorite_team_id' => Team::factory()->create()->id]);

        expect(bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame))
            ->not->toContain('data-bowl-line')
            ->not->toContain('data-bowl-upset');
    });

    it('shows a line with no date when the capture time is missing', function () {
        $slate = bowlScreen([5]);
        $slateGame = $slate->games->first();
        $slateGame->update(['odds_captured_at' => null]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);

        expect($card)->toContain('data-bowl-line')
            ->and(strip_tags($card))->not->toContain('as of');
    });

    /*
     * THE LINE MOVES UNTIL KICKOFF (decided 2026-12-11), said once over the
     * list (bowl-season-refresh.md, checkpoint 4) and only while it can still
     * change what a pick pays: a game ahead, outside the playoff, whose upset
     * chip can come, go or change sides.
     */
    it('says the line can still move, once over the list and on no card', function () {
        $slate = bowlScreen([6, 6, 5]);
        $me = bowlScreenPlayer();

        $html = Livewire::actingAs($me)->test('bowl')->html();

        expect(substr_count($html, 'data-bowl-lines-move'))->toBe(1)
            ->and(bowlWords($html, 'data-bowl-lines-move'))->toBe(Voice::line('bowl.lines.move', ['bonus' => '+1', 'line' => '6.5'], for: $me))
            // Over the cards that can be picked.
            ->and(strpos($html, 'data-bowl-lines-move'))->toBeLessThan(strpos($html, 'data-bowl-zone="ahead"'));

        foreach ($slate->games as $slateGame) {
            expect(bowlCardHtml($html, $slateGame))->toContain('data-bowl-line="open"')
                ->toContain('as of Dec 8')
                ->not->toContain('until kickoff');
        }
    });

    it('does not say it where no bonus can change', function (string $why) {
        $slate = match ($why) {
            'only playoff games' => bowlScreen([3, 4]),
            'no line to move' => bowlScreen([6], lined: false),
            default => bowlScreen([6]),
        };
        $slateGame = $slate->games->first();

        if ($why === 'the line has closed') {
            bowlClosed($slateGame);
        }

        if ($why === 'the last of them has kicked off') {
            $this->travelTo($slateGame->game->kickoff_at->addMinute());
        }

        expect(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html())
            ->toContain('data-bowl-game="'.$slateGame->id.'"')
            ->not->toContain('data-bowl-lines-move');
    })->with(['only playoff games', 'no line to move', 'the line has closed', 'the last of them has kicked off']);

    it('says it in all three registers, the fact first and the bonus in it', function () {
        $lines = collect(ContentRating::cases())
            ->map(fn (ContentRating $rating) => Voice::line('bowl.lines.move', ['bonus' => '+1', 'line' => '6.5'], for: User::factory()->make(['content_rating' => $rating])));

        expect($lines->unique()->count())->toBe(3)
            ->and($lines->every(fn (string $line) => str_starts_with($line, 'Lines move until kickoff') && str_contains($line, '+1') && str_contains($line, '6.5')))->toBeTrue();
    });

    it('stops saying the line can move once the game has kicked off', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();

        $this->travelTo($slateGame->game->kickoff_at->addHour());
        $slateGame->game->update(['status' => 'in', 'home_score' => 7, 'away_score' => 3]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);

        // Still the last line seen, still dated: the close has not been read.
        expect($card)->toContain('data-bowl-line="open"')
            ->and(preg_replace('/\s+/', ' ', strip_tags($card)))->toContain('as of Dec 8')
            ->not->toContain('until kickoff')
            ->not->toContain('Closing line');
    });

    it('states a closed line as the closing line, and puts the chip on the closing underdog', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $game = $slateGame->game;
        Team::query()->whereKey($game->home_team_id)->update(['location' => 'Tulsa']);
        Team::query()->whereKey($game->away_team_id)->update(['location' => 'Toledo']);

        // Tulsa −6.5 all week. It closed Toledo −7.5.
        $this->travelTo($game->kickoff_at->addHours(5));
        $game->update(['status' => 'post', 'completed' => true, 'home_score' => 24, 'away_score' => 14]);
        bowlClosed($slateGame, ['spread' => 7.5, 'market_spread' => 7.5, 'favorite_team_id' => $game->away_team_id]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);
        $text = preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line'))));

        // No date and nothing left to move: this is the line the bonus is paid against.
        expect($card)->toContain('data-bowl-line="closed"')
            ->and($text)->toContain('Closing line: Toledo −7.5')
            ->not->toContain('as of')
            ->not->toContain('until kickoff');

        $homeSide = substr($card, strpos($card, 'wire:key="bowl-side-'.$slateGame->id.'-'.$game->home_team_id.'"'));
        $awaySide = substr($card, strpos($card, 'wire:key="bowl-side-'.$slateGame->id.'-'.$game->away_team_id.'"'));

        expect(substr_count($card, 'data-bowl-upset'))->toBe(1)
            ->and(strpos($homeSide, 'data-bowl-upset'))->toBeLessThan(strpos($homeSide, '</button>'))
            ->and(str_contains(substr($awaySide, 0, strpos($awaySide, '</button>')), 'data-bowl-upset'))->toBeFalse();
    });

    it('states a pick\'em as a line, with no upset chip on either side', function (bool $closed, string $reads) {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();

        // The book's number IS zero here: a line, not a missing one.
        $slateGame->update(['spread' => null, 'market_spread' => 0.0, 'favorite_team_id' => null]);

        if ($closed) {
            bowlClosed($slateGame);
        }

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);
        $text = html_entity_decode(preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line')))), ENT_QUOTES);

        expect($text)->toContain($reads)
            ->not->toContain('−')
            ->not->toContain('until kickoff')
            ->and($card)->not->toContain('data-bowl-upset');
    })->with([
        'still open' => [false, "Line: Pick'em · as of Dec 8"],
        'closed' => [true, "Closing line: Pick'em"],
    ]);
});

describe('a card', function () {
    it('names the bowl and what it pays, and its banner says what kind of game it is', function (int $tier, ?string $metal, string $pays) {
        $slate = bowlScreen([$tier]);
        $slateGame = $slate->games->first();
        $slateGame->game->update(['note' => 'Snoop Dogg Arizona Bowl']);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);

        expect(strip_tags($card))->toContain('Snoop Dogg Arizona Bowl')
            // Our names for two stored tiers mean nothing to a reader.
            ->not->toContain('Main Card')
            ->not->toContain('Undercard')
            ->and(bowlWords($card, 'data-bowl-points'))->toBe($pays)
            ->and(substr_count($card, 'data-bowl-banner'))->toBe($metal === null ? 0 : 1)
            ->and(substr_count($card, 'data-bowl-metal="'.$metal.'"'))->toBe($metal === null ? 0 : 1)
            ->and(str_contains($card, 'data-bowl-metal'))->toBe($metal !== null)
            // The CFP's mark is the playoff's alone, and the words are silver's.
            ->and(str_contains($card, 'data-bowl-cfp'))->toBe($metal === 'gold')
            ->and(str_contains($card, 'Top 25 team'))->toBe($metal === 'silver');
    })->with([
        'the title game' => [1, 'gold', '20 pts'],
        'a semifinal' => [2, 'gold', '12 pts'],
        'a quarterfinal' => [3, 'gold', '8 pts'],
        'the first round' => [4, 'gold', '6 pts'],
        'a bowl with a Top 25 team' => [5, 'silver', '4 pts'],
        'every other bowl' => [6, null, '2 pts'],
    ]);

    it('says CFP, and never calls a football game a game', function (?string $note, ?string $reads) {
        expect((new Game(['note' => $note]))->bowlName())->toBe($reads);
    })->with([
        'the first round' => ['College Football Playoff First Round Game', 'CFP First Round'],
        'a quarterfinal' => ['College Football Playoff Quarterfinal at the Vrbo Fiesta Bowl', 'CFP Quarterfinal - Vrbo Fiesta Bowl'],
        'a quarterfinal with a longer name' => ['College Football Playoff Quarterfinal at the Goodyear Cotton Bowl Classic', 'CFP Quarterfinal - Goodyear Cotton Bowl'],
        'a quarterfinal with a second sponsor' => ['College Football Playoff Quarterfinal at the Rose Bowl Presented by Prudential', 'CFP Quarterfinal - Rose Bowl'],
        'a semifinal' => ['College Football Playoff Semifinal at the Capital One Orange Bowl', 'CFP Semifinal - Capital One Orange Bowl'],
        'the title game' => ['College Football Playoff National Championship Presented by AT&T', 'CFP National Championship'],
        // Only the playoff is shortened; a bowl's name is its own.
        'another bowl' => ['Famous Idaho Potato Bowl', 'Famous Idaho Potato Bowl'],
        'a bowl that is a classic' => ['Frisco Football Classic', 'Frisco Football Classic'],
        'a bowl with the word in it' => ['Big Game Bowl', 'Big Game Bowl'],
        'no note' => [null, null],
    ]);

    it('prints the short playoff name on the card', function () {
        $slate = bowlScreen([4]);
        $slateGame = $slate->games->first();
        $slateGame->game->update(['note' => 'College Football Playoff First Round Game']);

        $card = strip_tags(bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame));

        expect($card)->toContain('CFP First Round')
            ->not->toContain('College Football Playoff')
            ->not->toContain('First Round Game');
    });

    it('keeps a banner\'s type at 4.5:1 along the whole of its metal, under the light and out of it', function () {
        $css = file_get_contents(resource_path('css/app.css'));

        $luminance = function (array $rgb): float {
            [$red, $green, $blue] = array_map(
                fn (float $channel): float => ($value = $channel / 255) <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4,
                $rgb,
            );

            return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
        };
        $hex = fn (string $color): array => array_map(floatval(...), array_map(hexdec(...), str_split(ltrim($color, '#'), 2)));

        // `rgb(r g b / a)` laid over a color.
        $over = function (string $layer, array $under): array {
            [$red, $green, $blue, $alpha] = array_map(floatval(...), preg_split('#[ /]+#', substr($layer, 4, -1)));

            return array_map(fn (float $top, float $bottom): float => $top * $alpha + $bottom * (1 - $alpha), [$red, $green, $blue], $under);
        };

        foreach (['gold', 'silver'] as $metal) {
            expect(preg_match('/@utility bowl-'.$metal.' \{(.*?)\n\}/s', $css, $block))->toBe(1);

            // Light first, then the .dark block. Tailwind's emerald and red,
            // which a graded pick is printed in, stand at the deep end.
            foreach ([['#004f3b', '#9f0712'], ['#5ee9b5', '#ffc9c9']] as $mode => $results) {
                $value = fn (string $name): string => preg_match_all("/--metal-{$name}: ([^;]+);/", $block[1], $found) === 2
                    ? $found[1][$mode]
                    : throw new RuntimeException("--metal-{$name} is not set once per mode.");

                foreach (['lit' => [], 'body' => [], 'deep' => $results] as $stop => $extra) {
                    $plain = $hex($value($stop));
                    $surfaces = [
                        'at rest' => $plain,
                        'under its gloss' => $over($value('gloss'), $plain),
                        'under the light' => $over($value('sheen'), $plain),
                        'beside the light' => $over($value('shade'), $plain),
                    ];

                    foreach ([$value('ink'), ...$extra] as $ink) {
                        foreach ($surfaces as $where => $surface) {
                            $pair = [$luminance($hex($ink)), $luminance($surface)];

                            expect((max($pair) + 0.05) / (min($pair) + 0.05))
                                ->toBeGreaterThanOrEqual(4.5, "{$ink} on the {$metal} {$stop} {$where}, mode {$mode}");
                        }
                    }
                }
            }
        }
    });

    it('moves the light on a banner without moving or covering anything else', function () {
        $slate = bowlScreen([4, 5, 6]);
        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();
        $css = file_get_contents(resource_path('css/app.css'));

        // Silent, and only where there is metal.
        expect($slate->games->map(fn (SlateGame $slateGame): int => substr_count(
            bowlCardHtml($html, $slateGame), '<span class="bowl-sheen" aria-hidden="true">',
        ))->all())->toBe([1, 1, 0]);

        preg_match('/@utility bowl-banner \{(.*?)\n\}/s', $css, $banner);
        preg_match('/@utility bowl-sheen \{(.*?)\n\}/s', $css, $sheen);
        preg_match('/@keyframes bowl-glint \{(.*?)\n\}/s', $css, $glint);

        // The light clips itself, behind the words and out of a tap's way.
        // The banner never clips: the chevron's 44px target reaches past it.
        expect($sheen[1])->toContain('overflow: hidden;')
            ->toContain('z-index: -1;')
            ->toContain('pointer-events: none;')
            ->and($banner[1])->toContain('isolation: isolate;')
            ->not->toContain('overflow')
            // A transform and nothing else: 21 of these are on the page.
            ->and(preg_match_all('/^\s+([a-z-]+):/m', $glint[1], $moved))->toBeGreaterThan(0)
            ->and(array_unique($moved[1]))->toBe(['transform']);
    });

    it('keeps one weight on a name, picked or not, so a tap cannot wrap it', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();
        $component = Livewire::actingAs($user)->test('bowl');

        // Everything that takes room, without the colors: each side's markup
        // less the one attribute a pick changes and the state bound to it.
        $shape = fn (): string => preg_replace(
            ['/data-picked="\w+"/', '/aria-pressed="\w+"/', '/, (true|false)\)/'],
            '',
            bowlCardHtml($component->html(), $slateGame),
        );

        $before = $shape();
        $component->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(bowlPickedSides(bowlCardHtml($component->html(), $slateGame)))->toBe(1)
            ->and($shape())->toBe($before);
    });

    it('makes room for a score: short upset chip, and no snow beside a number', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        $card = bowlCardHtml(Livewire::actingAs($user)->test('bowl')->html(), $slateGame);

        expect($card)->not->toContain('data-bowl-score')
            ->and(substr_count($card, 'data-bowl-flakes'))->toBe(2)
            ->and(bowlWords($card, 'data-bowl-upset'))->toBe('+1 upset')
            ->and($card)->not->toContain('sr-only');

        $this->travelTo($slateGame->game->kickoff_at->addHour());
        $slateGame->game->update(['status' => 'in', 'home_score' => 20, 'away_score' => 17]);

        $card = bowlCardHtml(Livewire::actingAs($user)->test('bowl')->html(), $slateGame);

        // A flake beside "20" reads as a decimal point.
        expect(substr_count($card, 'data-bowl-score'))->toBe(2)
            ->and($card)->not->toContain('data-bowl-flakes')
            ->toMatch('/data-bowl-upset>\+1(<!--.*?-->)*<span class="sr-only"> upset<\/span>/');
    });

    it('prints a graded pick\'s result, and an absent one as no pick', function () {
        $slate = bowlScreen([6, 6]);
        [$won, $missed] = $slate->games->all();
        $user = bowlScreenPlayer();

        Pick::query()->create([
            'slate_game_id' => $won->id, 'user_id' => $user->id,
            'picked_team_id' => $won->game->away_team_id, 'result' => Pick::WIN, 'points' => 3,
        ]);

        foreach ([$won, $missed] as $slateGame) {
            $slateGame->game->update(['kickoff_at' => now()->subHours(5), 'status' => 'post', 'completed' => true, 'home_score' => 10, 'away_score' => 24]);
        }

        $html = Livewire::actingAs($user)->test('bowl')->html();

        expect(bowlCardHtml($html, $won))->toContain('data-bowl-result="win"')
            ->and(strip_tags(bowlCardHtml($html, $won)))->toContain('+3')->toContain('Final')
            ->and(bowlCardHtml($html, $missed))->toContain('data-bowl-result="none"')
            ->and(strip_tags(bowlCardHtml($html, $missed)))->toContain('No pick · 0');
    });

    it('loads every team column the card reads', function () {
        // No feature test can catch a missing eager load (lazy loading only
        // throws outside tests), so the columns are pinned at the source.
        $screen = file_get_contents(app_path('Livewire/Concerns/PlaysBowl.php'));

        preg_match("/TEAM_COLUMNS = '([^']+)'/", $screen, $columns);
        $loaded = explode(',', $columns[1] ?? '');

        expect($loaded)->toContain('id', 'slug', 'location', 'display_name', 'short_display_name', 'logo', 'logo_dark', 'color', 'alt_color', 'header_style')
            ->and($screen)->toContain('"games.game.homeTeam:{$team}"')
            ->toContain('"games.game.awayTeam:{$team}"');
    });
});

describe('the list', function () {
    it('is the whole schedule in the order it is played, picked or not, with the played games folded', function () {
        // Four games on four days, Dec 15 to Dec 18 at 5:30pm ET.
        $slate = bowlScreen([6, 6, 6, 6]);
        [$first, $second, $third, $fourth] = $slate->games->all();
        $user = bowlScreenPlayer();

        // An earlier visit picked the second game.
        Pick::query()->create(['slate_game_id' => $second->id, 'user_id' => $user->id, 'picked_team_id' => $second->game->home_team_id]);

        // Now the first game has been played, and this is a new visit.
        $this->travelTo($first->game->kickoff_at->addHours(5));
        $first->game->update(['status' => 'post', 'completed' => true, 'home_score' => 3, 'away_score' => 9]);

        $html = Livewire::actingAs($user)->test('bowl')->html();

        $ahead = bowlZoneHtml($html, 'ahead');
        $played = bowlZoneHtml($html, 'played');

        expect(bowlCardOrder($played))->toBe([$first->id])
            ->and(bowlCardOrder($ahead))->toBe([$second->id, $third->id, $fourth->id])
            ->and(bowlCardOrder($html))->toBe([$first->id, $second->id, $third->id, $fourth->id])
            // By day, in Eastern time.
            ->and($ahead)->toContain('data-bowl-day="2026-12-17"')->toContain('Thu, Dec 17')
            ->toContain('data-bowl-day="2026-12-18"')->toContain('Fri, Dec 18')
            // Folded: closed until asked, and the cards are in the DOM behind it.
            ->and($played)->toContain('x-data="{ open: false }"')
            ->toContain('aria-expanded="false"')
            ->toContain('x-show="open"')
            ->and(preg_replace('/\s+/', ' ', strip_tags($played)))->toContain('Played 1 game');
    });

    it('puts the games being played between the played and the ones ahead, with no day over them', function () {
        $slate = bowlScreen([6, 6, 6]);
        [$first, $second, $third] = $slate->games->all();

        $this->travelTo($second->game->kickoff_at->addHour());
        $first->game->update(['status' => 'post', 'completed' => true, 'home_score' => 3, 'away_score' => 9]);
        $second->game->update(['status' => 'in', 'home_score' => 7, 'away_score' => 3]);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();
        $onNow = bowlZoneHtml($html, 'on-now');

        expect(bowlCardOrder($html))->toBe([$first->id, $second->id, $third->id])
            ->and(bowlCardOrder($onNow))->toBe([$second->id])
            ->and(strip_tags($onNow))->toContain('On now')->not->toContain('Wed, Dec 16');
    });

    it('keeps a game that ends on this visit where it was, and files it on the next', function () {
        $slate = bowlScreen([6, 6]);
        [$first, $second] = $slate->games->all();
        $user = bowlScreenPlayer();

        $this->travelTo($first->game->kickoff_at->addHours(3));
        $first->game->update(['status' => 'in', 'home_score' => 7, 'away_score' => 3]);
        $component = Livewire::actingAs($user)->test('bowl');

        $first->game->update(['status' => 'post', 'completed' => true]);
        $component->call('$refresh');
        $onNow = bowlZoneHtml($component->html(), 'on-now');

        // It did not vanish into the fold while they watched it, and nothing is "on".
        expect(bowlCardOrder($onNow))->toBe([$first->id])
            ->and(strip_tags($onNow))->toContain('Just finished')->not->toContain('On now')
            ->and(bowlZoneHtml($component->html(), 'played'))->toBe('');

        $html = Livewire::actingAs($user)->test('bowl')->html();

        expect(bowlZoneHtml($html, 'on-now'))->toBe('')
            ->and(bowlCardOrder(bowlZoneHtml($html, 'played')))->toBe([$first->id])
            ->and(bowlCardOrder(bowlZoneHtml($html, 'ahead')))->toBe([$second->id]);
    });

    it('does not leave a game the feed forgot on for good', function () {
        $slate = bowlScreen([6, 6]);
        [$first] = $slate->games->all();

        $this->travelTo($first->game->kickoff_at->addHours(7));

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();

        expect(bowlZoneHtml($html, 'on-now'))->toBe('')
            ->and(bowlCardOrder(bowlZoneHtml($html, 'played')))->toBe([$first->id]);
    });

    it('never moves a game because it was picked, on this visit or the next', function () {
        $slate = bowlScreen([6, 6]);
        [$first, $second] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        $this->travel(30)->seconds();
        $component->call('pick', $first->id, $first->game->home_team_id);

        expect(bowlCardOrder($component->html()))->toBe([$first->id, $second->id]);

        // People pick in small batches, and come back to where they left off.
        $this->travel(30)->seconds();
        $html = Livewire::actingAs($user)->test('bowl')->html();

        expect(bowlCardOrder($html))->toBe([$first->id, $second->id])
            ->and(bowlPickedSides(bowlCardHtml($html, $first)))->toBe(1);
    });

    it('narrows what is coming up to one kind of game, and nothing else', function (string $view, array $shown) {
        $slate = bowlScreen([1, 4, 5, 6, 6]);
        $ids = $slate->games->pluck('id');

        $component = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->set('view', $view);

        expect(bowlCardOrder($component->html()))->toBe(collect($shown)->map(fn (int $at) => $ids[$at])->all())
            // The count is every game there is to pick, whatever is on show.
            ->and(strip_tags($component->html()))->toMatch('/0 of 5\s+picked/');
    })->with([
        'all' => ['all', [0, 1, 2, 3, 4]],
        'the playoff' => ['playoff', [0, 1]],
        'ranked bowls' => ['ranked', [2]],
        'the rest' => ['rest', [3, 4]],
        'a value nobody offers' => ['undercard', [0, 1, 2, 3, 4]],
    ]);

    it('names the filters, and gives each a line of its own', function () {
        bowlScreen([4, 5, 6]);
        $component = Livewire::actingAs($me = bowlScreenPlayer())->test('bowl');

        expect(bowlFilters($component->html()))->toBe(['All', 'Playoffs', 'Top 25', 'Snoozers'])
            ->and($component->html())->not->toContain('data-bowl-view-says');

        foreach (['playoff', 'ranked', 'rest'] as $view) {
            $component->set('view', $view);
            $lines = collect(ContentRating::cases())
                ->map(fn (ContentRating $rating) => Voice::line("bowl.view.{$view}", for: User::factory()->make(['content_rating' => $rating])));

            expect(html_entity_decode(bowlWords($component->html(), 'data-bowl-view-says')))->toBe(Voice::line("bowl.view.{$view}", for: $me))
                // One line, the loud one, whatever voice they chose (founder).
                ->and($lines->filter())->toHaveCount(3)
                ->and($lines->unique())->toHaveCount(1);
        }
    });

    it('offers only filters with a game still ahead, and none when one kind is left', function () {
        $slate = bowlScreen([6, 5, 4]);
        [$rest, $ranked] = $slate->games->all();
        $me = bowlScreenPlayer();
        $component = Livewire::actingAs($me)->test('bowl')->set('view', 'rest');

        // The last of them kicks off while it is the filter: back to everything.
        $rest->game->update(['status' => 'in', 'kickoff_at' => now()->subMinute()]);
        $html = $component->call('$refresh')->html();

        expect(bowlFilters($html))->toBe(['All', 'Playoffs', 'Top 25'])
            ->and($html)->toContain('data-bowl-game="'.$ranked->id.'"')
            // And a game being played is never filtered away.
            ->and(bowlZoneHtml($component->set('view', 'playoff')->html(), 'on-now'))->toContain('data-bowl-game="'.$rest->id.'"');

        $ranked->game->update(['status' => 'in', 'kickoff_at' => now()->subMinute()]);

        expect(bowlFilters(Livewire::actingAs($me)->test('bowl')->html()))->toBe([]);
    });

    it('does not talk about upsets over the playoff alone, where one pays nothing extra', function () {
        bowlScreen([4, 6]);
        $component = Livewire::actingAs(bowlScreenPlayer())->test('bowl');

        expect($component->html())->toContain('data-bowl-lines-move')
            ->and($component->set('view', 'playoff')->html())->not->toContain('data-bowl-lines-move');
    });

    it('walks to the next game without a pick, while there is one', function () {
        $slate = bowlScreen([6, 6, 6]);
        [$first, $second, $third] = $slate->games->all();
        $user = bowlScreenPlayer();

        // A game with a side still open cannot be picked, so Next skips it.
        $third->game->update(['away_team_id' => null]);

        $component = Livewire::actingAs($user)->test('bowl');

        expect(substr_count($component->html(), 'data-bowl-open'))->toBeGreaterThan(0)
            ->and(bowlCardHtml($component->html(), $first))->toContain('data-bowl-open tabindex="-1"')
            ->and(bowlCardHtml($component->html(), $third))->not->toContain('data-bowl-open')
            ->and($component->html())->toContain('data-bowl-next');

        // Every pick in: nothing to walk to.
        $component->call('pick', $first->id, $first->game->home_team_id)
            ->assertSeeHtml('data-bowl-next')
            ->call('pick', $second->id, $second->game->home_team_id)
            ->assertDontSeeHtml('data-bowl-next');

        // And nothing for a guest, who cannot pick.
        auth()->logout();
        Livewire::test('bowl')->assertDontSeeHtml('data-bowl-next')->assertDontSeeHtml('data-bowl-open tabindex');
    });

    it('counts picks made out of the games that can be picked now', function () {
        $slate = bowlScreen([6, 6, 6]);
        [$first, $second, $third] = $slate->games->all();
        $user = bowlScreenPlayer();

        $count = function ($component): string {
            $band = substr($component->html(), strpos($component->html(), 'data-bowl-count>') + strlen('data-bowl-count>'));

            return trim(preg_replace('/\s+/', ' ', strip_tags(substr($band, 0, strpos($band, '</div>')))));
        };

        $component = Livewire::actingAs($user)->test('bowl');

        expect($count($component))->toContain('0 of 3 picked');

        $component->call('pick', $first->id, $first->game->home_team_id);

        expect($count($component))->toContain('1 of 3 picked');

        // A kicked game leaves the count, and takes its pick with it.
        $this->travelTo($first->game->kickoff_at);
        $component->call('$refresh');

        expect($count($component))->toContain('0 of 2 picked');

        $component->call('pick', $second->id, $second->game->home_team_id)
            ->call('pick', $third->id, $third->game->away_team_id);

        expect($count($component))->toContain('All 2 picked');
    });

    it('says the seat on the visit that takes it, and not on the next', function () {
        $slate = bowlScreen([6, 6]);
        [$first, $second] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl')
            ->assertSeeHtml('data-bowl-welcome')
            ->assertSee(Voice::line('bowl.seated', for: $user));

        // The first tap moves nothing: the line above the cards is still there,
        // so no card is pulled up from under the thumb that tapped it.
        $this->travel(30)->seconds();
        $component->call('pick', $first->id, $first->game->home_team_id)
            ->assertSeeHtml('data-bowl-welcome');

        // Away and back is a new visit, and the seat has been said.
        $this->travel(30)->seconds();
        Livewire::actingAs($user)->test('bowl')
            ->assertDontSeeHtml('data-bowl-welcome');

        // A reader who arrives with a pick already made is never welcomed again.
        Livewire::actingAs($user)->test('bowl')
            ->assertDontSeeHtml('data-bowl-welcome')
            ->call('pick', $second->id, $second->game->home_team_id)
            ->assertDontSeeHtml('data-bowl-welcome');
    });
});

describe('nobody else\'s pick', function () {
    it('is never in the page or the payload before kickoff', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $me = bowlScreenPlayer();
        $them = bowlScreenPlayer(['first_name' => 'Peyton', 'last_name' => 'Manning']);

        $theirs = Pick::query()->create([
            'slate_game_id' => $slateGame->id, 'user_id' => $them->id,
            'picked_team_id' => $slateGame->game->home_team_id,
        ]);
        SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $them->id]);

        $state = [
            // `guess` is what the reader typed in the tiebreaker box.
            'bowl' => ['arrivedCode', 'openedAt', 'playedIds', 'view', 'refusals', 'firstName', 'lastName', 'email', 'linkSent', 'guess'],
            'bowl-standings' => ['scope', 'full', 'groupName', 'refusals'],
            'bowl-challenge' => ['refusals', 'guess'],
        ];

        foreach ($state as $screen => $keys) {
            $component = Livewire::actingAs($me)->test($screen);
            $html = $component->html();

            // Nothing on the page reads as picked, on either screen.
            expect($html)->not->toContain('data-picked="true"')
                ->not->toContain('aria-pressed="true"')
                ->not->toContain(', true)');

            // The payload holds the screen's own state and no pick at all.
            $data = $component->snapshot['data'];

            expect(array_keys($data))->toEqualCanonicalizing($keys)->and(json_encode($component->snapshot))->not->toContain('picked_team_id')
                ->not->toContain('"slate_game_id"');
        }

        // The same holds for the full page a browser is sent.
        foreach (['bowl', 'bowl.standings', 'bowl.challenge'] as $route) {
            $page = $this->actingAs($me)->get(route($route))->assertOk()->getContent();

            expect($page)->not->toContain('data-picked="true"')
                ->not->toContain('picked_team_id');
        }

        expect($theirs->fresh()->picked_team_id)->toBe($slateGame->game->home_team_id);
    });

    it('is not on the card after kickoff either: the screen reads the reader\'s own and no other', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $me = bowlScreenPlayer();
        $them = bowlScreenPlayer();

        Pick::query()->create([
            'slate_game_id' => $slateGame->id, 'user_id' => $them->id,
            'picked_team_id' => $slateGame->game->home_team_id,
        ]);

        $this->travelTo($slateGame->game->kickoff_at->addMinute());

        $card = bowlCardHtml(Livewire::actingAs($me)->test('bowl')->html(), $slateGame);

        expect(bowlPickedSides($card))->toBe(0)
            ->and($card)->toContain('data-bowl-result="none"');
    });
});

describe('the unconfirmed band', function () {
    it('names the deadline inside the window, offers a resend, and cannot be dismissed', function () {
        bowlScreen([6]);
        // Seated Dec 13 at 12:00 UTC: seven days on is Dec 20, 7:00am Eastern.
        $user = bowlScreenPlayer(['email_verified_at' => null]);

        $html = $this->actingAs($user)->get(route('bowl'))->assertOk()->getContent();

        expect($html)->toContain('data-bowl-confirm="window"')
            ->toContain(e(Voice::line('bowl.confirm.window', ['deadline' => 'Sun, Dec 20 at 7:00am ET'], $user)))
            ->toContain('data-verify-callout')
            ->toContain(route('verification.notice'))
            ->and(substr_count($html, 'data-verify-callout'))->toBe(1);

        $band = substr($html, strpos($html, 'data-bowl-confirm="window"'));
        $band = substr($band, 0, strpos($band, 'data-bowl-picks'));

        expect($band)->toContain('Resend')
            ->not->toContain('aria-label="Dismiss"')
            ->not->toContain('x-show="! dismissed"');
    });

    it('says the one thing past the window, and the cards stop taking taps', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer(['email_verified_at' => null], joined: now()->subDays(Bowl::CONFIRMATION_DAYS)->toDateTimeString());

        $html = $this->actingAs($user)->get(route('bowl'))->assertOk()->getContent();

        expect($html)->toContain('data-bowl-confirm="lapsed"')
            ->toContain(e(Voice::line('bowl.confirm.lapsed', for: $user)))
            ->not->toContain('data-bowl-confirm="window"')
            ->and(substr_count($html, 'data-verify-callout'))->toBe(1)
            // The game has not kicked: it is the entry that is closed, not the card's game.
            ->and(bowlCardHtml($html, $slateGame))->not->toContain('x-on:click="tap(');
    });

    it('is gone for a confirmed reader, and the cards take taps', function () {
        $slate = bowlScreen([6]);
        $user = bowlScreenPlayer(joined: now()->subDays(30)->toDateTimeString());

        $html = $this->actingAs($user)->get(route('bowl'))->assertOk()->getContent();

        expect($html)->not->toContain('data-bowl-confirm')
            ->not->toContain('data-verify-callout')
            ->and(bowlCardHtml($html, $slate->games->first()))->toContain('x-on:click="tap(');
    });

    it('leaves the callout\'s other hosts saying what they always said', function () {
        $user = User::factory()->create(['email_verified_at' => null]);

        // No replacements passed: the default line, unfilled and unchanged.
        Livewire::actingAs($user)->test('verify-callout')
            ->assertSet('bodyReplace', [])
            ->assertSee(Voice::line('verify.callout.body', for: $user));
    });
});

/*
 * SLICE 10, PART 3: what the UI audit added or reshaped. A first-time
 * visitor arrives on a phone by a link a friend sent; the screen has to say
 * what it is, what to tap and what they get before it asks for anything.
 */

/** The door's band: one div that holds no other div. */
function bowlHeroHtml(string $html): string
{
    expect($html)->toContain('data-bowl-hero');

    $at = strpos($html, 'data-bowl-hero');
    $from = substr($html, strrpos(substr($html, 0, $at), '<'));

    return substr($from, 0, strpos($from, '</div>'));
}

/** What the band states about the slate, in order. */
function bowlHeroFacts(string $html): array
{
    preg_match_all('/<li[^>]*>([^<]*)<\/li>/', bowlHeroHtml($html), $facts);

    return array_map('trim', $facts[1]);
}

describe('the band on the door', function () {
    it('says what the screen is, and what its slate can state, before it asks for a name', function () {
        // Three games on three days, Dec 15 to Dec 17 at 5:30pm ET.
        bowlScreen([6, 6, 6]);

        $html = $this->get(route('bowl'))->assertOk()->getContent();
        $band = bowlHeroHtml($html);

        expect($band)->toContain('data-bowl-hero-title>Bowl Pick&#039;em')
            ->toContain(e(Voice::line('bowl.pitch')))
            // The house's own door needs no line above its name.
            ->not->toContain('data-bowl-hero-eyebrow')
            ->and(bowlHeroFacts($html))->toBe(['3 games', 'Dec 15 – Dec 17'])
            // The band, then the door, then the slate.
            ->and(strpos($html, 'data-bowl-hero'))->toBeLessThan(strpos($html, 'data-bowl-door'))
            ->and(strpos($html, 'data-bowl-door'))->toBeLessThan(strpos($html, 'data-bowl-preview'))
            // The screen's heading is still the screen-reader one, so the
            // band's copy of it is not read a second time.
            ->and($html)->toContain('<h1 class="sr-only">Bowl Pick\'em</h1>')
            ->and($band)->toMatch('/aria-hidden="true"\s+data-bowl-hero-title/');
    });

    it('reads its dates off the slate, in Eastern time', function () {
        $slate = bowlScreen([6]);
        $game = $slate->games->first()->game;

        expect(bowlHeroFacts($this->get(route('bowl'))->getContent()))->toBe(['1 game', 'Dec 15']);

        // 03:00 UTC on the 17th is still the 16th in Knoxville.
        $game->update(['kickoff_at' => '2026-12-17 03:00:00']);

        expect(bowlHeroFacts($this->get(route('bowl'))->getContent()))->toBe(['1 game', 'Dec 16']);
    });

    it('titles a Bowl Group\'s door with the group, under the screen\'s own name', function () {
        bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();

        $band = bowlHeroHtml($this->get(route('bowl.group', ['code' => $group->code]))->assertOk()->getContent());

        expect($band)->toContain('data-bowl-hero-eyebrow>Bowl Pick&#039;em')
            ->toContain('data-bowl-hero-title>UT Work')
            ->toContain(e(Voice::line('bowl.pitch_group', ['group' => 'UT Work'])))
            // The group's name is the one a screen reader needs; the line
            // above it repeats the heading and is the one hidden.
            ->not->toMatch('/aria-hidden="true"\s+data-bowl-hero-title/')
            ->toMatch('/aria-hidden="true"\s+data-bowl-hero-eyebrow/');
    });

    it('keeps the house\'s band over a dead code, with the notice between it and the door', function () {
        bowlScreen([6]);

        $html = $this->get(route('bowl.group', ['code' => 'ZZZZZZZZ']))->assertOk()->getContent();

        expect(bowlHeroHtml($html))->toContain('data-bowl-hero-title>Bowl Pick&#039;em')
            ->not->toContain('data-bowl-hero-eyebrow')
            ->and(strpos($html, 'data-bowl-hero'))->toBeLessThan(strpos($html, 'data-bowl-dead-code'))
            ->and(strpos($html, 'data-bowl-dead-code'))->toBeLessThan(strpos($html, 'data-bowl-door'));
    });

    it('is the whole page while the bowl is not open, with nothing to state and nothing to tap', function () {
        bowlSlate([6]);

        expect(Bowl::isOpen())->toBeFalse();

        $html = $this->get(route('bowl'))->assertOk()->getContent();
        $band = bowlHeroHtml($html);

        expect($band)->toContain('data-bowl-closed')
            ->toContain('data-bowl-hero-title>Bowl Pick&#039;em')
            ->toContain(e(Voice::line('bowl.closed')))
            ->not->toContain('data-bowl-facts')
            ->and($html)->not->toContain('data-bowl-door')
            ->not->toContain('data-bowl-preview');
    });

    it('is not on a seated reader\'s screen, which starts with its bar', function () {
        bowlScreen([6]);

        $html = $this->actingAs(bowlScreenPlayer())->get(route('bowl'))->assertOk()->getContent();

        expect($html)->not->toContain('data-bowl-hero')
            ->toContain('data-bowl-bar>');
    });
});

describe('the door', function () {
    it('is three fields and one action sized for a thumb, and says what it costs', function () {
        bowlScreen([6]);

        $html = $this->get(route('bowl'))->assertOk()->getContent();
        $form = substr($html, strpos($html, 'data-bowl-door'));
        $form = substr($form, 0, strpos($form, '</form>'));

        // The names share a row at every width: the button is on a phone's first screen.
        expect($form)->toContain('grid grid-cols-2 gap-3')
            ->not->toContain('grid-cols-1')
            // Three fields at 44px, one button at 48.
            ->and(substr_count($form, 'min-h-11'))->toBe(3)
            ->and(substr_count($form, 'min-h-12'))->toBe(1)
            ->and(substr_count($form, 'type="submit"'))->toBe(1)
            ->and($form)->toContain('data-bowl-promise')
            ->toContain(e(Voice::line('bowl.door.promise')));
    });

    it('says the slate under it is a preview', function () {
        bowlScreen([6]);

        $html = $this->get(route('bowl'))->assertOk()->getContent();
        $preview = substr($html, strpos($html, 'data-bowl-preview'));

        expect($preview)->toContain('The slate')
            ->toContain(e(Voice::line('bowl.preview')))
            // The line is above the first card, not under the last.
            ->and(strpos($preview, 'data-bowl-preview-note'))->toBeLessThan(strpos($preview, 'data-bowl-game='));
    });

    it('promises nothing the door does not do', function (ContentRating $rating) {
        $line = Voice::line('bowl.door.promise', for: User::factory()->make(['content_rating' => $rating]));

        // Free, no password, one email: all three, in every register.
        expect(Str::lower($line))->toContain('free')
            ->toContain('no password')
            ->toContain('one email');
    })->with(ContentRating::cases());
});

describe('the lines slice 10 added', function () {
    it('has all three registers, each its own', function (string $key) {
        $lines = collect(ContentRating::cases())
            ->map(fn (ContentRating $rating) => Voice::line($key, for: User::factory()->make(['content_rating' => $rating])));

        expect($lines->filter()->count())->toBe(3)
            ->and($lines->unique()->count())->toBe(3);
    })->with(['bowl.door.promise', 'bowl.preview', 'bowl.how', 'bowl.groups.invite']);

    it('puts the instruction first when it says how a pick is made', function (ContentRating $rating) {
        $line = Voice::line('bowl.how', for: User::factory()->make(['content_rating' => $rating]));

        // Tap, it saves, it can change until kickoff: never eaten by the joke.
        expect($line)->toStartWith('Tap a team')
            ->toContain('saves')
            ->toContain('until that game kicks off');
    })->with(ContentRating::cases());

    it('leads a group\'s invite row with the plain word, short enough for one line at 390px', function (ContentRating $rating) {
        $line = Voice::line('bowl.groups.invite', for: User::factory()->make(['content_rating' => $rating]));

        expect($line)->toStartWith('Invite')
            ->and(mb_strlen($line))->toBeLessThanOrEqual(44);
    })->with(ContentRating::cases());
});

describe('a first seated visit', function () {
    it('is told how a pick is made, and keeps being told for the visit', function () {
        $slate = bowlScreen([6, 6]);
        [$first] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl')
            ->assertSeeHtml('data-bowl-how')
            ->assertSee(Voice::line('bowl.how', for: $user));

        // The line is inside the welcome: the first tap moves nothing.
        $welcome = substr($component->html(), strpos($component->html(), 'data-bowl-welcome'));

        expect(strpos($welcome, 'data-bowl-how'))->toBeLessThan(strpos($welcome, 'data-bowl-game='));

        $this->travel(30)->seconds();
        $component->call('pick', $first->id, $first->game->home_team_id)
            ->assertSeeHtml('data-bowl-how');

        // The next visit knows.
        $this->travel(30)->seconds();
        Livewire::actingAs($user)->test('bowl')
            ->assertDontSeeHtml('data-bowl-how');
    });

    it('is not told to tap where a tap does not count', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer(['email_verified_at' => null], joined: now()->subDays(Bowl::CONFIRMATION_DAYS)->toDateTimeString());

        Livewire::actingAs($user)->test('bowl')
            ->assertSeeHtml('data-bowl-welcome')
            ->assertDontSeeHtml('data-bowl-how');
    });
});

describe('the running count', function () {
    /** The count row's own HTML, tag and all: spans and a link, so it ends at its first closing div. */
    function bowlCountHtml(string $html): string
    {
        $at = strpos($html, 'data-bowl-count>');
        $row = substr($html, strrpos(substr($html, 0, $at), '<'));

        return substr($row, 0, strpos($row, '</div>'));
    }

    it('lights a bulb as each pick goes in, in a bar that stays on screen', function () {
        $slate = bowlScreen([6, 6, 6]);
        [$first, $second, $third] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        expect(bowlBulbs($component->html()))->toBe(['open', 'open', 'open'])
            ->and($component->html())->toMatch('/<div class="sticky top-\[var\(--chrome-offset\)\][^"]*" data-bowl-lit/');

        // The bulb for the game tapped, on the very render that saves it.
        $component->call('pick', $second->id, $second->game->home_team_id);

        expect(bowlBulbs($component->html()))->toBe(['open', 'picked', 'open']);

        $component->call('pick', $first->id, $first->game->home_team_id)
            ->call('pick', $third->id, $third->game->away_team_id);

        expect(bowlBulbs($component->html()))->toBe(['picked', 'picked', 'picked'])
            // The bulbs are hidden from assistive tech; the words say it.
            ->and(bowlCountHtml($component->html()))->toContain('All 3 picked');
    });

    it('says so when there is nothing to pick, and is the same row either way', function () {
        $slate = bowlScreen([6]);
        $user = bowlScreenPlayer();

        $open = bowlCountHtml(Livewire::actingAs($user)->test('bowl')->html());

        $this->travelTo($slate->games->first()->game->kickoff_at->addMinute());

        $none = bowlCountHtml(Livewire::actingAs($user)->test('bowl')->html());

        expect($none)->toContain('No games to pick right now')
            // One height, whatever it says: a pick changes its words, never its box.
            ->and($open)->toContain('min-h-11')
            ->and($none)->toContain('min-h-11');
    });

    it('leads to the game being played, and to the fold once none is and every pick is in', function () {
        $slate = bowlScreen([6, 6]);
        [$first, $second] = $slate->games->all();
        $user = bowlScreenPlayer();

        // Nothing has kicked: nothing to lead to.
        expect(Livewire::actingAs($user)->test('bowl')->html())->not->toContain('data-bowl-jump');

        $this->travelTo($first->game->kickoff_at->addMinutes(20));
        $first->game->update(['status' => 'in']);

        $html = Livewire::actingAs($user)->test('bowl')->html();
        $row = bowlCountHtml($html);

        expect($row)->toContain('data-bowl-jump')
            ->toContain('href="#bowl-on-now"')
            // A thumb's worth, in a row that is already that tall.
            ->toContain('min-h-11')
            ->and(preg_replace('/\s+/', ' ', strip_tags($row)))->toContain('1 live')
            ->and(bowlZoneHtml($html, 'on-now'))->toContain('id="bowl-on-now"')
            // It stops under the sticky bar, not behind it.
            ->toContain('scroll-mt-[calc(var(--chrome-offset)+6rem)]');

        $first->game->update(['status' => 'post', 'completed' => true, 'home_score' => 3, 'away_score' => 9]);

        // With a game left to pick, the row's one link is Next: the fold is
        // the first thing on the list.
        $component = Livewire::actingAs($user)->test('bowl');

        expect(bowlCountHtml($component->html()))->toContain('data-bowl-next')->not->toContain('data-bowl-jump');

        $component->call('pick', $second->id, $second->game->home_team_id);
        $html = $component->html();
        $row = bowlCountHtml($html);

        expect(preg_replace('/\s+/', ' ', strip_tags($row)))->toContain('Played 1')
            ->not->toContain('live')
            ->and($row)->toContain('href="#bowl-played"')
            ->toContain('x-on:click.prevent="$dispatch(\'bowl-show-played\')"')
            // The fold is the link's target and opens on its event. x-show
            // opens a frame late, so the scroll waits for that frame.
            ->and(bowlZoneHtml($html, 'played'))->toContain('id="bowl-played"')
            ->toContain('x-on:bowl-show-played.window="open = true; $nextTick(() => requestAnimationFrame(')
            ->toContain('scroll-mt-[calc(var(--chrome-offset)+6rem)]');
    });
});

describe('the page a confirmation lands on', function () {
    it('says the confirmation worked, in a slot no later morph can empty', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer();

        // No flash: an ordinary visit has the slot and nothing in it.
        expect(Livewire::actingAs($user)->test('bowl')->html())
            ->toContain('data-bowl-verified-slot')
            ->not->toContain('data-bowl-verified>');

        session()->flash('verify.moment', true);

        $html = Livewire::actingAs($user)->test('bowl')
            ->assertSee(Voice::line('verify.celebration.bowl', for: $user))
            ->html();

        // The flash is one request long and the row sits above the cards, so
        // the row is the browser's to keep: `wire:ignore` on a slot that is
        // no box when it is empty. It is above the cards.
        expect($html)->toMatch('/<div wire:ignore class="contents" data-bowl-verified-slot>.*?data-bowl-verified>/s')
            ->and(strpos($html, 'data-bowl-verified>'))->toBeLessThan(strpos($html, 'data-bowl-picks'));

        // The screen holds no state for it: nothing was added to the payload.
        expect(json_encode(Livewire::actingAs($user)->test('bowl')->snapshot['data']))->not->toContain('onfirm');
    });

    it('lands a bowl player on the bowl screen, told', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer(['email_verified_at' => null]);

        $link = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->getEmailForVerification()),
        ]);

        $this->actingAs($user)->get($link)->assertRedirect(route('bowl'));

        $html = $this->get(route('bowl'))->assertOk()->getContent();

        expect($user->fresh()->hasVerifiedEmail())->toBeTrue()
            ->and($html)->toContain('data-bowl-verified>')
            ->toContain(e(Voice::line('verify.celebration.bowl', for: $user)))
            // The band that asked for it is gone in the same breath.
            ->not->toContain('data-bowl-confirm=')
            // And the next load is an ordinary one.
            ->and($this->get(route('bowl'))->getContent())->not->toContain('data-bowl-verified>');
    });

    it('says nothing to a reader who is still unconfirmed', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer(['email_verified_at' => null]);

        session()->flash('verify.moment', true);

        expect(Livewire::actingAs($user)->test('bowl')->html())
            ->not->toContain('data-bowl-verified>')
            ->toContain('data-bowl-confirm="window"');
    });
});

describe('a small control', function () {
    it('gets a 44px target that takes no room and moves nothing', function () {
        $read = fn (string $view): string => file_get_contents(resource_path('views/'.$view));

        // Each is a ::after on the control itself: the hit area grows, the
        // box and everything around it stay where they were.
        expect($read('components/bowl-card.blade.php'))->toContain('after:absolute after:-inset-2.5')   // the 24px chevron: 44
            ->and($read('components/plate.blade.php'))->toContain('after:absolute after:inset-x-0 after:-inset-y-1')   // 38px tabs: 46
            ->and($read('components/filter-menu.blade.php'))->toContain('after:absolute after:inset-x-0 after:-inset-y-1')   // 36px trigger: 44
            ->and($read('livewire/verify-callout.blade.php'))->toContain('after:absolute after:-inset-x-2 after:-inset-y-4')   // 15px word: 47
            ->and($read('partials/bowl-played.blade.php'))->toContain('min-h-12');
    });

    it('is drawn dark enough to see on a light card', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();

        // Kicked off with no pick: the row a reader most needs to be able to read.
        $this->travelTo($slateGame->game->kickoff_at->addMinute());

        $card = bowlCardHtml(Livewire::actingAs($user)->test('bowl')->html(), $slateGame);

        // zinc-400 is 2.5:1 on a light card: under what type needs (4.5) and
        // under what a link's only mark needs (3). Night keeps zinc-400.
        expect($card)->toContain('<span class="font-medium text-zinc-500 dark:text-zinc-400" data-bowl-result="none">No pick · 0</span>')
            ->toMatch('/<a\b[^>]*class="[^"]*\btext-zinc-500\b[^"]*\bdark:text-zinc-400\b[^"]*"[^>]*aria-label=/s')
            ->not->toMatch('/<a\b[^>]*class="[^"]*(?<![:-])\btext-zinc-400\b/');
    });

    it('is on the card a seated reader taps', function () {
        $slate = bowlScreen([6]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slate->games->first());
        $link = substr($card, strpos($card, '<a'));
        $link = substr($link, 0, strpos($link, '</a>'));

        expect($link)->toContain('wire:navigate')
            ->toContain('relative')
            ->toContain('after:absolute after:-inset-2.5');
    });
});
