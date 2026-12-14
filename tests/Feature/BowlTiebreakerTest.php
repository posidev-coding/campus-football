<?php

use App\Actions\GuessTitleTotal;
use App\Enums\ContentRating;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\NoBowlEntry;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Voice;
use Livewire\Livewire;

/*
 * THE TITLE-GAME TIEBREAKER (bowl-pickem.md). It decides who is sent the gift
 * card, so the founder's rule is pinned step by step: most points, then the
 * closest guess at the title game's total, then the most winners picked, then
 * the earliest guess.
 *
 * Two bowls and the title game. The clock reads Jan 21, 2027, the title
 * game's teams are known and it kicks off Jan 25 at 7:30pm ET.
 */

const TITLE_KICKOFF = '2027-01-26 00:30:00';

beforeEach(function () {
    $this->slate = bowlScreen([6, 6, 1]);
    $this->title = $this->slate->games->firstWhere('tier', 1);
    $this->title->game->update(['kickoff_at' => TITLE_KICKOFF]);
    $this->travelTo('2027-01-21 17:00:00');
    $this->slate = $this->slate->fresh();
});

/**
 * An entrant with these points and winners, and a guess if one is given.
 *
 * @param  array<string, mixed>  $person
 */
function titleEntrant(Slate $slate, int $points, int $winners = 1, ?int $guess = null, string $at = '2027-01-21 12:00:00', array $person = []): User
{
    $user = bowlScreenPlayer($person);
    SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $user->id, 'tiebreaker_total' => $guess, 'tiebreaker_at' => $guess === null ? null : $at]);

    foreach ($slate->games()->with('game')->get()->take($winners)->values() as $i => $slateGame) {
        Pick::query()->create([
            'slate_game_id' => $slateGame->id, 'user_id' => $user->id, 'picked_team_id' => $slateGame->game->home_team_id,
            'result' => Pick::WIN, 'points' => $i === 0 ? $points : 0,
        ]);
    }

    return $user;
}

/** The title game ends 31-24, so 55 points. */
function titleFinal(SlateGame $title, int $home = 31, int $away = 24): void
{
    test()->travelTo('2027-01-26 04:30:00');
    $title->game->update(['completed' => true, 'status' => 'STATUS_FINAL', 'home_score' => $home, 'away_score' => $away]);
}

/** @return array<int, int> user id => place, in the table's order */
function places(Slate $slate, ?Group $group = null): array
{
    return BowlBoard::rows($slate->fresh(), $group)->mapWithKeys(fn (array $row): array => [$row['user']->id => $row['rank']])->all();
}

describe('breaking a tie', function () {
    it('shares the place until the title game is final, and shows nobody a guess', function () {
        $far = titleEntrant($this->slate, 20, guess: 80, person: ['last_name' => 'Aa']);
        $close = titleEntrant($this->slate, 20, guess: 54, person: ['last_name' => 'Bb']);

        // Live, with a score on it that one of them is closer to.
        $this->travelTo('2027-01-26 02:00:00');
        $this->title->game->update(['status' => 'STATUS_IN_PROGRESS', 'home_score' => 30, 'away_score' => 24]);

        expect(places($this->slate))->toBe([$far->id => 1, $close->id => 1])
            ->and(array_column(BowlBoard::listed($this->slate->fresh()), 'guess'))->toBe([null, null])
            ->and(array_column(BowlBoard::listed($this->slate->fresh()), 'broke'))->toBe([false, false]);
    });

    it('goes to the closest guess, over or under', function () {
        $over = titleEntrant($this->slate, 20, winners: 2, guess: 60, at: '2027-01-20 12:00:00');
        $under = titleEntrant($this->slate, 20, guess: 52);
        titleFinal($this->title);

        expect(places($this->slate))->toBe([$under->id => 1, $over->id => 2]);
    });

    it('never beats somebody with more points', function () {
        $behind = titleEntrant($this->slate, 19, winners: 2, guess: 55);
        $ahead = titleEntrant($this->slate, 20, guess: 150);
        titleFinal($this->title);

        expect(places($this->slate))->toBe([$ahead->id => 1, $behind->id => 2]);
    });

    it('then goes to the most winners picked, 3 over and 3 under being equally close', function () {
        $first = titleEntrant($this->slate, 20, winners: 1, guess: 58, at: '2027-01-20 12:00:00');
        $better = titleEntrant($this->slate, 20, winners: 2, guess: 52, at: '2027-01-21 12:00:00');
        titleFinal($this->title);

        expect(places($this->slate))->toBe([$better->id => 1, $first->id => 2]);
    });

    it('then goes to whoever guessed first', function () {
        $later = titleEntrant($this->slate, 20, guess: 58, at: '2027-01-21 12:00:01', person: ['last_name' => 'Aa']);
        $earlier = titleEntrant($this->slate, 20, guess: 52, at: '2027-01-21 12:00:00', person: ['last_name' => 'Bb']);
        titleFinal($this->title);

        expect(places($this->slate))->toBe([$earlier->id => 1, $later->id => 2]);
    });

    it('puts no guess behind any guess, and never reads one as zero', function () {
        $none = titleEntrant($this->slate, 20, winners: 2);
        $wild = titleEntrant($this->slate, 20, guess: 200);
        // Nearer to zero than to 200: a null read as 0 would win this.
        titleFinal($this->title, 3, 0);

        expect(places($this->slate))->toBe([$wild->id => 1, $none->id => 2]);
    });

    it('leaves two people who never guessed on the same place', function () {
        $a = titleEntrant($this->slate, 20, person: ['last_name' => 'Aa']);
        $b = titleEntrant($this->slate, 20, person: ['last_name' => 'Bb']);
        $c = titleEntrant($this->slate, 10);
        titleFinal($this->title);

        expect(places($this->slate))->toBe([$a->id => 1, $b->id => 1, $c->id => 3]);
    });

    it('breaks a private group\'s tie the same way', function () {
        $group = Group::factory()->bowl()->create();
        $far = titleEntrant($this->slate, 20, guess: 80);
        $close = titleEntrant($this->slate, 20, guess: 54);
        foreach ([$far, $close] as $user) {
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);
        }
        titleFinal($this->title);

        expect(places($this->slate, $group))->toBe([$close->id => 1, $far->id => 2]);
    });

    it('shows the guesses that settled a tie, and no others', function () {
        titleEntrant($this->slate, 20, guess: 54);
        titleEntrant($this->slate, 20);
        titleEntrant($this->slate, 10, guess: 47);
        titleFinal($this->title);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl-challenge')->html();

        expect(substr_count($html, 'data-bowl-broke'))->toBe(2)
            ->and($html)->toContain('Guessed 54')->toContain('No guess')->not->toContain('Guessed 47')
            ->and(bowlWords($html, 'data-bowl-guessed'))->toBe('The title game finished with 55 points.');
    });
});

