<?php

use App\Models\Game;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Support\BowlBoard;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 * LIVE SCORES (bowl-season-refresh.md, checkpoint 4): Picks, Standings and
 * Home read their own tables again every 30 seconds, only while there is
 * something to catch up on, and the standings they read are held for that long.
 *
 * The clock is bowlScreen()'s: Dec 13, with one game a day from Dec 15.
 */

dataset('live bowl screens', ['bowl', 'bowl-standings', 'bowl-challenge', 'bowl-home']);

const BOWL_POLL = 'wire:poll.30s.visible';

describe('the poll', function () {
    it('is on while there is something to catch up on, and off otherwise', function (string $screen, string $moment, bool $polls) {
        $slate = bowlScreen([6, 6]);
        $slateGame = $slate->games->first();
        $game = $slateGame->game;
        $kickoff = $game->kickoff_at;
        $final = ['status' => 'post', 'completed' => true, 'home_score' => 24, 'away_score' => 10];

        match ($moment) {
            'a day with no games' => null,
            'over an hour to kickoff' => $this->travelTo($kickoff->subMinutes(61)),
            'within the hour' => $this->travelTo($kickoff->subMinutes(59)),
            'kicked off, no word yet' => $this->travelTo($kickoff->addMinutes(2)),
            default => $this->travelTo($kickoff->addHours(3)),
        };

        match ($moment) {
            'live' => $game->update(['status' => 'in', 'home_score' => 7, 'away_score' => 3]),
            'final, bonus still to come' => $game->update($final),
            'final and closed' => [$game->update($final), bowlClosed($slateGame)],
            'final, and the close never came' => [$game->update($final), $this->travelTo($kickoff->addHours(7))],
            'live for longer than a game runs' => [$game->update(['status' => 'in']), $this->travelTo($kickoff->addHours(7))],
            default => null,
        };

        $html = Livewire::actingAs(bowlScreenPlayer())->test($screen)->html();

        expect(str_contains($html, BOWL_POLL))->toBe($polls);
    })->with('live bowl screens')->with([
        'a day with no games' => ['a day with no games', false],
        'over an hour to kickoff' => ['over an hour to kickoff', false],
        'within the hour' => ['within the hour', true],
        'kicked off, no word yet' => ['kicked off, no word yet', true],
        'live' => ['live', true],
        'final, bonus still to come' => ['final, bonus still to come', true],
        'final and closed' => ['final and closed', false],
        'final, and the close never came' => ['final, and the close never came', false],
        'live for longer than a game runs' => ['live for longer than a game runs', false],
    ]);

    it('is off with no slate to read', function (string $screen) {
        config(['cfb.bowl_open' => true]);

        expect(Livewire::test($screen)->assertOk()->html())->not->toContain(BOWL_POLL);
    })->with('live bowl screens');

    it('changes the score, the result and the bulb with no reload, then stops', function () {
        $slate = bowlScreen([6, 6]);
        $slateGame = $slate->games->first();
        $game = $slateGame->game;
        $user = bowlScreenPlayer();
        $pick = Pick::factory()->create([
            'user_id' => $user->id, 'slate_game_id' => $slateGame->id,
            'picked_team_id' => $game->home_team_id, 'result' => null, 'points' => null,
        ]);

        $this->travelTo($game->kickoff_at->addHour());
        $game->update(['status' => 'in', 'home_score' => 7, 'away_score' => 3]);

        $screen = Livewire::actingAs($user)->test('bowl');
        expect(bowlWords(bowlCardHtml($screen->html(), $slateGame), 'data-bowl-score'))->toBe('3')
            ->and(bowlBulbs($screen->html()))->toBe(['picked', 'open'])
            ->and(substr_count($screen->html(), 'animate-bulb-flash'))->toBe(1);

        $game->update(['home_score' => 14, 'away_score' => 10]);
        $screen->call('$refresh');
        expect(bowlWords(bowlCardHtml($screen->html(), $slateGame), 'data-bowl-score'))->toBe('10');

        $game->update(['status' => 'post', 'completed' => true]);
        $pick->update(['result' => Pick::WIN, 'points' => 2]);
        bowlClosed($slateGame);
        $screen->call('$refresh');

        $card = bowlCardHtml($screen->html(), $slateGame);

        expect($card)->toContain('data-bowl-result="win"')
            ->and(strip_tags($card))->toContain('+2')->toContain('Final')
            ->and(bowlBulbs($screen->html()))->toBe(['won', 'open'])
            ->and($screen->html())->not->toContain('animate-bulb-flash')
            ->and($screen->html())->not->toContain(BOWL_POLL);
    });
});

