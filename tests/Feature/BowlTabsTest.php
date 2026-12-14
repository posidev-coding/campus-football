<?php

use App\Enums\ActivityArea;
use App\Models\Pick;
use App\Models\User;
use App\Support\Bowl;
use App\Support\Navigation;
use App\Support\PickemPulse;
use App\Support\Scope;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/*
 * THE BOWL SEASON'S TAB BAR (bowl-season-refresh.md, checkpoint 2):
 * Home · Picks · Standings · Scores · Account while the bowl pick'em is
 * open, and the bar it always was when it is not. League leaves the bars and
 * nothing else. The Picks dot asks the bowl's question while the tab is the
 * bowl's.
 */

/**
 * The tabs a page's two bars print, in order: the phone's, then the header's.
 *
 * @return array{phone: list<string>, desktop: list<string>, lit: list<string>}
 */
function bowlTabs(string $html): array
{
    $bar = function (string $label) use ($html): string {
        $at = strpos($html, 'aria-label="'.$label.'"');

        expect($at)->not->toBeFalse();

        return substr($html, $at, strpos($html, '</nav>', $at) - $at);
    };

    $keys = function (string $nav): array {
        preg_match_all('/data-tour="([a-z]+)"/', $nav, $found);

        return $found[1];
    };

    preg_match_all('/<a\b[^>]*>/', $bar('Primary').$bar('Areas'), $links);

    $lit = collect($links[0])
        ->filter(fn (string $tag) => str_contains($tag, 'aria-current="page"'))
        ->map(fn (string $tag) => preg_match('/data-tour="([a-z]+)"/', $tag, $key) === 1 ? $key[1] : '?')
        ->values()->all();

    return ['phone' => $keys($bar('Primary')), 'desktop' => $keys($bar('Areas')), 'lit' => $lit];
}

describe('while the bowl pick\'em is open', function () {
    it('reads Home, Picks, Standings, Scores, Account, on both bars', function (bool $guest) {
        bowlScreen([6]);

        if (! $guest) {
            $this->actingAs(bowlScreenPlayer());
        }

        $tabs = bowlTabs($this->get(route('home'))->assertOk()->getContent());

        expect($tabs['phone'])->toBe(['home', 'picks', 'board', 'scores', 'account'])
            // The header carries Account as its own menu.
            ->and($tabs['desktop'])->toBe(['home', 'picks', 'board', 'scores'])
            ->and($tabs['lit'])->toBe(['home', 'home']);
    })->with(['a guest' => true, 'a player' => false]);

    it('labels the third one Standings and points it at the bowl\'s', function () {
        bowlScreen([6]);

        $tab = collect(Navigation::tabs())->firstWhere('key', 'board');

        expect($tab['label'])->toBe('Standings')
            ->and(Navigation::href($tab))->toBe(route('bowl.standings'));
    });

    it('lights one tab per bowl screen', function () {
        bowlScreen([6]);
        $this->actingAs(bowlScreenPlayer());

        expect(bowlTabs($this->get(route('bowl'))->getContent())['lit'])->toBe(['picks', 'picks'])
            ->and(bowlTabs($this->get(route('bowl.standings'))->getContent())['lit'])->toBe(['board', 'board'])
            ->and(bowlTabs($this->get(route('bowl.challenge'))->getContent())['lit'])->toBe(['board', 'board']);
    });

    it('keeps League\'s pages at their addresses, under their own strip', function () {
        bowlScreen([6]);

        $html = $this->get(route('standings'))->assertOk()->getContent();

        // In the app, its strip and its filter's memory; out of the bars.
        expect(collect(Navigation::areas())->pluck('key'))->toContain('league')
            ->and($html)->toContain('href="'.route('rankings').'"')
            ->and(bowlTabs($html)['phone'])->not->toContain('league')
            ->and(bowlTabs($html)['lit'])->toBe([])
            ->and(Scope::areaOf('standings'))->toBe('league');
    });

    it('files the bowl standings under Picks, and League still under League', function () {
        bowlScreen([6]);

        expect(ActivityArea::forRoute('bowl.standings'))->toBe(ActivityArea::Picks)
            ->and(ActivityArea::forRoute('bowl.challenge'))->toBe(ActivityArea::Picks)
            ->and(ActivityArea::forRoute('bowl'))->toBe(ActivityArea::Picks)
            ->and(ActivityArea::forRoute('standings'))->toBe(ActivityArea::League);
    });
});