describe('saving a guess', function () {
    it('keeps the number and when it was saved, and the same number keeps its place in line', function () {
        $me = titleEntrant($this->slate, 2);
        $action = app(GuessTitleTotal::class);

        $action->handle($me, $this->slate, 51);
        $this->travel(5)->minutes();
        $action->handle($me, $this->slate, 51);

        $entry = SlateEntry::query()->where('user_id', $me->id)->sole();
        expect($entry->tiebreaker_total)->toBe(51)
            ->and($entry->tiebreaker_at->toDateTimeString())->toBe('2027-01-21 17:00:00');

        $action->handle($me, $this->slate, 48);

        expect($entry->fresh()->tiebreaker_total)->toBe(48)
            ->and($entry->fresh()->tiebreaker_at->toDateTimeString())->toBe('2027-01-21 17:05:00');
    });

    it('asks for no handle', function () {
        $me = titleEntrant($this->slate, 2);

        expect($me->handle)->toBeNull()
            ->and(app(GuessTitleTotal::class)->handle($me, $this->slate, 51)->tiebreaker_total)->toBe(51);
    });

    it('refuses', function (Closure $who, string $exception, int $total = 51) {
        $user = $who->call($this);

        expect(fn () => app(GuessTitleTotal::class)->handle($user, $this->slate->fresh(), $total))->toThrow($exception)
            ->and(SlateEntry::query()->whereNotNull('tiebreaker_total')->count())->toBe(0);
    })->with([
        'somebody with no seat' => [fn () => User::factory()->create(), NotGroupMember::class],
        'somebody with no picks' => [fn () => bowlScreenPlayer(), NoBowlEntry::class],
        'an unconfirmed entry past its window' => [function () {
            $me = titleEntrant($this->slate, 2, person: ['email_verified_at' => null]);
            GroupMember::query()->where('user_id', $me->id)->update(['created_at' => now()->subDays(Bowl::CONFIRMATION_DAYS + 1)]);

            return $me;
        }, BowlEntryUnconfirmed::class],
        'a title game under way' => [function () {
            $this->travelTo('2027-01-26 00:31:00');

            return titleEntrant($this->slate, 2);
        }, PickLocked::class],
        'a title game with no teams yet' => [function () {
            $this->title->game->update(['home_team_id' => null]);

            return titleEntrant($this->slate, 2);
        }, InvalidArgumentException::class],
        'a number nobody scores' => [fn () => titleEntrant($this->slate, 2), InvalidArgumentException::class, 201],
        'zero' => [fn () => titleEntrant($this->slate, 2), InvalidArgumentException::class, 0],
    ]);
});

