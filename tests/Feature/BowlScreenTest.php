<?php

use App\Enums\ContentRating;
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
use App\Support\BowlBoard;
use App\Support\Voice;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * THE BOWL SCREEN (bowl-pickem.md, slice 6): the door's screen grown into
 * three tabs — Picks, Standings, Groups — with a read-only slate under the
 * guest's door. Slice 5's tests own the door and the seat; these own what a
 * seated reader does next.
 *
 * Every card assertion is scoped to that card's own HTML (bowlCardHtml), so
 * a needle can only be satisfied by the game it names.
 */

/** The bowl pick'em open, two days before its first kickoff: one game per tier given. */
function bowlScreen(array $tiers = [6], bool $lined = true): Slate
{
    $slate = bowlSlate($tiers, $lined);

    test()->travelTo('2026-12-13 12:00:00');
    config(['cfb.bowl_open' => true]);

    expect(Bowl::isOpen())->toBeTrue();

    return $slate->load('games.game');
}

/** Somebody seated in the bowl house: no handle, confirmed unless told otherwise. */
function bowlScreenPlayer(array $attributes = [], ?string $joined = null): User
{
    [$house] = bowlHouse();

    $user = User::factory()->create(['handle' => null, 'first_name' => 'Pat', 'last_name' => 'Summitt', ...$attributes]);
    $seat = GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

    if ($joined !== null) {
        $seat->forceFill(['created_at' => $joined])->save();
    }

    return $user;
}

/** One card's own HTML and nothing after it: a card holds no <section>. */
function bowlCardHtml(string $html, SlateGame|int $slateGame): string
{
    $id = $slateGame instanceof SlateGame ? $slateGame->id : $slateGame;
    $marker = 'data-bowl-game="'.$id.'"';

    expect($html)->toContain($marker);

    $at = strpos($html, $marker);
    $card = substr($html, strrpos(substr($html, 0, $at), '<'));

    return substr($card, 0, strpos($card, '</section>') ?: strlen($card));
}

/** One zone's own HTML: `to-pick`, `picked` or `played`. */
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
            ->not->toContain('wire:key="bowl-view-picks"')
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