describe('a game being played', function () {
    it('is one that has kicked, is not final, and has not run longer than a game can', function (array $state, bool $on) {
        expect(Game::factory()->make(['status' => 'pre', 'completed' => false, ...$state])->isOnNow())->toBe($on);
    })->with([
        'not kicked off' => [fn () => ['kickoff_at' => now()->addMinute()], false],
        'kicked off by the clock' => [fn () => ['kickoff_at' => now()->subMinute()], true],
        'live in the feed' => [fn () => ['kickoff_at' => now()->subHours(2), 'status' => 'in'], true],
        'final' => [fn () => ['kickoff_at' => now()->subHours(4), 'status' => 'post', 'completed' => true], false],
        'postponed, or forgotten by the feed' => [fn () => ['kickoff_at' => now()->subHours(7)], false],
        'no kickoff at all' => [fn () => ['kickoff_at' => null], false],
    ]);
});

describe('the standings a screen reads', function () {
    /** The picks tallies: the one query only a counted board makes. */
    function bowlBoardReads(Closure $read): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $read();
        DB::disableQueryLog();

        return collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'correct_picks'))->count();
    }

    it('are counted once every 30 seconds, whoever is looking', function () {
        $slate = bowlScreen([6]);
        $me = bowlScreenEntrant($slate, 2);
        $them = bowlScreenEntrant($slate, 4);
        Cache::flush();

        $look = fn ($user) => fn () => Livewire::actingAs($user)->test('bowl-standings');

        expect(bowlBoardReads($look($me)))->toBe(1)
            ->and(bowlBoardReads($look($them)))->toBe(0);

        $this->travel(31)->seconds();

        expect(bowlBoardReads($look($me)))->toBe(1);
    });

    it('are held as plain arrays, with nothing about the reader in them', function () {
        $slate = bowlScreen([6]);
        $me = bowlScreenEntrant($slate, 4, ['first_name' => 'Pat', 'last_name' => 'Summitt']);

        $rows = BowlBoard::listed($slate);

        expect($rows)->toBe(json_decode(json_encode($rows), true))
            ->and($rows)->toHaveCount(1)
            ->and($rows[0])->toMatchArray(['id' => $me->id, 'name' => 'Pat S.', 'rank' => 1, 'points' => 4]);
    });

    it('show somebody on their first pick, not 30 seconds later', function () {
        $slate = bowlScreen([6]);
        $slateGame = $slate->games->first();
        $me = bowlScreenPlayer();

        expect(BowlBoard::listed($slate))->toBe([]);

        Livewire::actingAs($me)->test('bowl')->call('pick', $slateGame->id, $slateGame->game->home_team_id);

        expect(array_column(BowlBoard::listed($slate), 'id'))->toBe([$me->id]);
    });

    it('show somebody in a group as soon as its link seats them', function () {
        $slate = bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();
        $me = bowlScreenPlayer();
        SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $me->id]);

        expect(BowlBoard::listed($slate, $group))->toBe([]);

        Livewire::actingAs($me)->test('bowl', ['code' => $group->code])->assertOk();

        expect(GroupMember::query()->where('group_id', $group->id)->where('user_id', $me->id)->exists())->toBeTrue()
            ->and(array_column(BowlBoard::listed($slate, $group), 'id'))->toBe([$me->id]);
    });

    it('keep each group\'s table apart from everybody\'s', function () {
        $slate = bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();
        $me = bowlScreenEntrant($slate, 2);
        $outsider = bowlScreenEntrant($slate, 4);
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $me->id]);

        expect(array_column(BowlBoard::listed($slate), 'id'))->toBe([$outsider->id, $me->id])
            ->and(array_column(BowlBoard::listed($slate, $group), 'id'))->toBe([$me->id]);
    });

    it('have nothing to drop where there is no slate', function () {
        BowlBoard::forget(null, null);

        expect(Slate::query()->count())->toBe(0);
    });
});