describe('the screens', function () {
    it('asks under the title game and on the Challenge page, and saves from both', function (string $screen) {
        $me = titleEntrant($this->slate, 2);

        $page = Livewire::actingAs($me)->test($screen);
        expect(bowlWords($page->html(), 'data-bowl-guessed'))->toBe('No guess yet.')
            ->and(substr_count($page->html(), 'id="bowl-guess"'))->toBe(1);

        $page->set('guess', ' 51 ')->call('saveGuess')->assertHasNoErrors();

        expect(bowlWords($page->html(), 'data-bowl-guessed'))->toBe('Your guess is 51. Change it until kickoff.')
            ->and(SlateEntry::query()->where('user_id', $me->id)->value('tiebreaker_total'))->toBe(51);

        // And it is in the box on the next visit.
        Livewire::actingAs($me)->test($screen)->assertSet('guess', '51');
    })->with(['bowl', 'bowl-challenge']);

    it('says what is wrong with a guess it cannot save', function (string $typed) {
        $page = Livewire::actingAs(titleEntrant($this->slate, 2))->test('bowl')
            ->set('guess', $typed)->call('saveGuess')->assertHasErrors('guess');

        expect($page->html())->toContain(Voice::line('bowl.guess.invalid', ['min' => 1, 'max' => 200], auth()->user()))
            ->and(SlateEntry::query()->whereNotNull('tiebreaker_total')->count())->toBe(0);
    })->with(['nothing' => '', 'words' => 'lots', 'a decimal' => '51.5', 'a minus' => '-4', 'zero' => '0', 'too many' => '201']);

    it('says a guess was too late when the game kicked off under it', function () {
        $page = Livewire::actingAs(titleEntrant($this->slate, 2))->test('bowl')->set('guess', '51');
        $this->travelTo('2027-01-26 00:31:00');

        $page->call('saveGuess')->assertHasErrors('guess');

        expect(SlateEntry::query()->whereNotNull('tiebreaker_total')->count())->toBe(0);
    });

    it('asks nobody before the teams are known, and never a guest', function () {
        $this->get(route('bowl.challenge'))->assertOk()->assertDontSee('data-bowl-guess', false);
        $this->get(route('bowl'))->assertOk()->assertDontSee('data-bowl-guess', false);

        $this->title->game->update(['away_team_id' => null]);

        foreach (['bowl', 'bowl-challenge'] as $screen) {
            expect(Livewire::actingAs(titleEntrant($this->slate, 2))->test($screen)->html())->not->toContain('data-bowl-guess');
        }
    });

    it('keeps the reader\'s guess in view once it is locked', function () {
        $me = titleEntrant($this->slate, 2, guess: 51);
        $this->travelTo('2027-01-26 02:00:00');
        $this->title->game->update(['status' => 'STATUS_IN_PROGRESS']);

        $html = Livewire::actingAs($me)->test('bowl')->html();

        expect(bowlWords($html, 'data-bowl-guessed'))->toBe('You guessed 51.')->and($html)->not->toContain('wire:submit="saveGuess"');
    });

    it('prints nobody else\'s guess on any screen', function () {
        titleEntrant($this->slate, 2, guess: 137);
        $me = titleEntrant($this->slate, 2, guess: 51);

        foreach (['bowl', 'bowl-challenge', 'bowl-standings', 'bowl-home'] as $screen) {
            $page = Livewire::actingAs($me)->test($screen);

            // The words only: an id in the markup may happen to be this number.
            expect(strip_tags($page->html()))->not->toMatch('/\b137\b/');
        }

        expect(array_filter(array_column(BowlBoard::listed($this->slate->fresh()), 'guess')))->toBe([]);
    });

    it('is what Picks and Home point at when every pick is in', function () {
        $me = titleEntrant($this->slate, 2, winners: 3);

        $bar = Livewire::actingAs($me)->test('bowl')->html();
        $home = Livewire::actingAs($me)->test('bowl-home')->html();

        expect(bowlWords($bar, 'data-bowl-jump'))->toBe('Tiebreaker left')
            ->and(bowlWords($home, 'data-bowl-action'))->toContain('Guess the tiebreaker')
            ->and($home)->toContain(route('bowl').'#bowl-guess')->toContain('data-bowl-headline="guess"')->not->toContain('Nothing to do');

        app(GuessTitleTotal::class)->handle($me, $this->slate, 51);

        expect(Livewire::actingAs($me)->test('bowl')->html())->not->toContain('Tiebreaker left')
            ->and(Livewire::actingAs($me)->test('bowl-home')->html())->not->toContain('Guess the tiebreaker');
    });
});

it('says the whole tie rule on the Challenge page, the same in every register', function () {
    $lines = collect(ContentRating::cases())->map(fn (ContentRating $rating): string => Voice::line('bowl.challenge.still', for: User::factory()->make(['content_rating' => $rating])));

    expect($lines->unique()->all())->toBe(['If the guesses are equally close, whoever picked more winners takes it, then whoever saved their final guess first.']);

    $this->get(route('bowl.challenge'))->assertSee($lines->first());
});