describe('the three tabs', function () {
    it('opens on Picks and holds exactly three, through x-plate', function () {
        bowlScreen([6]);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')
            ->assertSet('view', 'picks')
            ->html();

        expect($html)->toContain('wire:key="bowl-view-picks"')
            ->toContain('wire:key="bowl-view-standings"')
            ->toContain('wire:key="bowl-view-groups"')
            ->and(substr_count($html, 'wire:key="bowl-view-'))->toBe(3)
            ->and($html)->toContain('data-bowl-picks')
            ->not->toContain('data-bowl-standings')
            ->not->toContain('data-bowl-groups');
    });

    it('opens the tab the URL names, and reads a made-up one as Picks', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer();

        Livewire::withQueryParams(['view' => 'standings'])->actingAs($user)->test('bowl')
            ->assertSet('view', 'standings')
            ->assertSeeHtml('data-bowl-standings')
            ->assertDontSeeHtml('data-bowl-picks');

        Livewire::withQueryParams(['view' => 'nonsense'])->actingAs($user)->test('bowl')
            ->assertSet('view', 'picks')
            ->assertSeeHtml('data-bowl-picks');

        // The hook normalizes what #[Url] hydration never passes through it.
        Livewire::actingAs($user)->test('bowl')
            ->set('view', 'nonsense')
            ->assertSet('view', 'picks')
            ->set('view', 'groups')
            ->assertSeeHtml('data-bowl-groups');
    });

    it('reads standings only while the Standings tab is showing', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer();

        $reads = 0;
        DB::listen(function ($query) use (&$reads) {
            $reads += str_contains($query->sql, 'slate_entries') ? 1 : 0;
        });

        Livewire::actingAs($user)->test('bowl');
        expect($reads)->toBe(0);

        Livewire::withQueryParams(['view' => 'standings'])->actingAs($user)->test('bowl');
        expect($reads)->toBeGreaterThan(0);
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
    it('shows the line and its date, and the upset chip on the Undercard underdog only', function () {
        $slate = bowlScreen([6, 5]);
        [$undercard, $mainCard] = $slate->games->all();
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
            ->and($card)->toContain('+2 upset')
            ->and(strpos($awaySide, 'data-bowl-upset'))->toBeLessThan(strpos($awaySide, '</button>'))
            ->and(str_contains(substr($homeSide, 0, strpos($homeSide, '</button>')), 'data-bowl-upset'))->toBeFalse();

        // The Main Card shows its line and pays no upset.
        expect(bowlCardHtml($html, $mainCard))->toContain('data-bowl-line')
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
            ->toContain('Undercard · 2 pts')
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
            ->toContain('Undercard · 2 pts')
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
     * THE LINE MOVES UNTIL KICKOFF (decided 2026-12-11). The card says so
     * exactly where it changes what a pick pays: an Undercard game whose
     * upset chip can still change sides.
     */
    it('says the line can still move, on the cards where that changes what a pick pays', function () {
        $slate = bowlScreen([6, 5]);
        [$undercard, $mainCard] = $slate->games->all();

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html();
        $line = function (SlateGame $slateGame) use ($html): string {
            $card = bowlCardHtml($html, $slateGame);

            return preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line'))));
        };

        expect(bowlCardHtml($html, $undercard))->toContain('data-bowl-line="open"')
            ->and($line($undercard))->toContain('· as of Dec 8 · moves until kickoff')
            // No chip on the Main Card, so nothing there can change sides.
            ->and(bowlCardHtml($html, $mainCard))->toContain('data-bowl-line="open"')
            ->and($line($mainCard))->toContain('· as of Dec 8')->not->toContain('moves until kickoff');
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
            ->not->toContain('moves until kickoff')
            ->not->toContain('Closing line');
    });

    it('states a closed line as the closing line, and puts the chip on the closing underdog', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $game = $slateGame->game;
        Team::query()->whereKey($game->home_team_id)->update(['location' => 'Tulsa']);
        Team::query()->whereKey($game->away_team_id)->update(['location' => 'Toledo']);

        // Tulsa −6.5 all week. It closed Toledo −1.5.
        $this->travelTo($game->kickoff_at->addHours(5));
        $game->update(['status' => 'post', 'completed' => true, 'home_score' => 24, 'away_score' => 14]);
        bowlClosed($slateGame, ['spread' => 1.5, 'market_spread' => 1.5, 'favorite_team_id' => $game->away_team_id]);

        $card = bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame);
        $text = preg_replace('/\s+/', ' ', strip_tags(substr($card, strpos($card, 'data-bowl-line'))));

        // No date and nothing left to move: this is the line the bonus is paid against.
        expect($card)->toContain('data-bowl-line="closed"')
            ->and($text)->toContain('Closing line: Toledo −1.5')
            ->not->toContain('as of')
            ->not->toContain('moves until kickoff');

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
            ->not->toContain('moves until kickoff')
            ->and($card)->not->toContain('data-bowl-upset');
    })->with([
        'still open' => [false, "Line: Pick'em · as of Dec 8"],
        'closed' => [true, "Closing line: Pick'em"],
    ]);
});