describe('while it is closed', function () {
    it('is the bar it always was', function (bool $switch) {
        // Closed from both sides: the switch off, and on with no bowl in view.
        $switch ? pickemSeasonWeek() : bowlSlate([6]);
        config(['cfb.bowl_open' => $switch]);
        Navigation::flush();

        expect(Bowl::isOpen())->toBeFalse();

        $html = $this->get(route('home'))->assertOk()->getContent();

        expect(bowlTabs($html)['phone'])->toBe(['home', 'scores', 'picks', 'league', 'account'])
            ->and(bowlTabs($html)['desktop'])->toBe(['home', 'scores', 'picks', 'league'])
            ->and($html)->not->toContain(route('bowl.standings'))
            ->and(ActivityArea::forRoute('bowl.standings'))->toBeNull();
    })->with(['switch off' => false, 'an ordinary week' => true]);
});

describe('the Picks dot', function () {
    // bowlScreen() is Dec 13 at noon UTC; the first game kicks Dec 15 at 22:30.
    it('lights a day before an unpicked game kicks off, and not a minute sooner', function () {
        $slate = bowlScreen([6]);
        $user = bowlScreenPlayer();
        $kickoff = $slate->games->first()->game->kickoff_at;

        $ask = function () use ($user): bool {
            Cache::flush();

            return PickemPulse::needsAttention($user);
        };

        $this->travelTo($kickoff->subHours(24)->subMinute());
        expect($ask())->toBeFalse();

        $this->travelTo($kickoff->subHours(24));
        expect($ask())->toBeTrue();

        $this->travelTo($kickoff->subMinute());
        expect($ask())->toBeTrue();

        // Kicked: nothing left to do about it.
        $this->travelTo($kickoff);
        expect($ask())->toBeFalse();
    });

    it('goes out on the tap that picks the game, not five minutes later', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $user = bowlScreenPlayer();
        $this->travelTo($slateGame->game->kickoff_at->subHours(3));

        expect(PickemPulse::needsAttention($user))->toBeTrue();

        Livewire::actingAs($user)->test('bowl')->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(PickemPulse::needsAttention($user))->toBeFalse();
    });

    it('is the reader\'s own: somebody else\'s pick does not answer for them', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $me = bowlScreenPlayer();
        $them = bowlScreenPlayer();
        Pick::query()->create([
            'slate_game_id' => $slateGame->id, 'user_id' => $them->id,
            'picked_team_id' => $slateGame->game->home_team_id,
        ]);
        $this->travelTo($slateGame->game->kickoff_at->subHours(3));

        expect(PickemPulse::needsAttention($me))->toBeTrue()
            ->and(PickemPulse::needsAttention($them))->toBeFalse();
    });

    it('never nags over a game whose teams are not set', function () {
        $slate = bowlScreen([6]);
        $game = $slate->games->first()->game;
        $game->update(['away_team_id' => null]);
        $this->travelTo($game->kickoff_at->subHours(3));

        expect(PickemPulse::needsAttention(bowlScreenPlayer()))->toBeFalse();
    });

    it('asks Bowl who counts: an unconfirmed player inside the window, and nobody past it or unseated', function () {
        $slate = bowlScreen([6]);
        $this->travelTo($slate->games->first()->game->kickoff_at->subHours(3));

        $inside = bowlScreenPlayer(['email_verified_at' => null]);
        $past = bowlScreenPlayer(['email_verified_at' => null], joined: now()->subDays(Bowl::CONFIRMATION_DAYS + 1)->toDateTimeString());

        expect(PickemPulse::needsAttention($inside))->toBeTrue()
            ->and(PickemPulse::needsAttention($past))->toBeFalse()
            ->and(PickemPulse::needsAttention(User::factory()->create()))->toBeFalse();
    });

    it('shows on the phone\'s Picks tab', function () {
        $slate = bowlScreen([6]);
        $user = bowlScreenPlayer();

        $label = 'Picks waiting';
        expect($this->actingAs($user)->get(route('scoreboard'))->assertOk()->getContent())->not->toContain($label);

        Cache::flush();
        $this->travelTo($slate->games->first()->game->kickoff_at->subHours(3));

        expect($this->get(route('scoreboard'))->assertOk()->getContent())->toContain($label);
    });
});