describe('a card', function () {
    it('names the bowl, its heading and what it pays', function (int $tier, string $reads) {
        $slate = bowlScreen([$tier]);
        $slateGame = $slate->games->first();
        $slateGame->game->update(['note' => 'Snoop Dogg Arizona Bowl']);

        $text = preg_replace('/\s+/', ' ', strip_tags(
            bowlCardHtml(Livewire::actingAs(bowlScreenPlayer())->test('bowl')->html(), $slateGame)
        ));

        expect($text)->toContain('Snoop Dogg Arizona Bowl')->toContain($reads);
    })->with([
        'the title game' => [1, 'Playoff · 20 pts'],
        'a semifinal' => [2, 'Playoff · 12 pts'],
        'a quarterfinal' => [3, 'Playoff · 8 pts'],
        'the first round' => [4, 'Playoff · 5 pts'],
        'the Main Card' => [5, 'Main Card · 5 pts'],
        'the Undercard' => [6, 'Undercard · 2 pts'],
    ]);

    it('prints a graded pick\'s result, and an absent one as no pick', function () {
        $slate = bowlScreen([6, 6]);
        [$won, $missed] = $slate->games->all();
        $user = bowlScreenPlayer();

        Pick::query()->create([
            'slate_game_id' => $won->id, 'user_id' => $user->id,
            'picked_team_id' => $won->game->away_team_id, 'result' => Pick::WIN, 'points' => 4,
        ]);

        foreach ([$won, $missed] as $slateGame) {
            $slateGame->game->update(['kickoff_at' => now()->subHours(5), 'status' => 'post', 'completed' => true, 'home_score' => 10, 'away_score' => 24]);
        }

        $html = Livewire::actingAs($user)->test('bowl')->html();

        expect(bowlCardHtml($html, $won))->toContain('data-bowl-result="win"')
            ->and(strip_tags(bowlCardHtml($html, $won)))->toContain('+4')->toContain('Final')
            ->and(bowlCardHtml($html, $missed))->toContain('data-bowl-result="none"')
            ->and(strip_tags(bowlCardHtml($html, $missed)))->toContain('No pick · 0');
    });

    it('loads every team column the card reads', function () {
        // No feature test can catch a missing eager load (lazy loading only
        // throws outside tests), so the columns are pinned at the source.
        $screen = file_get_contents(resource_path('views/livewire/bowl.blade.php'));

        preg_match("/TEAM_COLUMNS = '([^']+)'/", $screen, $columns);
        $loaded = explode(',', $columns[1] ?? '');

        expect($loaded)->toContain('id', 'slug', 'location', 'display_name', 'short_display_name', 'logo', 'logo_dark', 'color', 'alt_color', 'header_style')
            ->and($screen)->toContain('"games.game.homeTeam:{$team}"')
            ->toContain('"games.game.awayTeam:{$team}"');
    });
});

describe('the Picks tab', function () {
    it('puts the next unpicked game first, by day, and folds played games away', function () {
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

        $toPick = bowlZoneHtml($html, 'to-pick');
        $picked = bowlZoneHtml($html, 'picked');
        $played = bowlZoneHtml($html, 'played');

        expect(bowlCardOrder($toPick))->toBe([$third->id, $fourth->id])
            ->and(bowlCardOrder($picked))->toBe([$second->id])
            ->and(bowlCardOrder($played))->toBe([$first->id])
            // The zones come in that order, and the next unpicked game leads the page.
            ->and(bowlCardOrder($html))->toBe([$third->id, $fourth->id, $second->id, $first->id])
            // By day, in Eastern time.
            ->and($toPick)->toContain('data-bowl-day="2026-12-17"')->toContain('Thu, Dec 17')
            ->toContain('data-bowl-day="2026-12-18"')->toContain('Fri, Dec 18')
            // Folded: closed until asked, and the cards are in the DOM behind it.
            ->and($played)->toContain('x-data="{ open: false }"')
            ->toContain('aria-expanded="false"')
            ->toContain('x-show="open"')
            ->and(preg_replace('/\s+/', ' ', strip_tags($played)))->toContain('Played 1 game');
    });

    it('keeps a card where it was tapped until the tab is opened again', function () {
        $slate = bowlScreen([6, 6]);
        [$first, $second] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        $this->travel(30)->seconds();
        $component->call('pick', $first->id, $first->game->home_team_id);

        // Picked on this visit: it stays in To pick, under the thumb that tapped it.
        expect(bowlCardOrder(bowlZoneHtml($component->html(), 'to-pick')))->toBe([$first->id, $second->id])
            ->and(bowlZoneHtml($component->html(), 'picked'))->toBe('');

        // Away to another tab and back is a new visit: now it is filed.
        $this->travel(30)->seconds();
        $component->set('view', 'standings')->set('view', 'picks');

        expect(bowlCardOrder(bowlZoneHtml($component->html(), 'to-pick')))->toBe([$second->id])
            ->and(bowlCardOrder(bowlZoneHtml($component->html(), 'picked')))->toBe([$first->id]);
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
        $component->set('view', 'standings')->set('view', 'picks')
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

        foreach (['picks', 'standings', 'groups'] as $view) {
            $component = Livewire::withQueryParams(['view' => $view])->actingAs($me)->test('bowl');
            $html = $component->html();

            // Nothing on the page reads as picked, on any tab.
            expect($html)->not->toContain('data-picked="true"')
                ->not->toContain('aria-pressed="true"')
                ->not->toContain(', true)');

            // The payload holds the screen's own state and no pick at all.
            $data = $component->snapshot['data'];

            expect(array_keys($data))->toEqualCanonicalizing([
                'arrivedCode', 'firstName', 'lastName', 'email', 'groupName', 'linkSent',
                'view', 'scope', 'refusals', 'openedAt',
            ])->and(json_encode($component->snapshot))->not->toContain('picked_team_id')
                ->not->toContain('"slate_game_id"');
        }

        // The same holds for the full page a browser is sent.
        $page = $this->actingAs($me)->get(route('bowl'))->assertOk()->getContent();

        expect($page)->not->toContain('data-picked="true"')
            ->not->toContain('picked_team_id')
            ->and($theirs->fresh()->picked_team_id)->toBe($slateGame->game->home_team_id);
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

describe('the Standings tab', function () {
    /** A seated entrant with one graded pick worth `$points`. */
    function bowlScreenEntrant(Slate $slate, int $points, array $attributes = []): User
    {
        $user = bowlScreenPlayer($attributes);
        $slateGame = $slate->games->first();

        SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $user->id]);
        Pick::query()->create([
            'slate_game_id' => $slateGame->id, 'user_id' => $user->id,
            'picked_team_id' => $slateGame->game->home_team_id,
            'result' => $points > 0 ? Pick::WIN : Pick::LOSS, 'points' => $points,
        ]);

        return $user;
    }

    /** One standings row's text, by user. */
    function bowlRowText(string $html, User $user): string
    {
        $marker = 'data-bowl-row="'.$user->id.'"';

        expect($html)->toContain($marker);

        $row = substr($html, strpos($html, $marker));

        return trim(preg_replace('/\s+/', ' ', strip_tags('<li '.substr($row, 0, strpos($row, '</li>')))));
    }

    it('prints BowlBoard\'s rows: rank, first name and last initial, points, correct of played', function () {
        $slate = bowlScreen([6]);

        $leader = bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $me = bowlScreenEntrant($slate, 2, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        $last = bowlScreenEntrant($slate, 0, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();

        // The order and the numbers are BowlBoard's own.
        $board = BowlBoard::rows($slate);
        preg_match_all('/data-bowl-row="(\d+)"/', $html, $rendered);

        expect(array_map('intval', $rendered[1]))->toBe($board->map(fn ($row) => $row['user']->id)->all())
            ->toBe([$leader->id, $me->id, $last->id])
            ->and(bowlRowText($html, $leader))->toBe('1 Peyton M. 1 of 1 correct 4 points')
            ->and(bowlRowText($html, $me))->toBe('2 Pat S. 1 of 1 correct 2 points')
            ->and(bowlRowText($html, $last))->toBe('3 Al W. 0 of 1 correct 0 points')
            // The reader's own row is the marked one.
            ->and(substr_count($html, 'data-bowl-me'))->toBe(1)
            ->and(strpos($html, 'data-bowl-me'))->toBeGreaterThan(strpos($html, 'data-bowl-row="'.$me->id.'"'))
            ->toBeLessThan(strpos($html, 'data-bowl-row="'.$last->id.'"'));
    });

    it('marks an unconfirmed entry inside its window, and drops it past the window', function () {
        $slate = bowlScreen([6]);

        $me = bowlScreenEntrant($slate, 4);
        $late = bowlScreenEntrant($slate, 2, ['first_name' => 'Late', 'last_name' => 'Confirmer', 'email_verified_at' => null]);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();

        expect(bowlRowText($html, $late))->toContain('Late C.')->toContain('Unconfirmed')
            ->and(bowlRowText($html, $me))->not->toContain('Unconfirmed')
            ->and(substr_count($html, 'data-bowl-unconfirmed'))->toBe(1);

        $this->travel(Bowl::CONFIRMATION_DAYS + 1)->days();

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();

        expect($html)->not->toContain('data-bowl-row="'.$late->id.'"')
            ->toContain('data-bowl-row="'.$me->id.'"');
    });

    it('asks nobody but BowlBoard and Bowl who counts', function () {
        // The screen formats rows. A second opinion about who counts — the
        // entries table, the verified column, the window's length — would
        // be one more place for the pick action and the standings to
        // disagree, so none of them may appear in it.
        $screen = file_get_contents(resource_path('views/livewire/bowl.blade.php'));

        expect($screen)->toContain('BowlBoard::rows($this->slate, $this->standingsGroup)')
            ->toContain('Bowl::entryCounts(auth()->user(), $this->mySeat)')
            ->not->toContain('SlateEntry')
            ->not->toContain('email_verified_at')
            ->not->toContain('CONFIRMATION_DAYS')
            ->not->toContain('addDays(');
    });

    it('shows one of the reader\'s own Bowl Groups, and only its members', function () {
        $slate = bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();

        $me = bowlScreenEntrant($slate, 2);
        $teammate = bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $outsider = bowlScreenEntrant($slate, 6, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        foreach ([$me, $teammate] as $member) {
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $member->id]);
        }

        $component = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl');

        // Overall first: everybody.
        expect($component->html())->toContain('data-bowl-row="'.$outsider->id.'"');

        $html = $component->set('scope', $group->code)->html();

        preg_match_all('/data-bowl-row="(\d+)"/', $html, $rendered);

        expect(array_map('intval', $rendered[1]))->toBe([$teammate->id, $me->id])
            ->and(bowlRowText($html, $teammate))->toStartWith('1 Peyton M.');
    });

    it('opens a group\'s own link on that group\'s standings', function () {
        $slate = bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();
        $me = bowlScreenEntrant($slate, 2);
        $outsider = bowlScreenEntrant($slate, 6);

        Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl', ['code' => $group->code])
            ->assertSet('scope', $group->code)
            ->assertSeeHtml('data-bowl-row="'.$me->id.'"')
            ->assertDontSeeHtml('data-bowl-row="'.$outsider->id.'"');
    });

    it('reads a group the reader is not in as Overall', function () {
        $slate = bowlScreen([6]);
        $theirs = Group::factory()->bowlGroup('Not Mine')->create();
        $me = bowlScreenEntrant($slate, 2);
        $member = bowlScreenEntrant($slate, 6);
        GroupMember::factory()->create(['group_id' => $theirs->id, 'user_id' => $member->id]);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')
            ->set('scope', $theirs->code)
            ->html();

        // Overall: both rows, not the other group's one.
        expect($html)->toContain('data-bowl-row="'.$me->id.'"')
            ->toContain('data-bowl-row="'.$member->id.'"');
    });

    it('says so when nobody is on the standings yet', function () {
        bowlScreen([6]);
        $me = bowlScreenPlayer();

        Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')
            ->assertSeeHtml('data-bowl-standings-empty')
            ->assertSee(Voice::line('bowl.standings.empty', for: $me));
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

describe('the Groups tab', function () {
    it('lists the reader\'s Bowl Groups with their links, and the way to start one', function () {
        bowlScreen([6]);
        $mine = Group::factory()->bowlGroup('UT Work')->create();
        $other = Group::factory()->bowlGroup('Not Mine')->create();
        $user = bowlScreenPlayer();
        GroupMember::factory()->create(['group_id' => $mine->id, 'user_id' => $user->id]);

        $html = Livewire::withQueryParams(['view' => 'groups'])->actingAs($user)->test('bowl')->html();

        expect($html)->toContain('data-bowl-group="'.$mine->code.'"')
            // The share panel prints the link without its scheme.
            ->toContain(Str::after(route('bowl.group', ['code' => $mine->code]), '://'))
            ->toContain('data-bowl-start')
            ->not->toContain('data-bowl-group="'.$other->code.'"');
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

    it('is not on a seated reader\'s screen, which starts with its tabs', function () {
        bowlScreen([6]);

        $html = $this->actingAs(bowlScreenPlayer())->get(route('bowl'))->assertOk()->getContent();

        expect($html)->not->toContain('data-bowl-hero')
            ->toContain('wire:key="bowl-view-picks"');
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

        expect(strpos($welcome, 'data-bowl-how'))->toBeLessThan(strpos($welcome, 'data-bowl-count'));

        $this->travel(30)->seconds();
        $component->call('pick', $first->id, $first->game->home_team_id)
            ->assertSeeHtml('data-bowl-how');

        // The next visit knows.
        $this->travel(30)->seconds();
        $component->set('view', 'standings')->set('view', 'picks')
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
    /** The bar's percentage, or null where no bar is drawn. */
    function bowlProgress(string $html): ?int
    {
        return preg_match('/data-bowl-progress="(\d+)"/', $html, $found) === 1 ? (int) $found[1] : null;
    }

    /** The count row's own HTML, tag and all: spans and a link, so it ends at its first closing div. */
    function bowlCountHtml(string $html): string
    {
        $at = strpos($html, 'data-bowl-count>');
        $row = substr($html, strrpos(substr($html, 0, $at), '<'));

        return substr($row, 0, strpos($row, '</div>'));
    }

    it('fills a bar as the picks go in', function () {
        $slate = bowlScreen([6, 6, 6]);
        [$first, $second, $third] = $slate->games->all();
        $user = bowlScreenPlayer();

        $component = Livewire::actingAs($user)->test('bowl');

        expect(bowlProgress($component->html()))->toBe(0)
            ->and(bowlCountHtml($component->html()))->toContain('style="width: 0%"');

        $component->call('pick', $first->id, $first->game->home_team_id);

        expect(bowlProgress($component->html()))->toBe(33)
            ->and(bowlCountHtml($component->html()))->toContain('style="width: 33%"')
            ->toContain('bg-blue-600');

        $component->call('pick', $second->id, $second->game->home_team_id)
            ->call('pick', $third->id, $third->game->away_team_id);

        // Full, and in the color the words beside it turn.
        expect(bowlProgress($component->html()))->toBe(100)
            ->and(bowlCountHtml($component->html()))->toContain('All 3 picked')
            ->toContain('bg-emerald-600')
            ->not->toContain('bg-blue-600');
    });

    it('draws no bar when there is nothing to pick, and is the same row either way', function () {
        $slate = bowlScreen([6]);
        $user = bowlScreenPlayer();

        $open = bowlCountHtml(Livewire::actingAs($user)->test('bowl')->html());

        $this->travelTo($slate->games->first()->game->kickoff_at->addMinute());

        $none = bowlCountHtml(Livewire::actingAs($user)->test('bowl')->html());

        expect($none)->toContain('No games to pick right now')
            ->not->toContain('data-bowl-progress')
            // One height, whatever it says: a pick changes its words, never its box.
            ->and($open)->toContain('min-h-11')
            ->and($none)->toContain('min-h-11');
    });

    it('leads down to the played games once one has kicked, and says when one is live', function () {
        $slate = bowlScreen([6, 6]);
        [$first] = $slate->games->all();
        $user = bowlScreenPlayer();

        // Nothing has kicked: no fold, and nothing to lead to.
        expect(Livewire::actingAs($user)->test('bowl')->html())->not->toContain('data-bowl-jump');

        $this->travelTo($first->game->kickoff_at->addMinutes(20));
        $first->game->update(['status' => 'in']);

        $html = Livewire::actingAs($user)->test('bowl')->html();
        $row = bowlCountHtml($html);

        expect($row)->toContain('data-bowl-jump')
            ->toContain('href="#bowl-played"')
            ->toContain('x-on:click.prevent="$dispatch(\'bowl-show-played\')"')
            // A thumb's worth, in a row that is already that tall.
            ->toContain('min-h-11')
            ->and(preg_replace('/\s+/', ' ', strip_tags($row)))->toContain('1 live')
            // The fold is the link's target, and opens on the link's event.
            ->and(bowlZoneHtml($html, 'played'))->toContain('id="bowl-played"')
            ->toContain('x-on:bowl-show-played.window="open = true;')
            ->toContain('scroll-mt-[calc(var(--chrome-offset)+3.5rem)]');

        $first->game->update(['status' => 'post', 'completed' => true, 'home_score' => 3, 'away_score' => 9]);

        $row = bowlCountHtml(Livewire::actingAs($user)->test('bowl')->html());

        expect(preg_replace('/\s+/', ' ', strip_tags($row)))->toContain('Played 1')
            ->not->toContain('live');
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
        // no box when it is empty. It is above the tab's content, on every tab.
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

describe('where the reader stands', function () {
    /** The you-strip's words, from its hook to the table under it. */
    function bowlYouText(string $html): string
    {
        $strip = substr($html, strpos($html, 'data-bowl-you'));
        $strip = substr($strip, strpos($strip, '>') + 1, strpos($strip, '<ol') - strpos($strip, '>') - 1);

        return trim(preg_replace('/\s+/', ' ', strip_tags($strip)));
    }

    it('is said above the table, in the row\'s own numbers', function () {
        $slate = bowlScreen([6]);

        $leader = bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $me = bowlScreenEntrant($slate, 2, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        $last = bowlScreenEntrant($slate, 0, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();

        expect(bowlYouText($html))->toBe('You Pat S. Place 2nd of 3 Correct 1 of 1 Pts 2')
            ->and(strpos($html, 'data-bowl-you'))->toBeLessThan(strpos($html, 'data-bowl-row="'.$leader->id.'"'))
            // The table is untouched: the reader's row still reads as it did, and is still the one marked.
            ->and(bowlRowText($html, $me))->toBe('2 Pat S. 1 of 1 correct 2 points')
            ->and(substr_count($html, 'data-bowl-me'))->toBe(1);

        // The leader reads their own, off the same board.
        expect(bowlYouText(Livewire::withQueryParams(['view' => 'standings'])->actingAs($leader)->test('bowl')->html()))
            ->toBe('You Peyton M. Place 1st of 3 Correct 1 of 1 Pts 4')
            ->and(bowlYouText(Livewire::withQueryParams(['view' => 'standings'])->actingAs($last)->test('bowl')->html()))
            ->toBe('You Al W. Place 3rd of 3 Correct 0 of 1 Pts 0');
    });

    it('says a shared place is shared, by BowlBoard\'s rank and nobody else\'s', function () {
        $slate = bowlScreen([6]);

        bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $me = bowlScreenEntrant($slate, 2, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();
        $rank = BowlBoard::rows($slate)->firstWhere(fn (array $row) => $row['user']->id === $me->id)['rank'];

        expect($rank)->toBe(2)
            ->and(bowlYouText($html))->toBe('You Pat S. Place T-2nd of 3 Correct 1 of 1 Pts 2');
    });

    it('is not said in a field of one, or to a reader who is not on the board', function () {
        $slate = bowlScreen([6]);

        // Alone on the board: "1st of 1" is a trophy for turning up.
        $only = bowlScreenEntrant($slate, 4);

        expect(Livewire::withQueryParams(['view' => 'standings'])->actingAs($only)->test('bowl')->html())
            ->not->toContain('data-bowl-you')
            ->toContain('data-bowl-row="'.$only->id.'"');

        // Past the window: off the board, so there is no place to state.
        bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);
        $lapsed = bowlScreenEntrant($slate, 6, ['email_verified_at' => null]);

        $this->travel(Bowl::CONFIRMATION_DAYS + 1)->days();

        expect(Livewire::withQueryParams(['view' => 'standings'])->actingAs($lapsed)->test('bowl')->html())
            ->not->toContain('data-bowl-you')
            ->not->toContain('data-bowl-me')
            ->toContain('data-bowl-row="'.$only->id.'"');
    });

    it('marks the reader\'s row in the viewer blue, with a bar that takes no room', function () {
        $slate = bowlScreen([6]);

        $me = bowlScreenEntrant($slate, 4);
        $other = bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::withQueryParams(['view' => 'standings'])->actingAs($me)->test('bowl')->html();

        $tag = function (User $user) use ($html): string {
            $row = substr($html, strpos($html, 'data-bowl-row="'.$user->id.'"'));

            return substr($row, 0, strpos($row, '>'));
        };

        expect($tag($me))->toContain('bg-blue-50')
            ->toContain('shadow-[inset_3px_0_0_var(--color-blue-600)]')
            ->and($tag($other))->not->toContain('bg-blue-50')
            ->not->toContain('shadow-[inset');
    });
});

describe('a Bowl Group on the Groups tab', function () {
    it('is one row: its name opens its invite', function () {
        bowlScreen([6]);
        $mine = Group::factory()->bowlGroup('UT Work')->create();
        $user = bowlScreenPlayer();
        GroupMember::factory()->create(['group_id' => $mine->id, 'user_id' => $user->id]);

        $html = Livewire::withQueryParams(['view' => 'groups'])->actingAs($user)->test('bowl')->html();

        $row = substr($html, strpos($html, 'data-bowl-group="'.$mine->code.'"'));
        $button = substr($row, strpos($row, '<button'), strpos($row, '</button>') - strpos($row, '<button'));

        expect($button)->toContain('aria-controls="invite-panel-'.$mine->code.'"')
            ->and(trim(preg_replace('/\s+/', ' ', strip_tags($button))))
            ->toBe('UT Work '.Voice::line('bowl.groups.invite', for: $user))
            // No bare name over the card any more.
            ->and($html)->not->toContain('<p class="text-sm font-bold">UT Work</p>');
    });

    it('leaves every other invite panel titled as it was', function () {
        $html = Blade::render('<x-invite-panel url="https://campusfootball.test/join/ABCD2345" code="ABCD2345" />');
        $button = substr($html, strpos($html, '<button'), strpos($html, '</button>') - strpos($html, '<button'));

        expect(trim(preg_replace('/\s+/', ' ', strip_tags($button))))->toBe('Invite');
    });

    it('starts a group with a full-width button on a phone', function () {
        bowlScreen([6]);

        $html = Livewire::withQueryParams(['view' => 'groups'])->actingAs(bowlScreenPlayer())->test('bowl')->html();
        $form = substr($html, strpos($html, 'data-bowl-start'));
        $form = substr($form, 0, strpos($form, '</form>'));

        expect($form)->toContain('min-h-11 w-full sm:w-auto sm:self-start')
            ->and(substr_count($form, 'type="submit"'))->toBe(1);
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
