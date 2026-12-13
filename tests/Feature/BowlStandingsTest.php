<?php

use App\Enums\ContentRating;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Voice;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 * THE STANDINGS SCREEN, /bowl/standings (bowl-season-refresh.md, checkpoint
 * 2). The table, the reader's place, the groups and their links: what used to
 * be two of the bowl screen's three tabs, and the cases that covered them.
 */

describe('before the first final', function () {
    it('says how many are in and when the first game kicks off, over who they are', function () {
        $slate = bowlScreen([6, 6]);
        $me = bowlScreenPlayer();
        $them = bowlScreenPlayer(['first_name' => 'Peyton', 'last_name' => 'Manning']);

        foreach ([$me, $them] as $user) {
            SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $user->id]);
        }

        $html = Livewire::actingAs($me)->test('bowl-standings')
            ->assertSee('2 players in · First kickoff Tue, Dec 15 at 5:30pm ET')
            ->assertSee(Voice::line('bowl.standings.waiting', for: $me))
            ->html();

        // Names and nothing else: everybody is level on nothing, and a
        // column of "1st, 0 of 0, 0 pts" is a table of made-up places.
        expect(bowlRowText($html, $me))->toBe('You')
            ->and(bowlRowText($html, $them))->toBe('Peyton M.')
            ->and($html)->not->toContain('data-bowl-you');
    });

    it('counts one player as one player', function () {
        $slate = bowlScreen([6]);
        $me = bowlScreenPlayer();
        SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $me->id]);

        Livewire::actingAs($me)->test('bowl-standings')->assertSee('1 player in ·');
    });

    it('says the first game is under way once it is, and starts the table on its final', function () {
        $slate = bowlScreen([6, 6]);
        $me = bowlScreenPlayer();
        SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $me->id]);
        $game = $slate->games->first()->game;

        $this->travelTo($game->kickoff_at->addMinutes(20));
        $game->update(['status' => 'in']);

        Livewire::actingAs($me)->test('bowl-standings')
            ->assertSee('1 player in · First game under way')
            ->assertDontSee('First kickoff');

        $game->update(['status' => 'post', 'completed' => true, 'home_score' => 3, 'away_score' => 9]);

        $html = Livewire::actingAs($me)->test('bowl-standings')
            ->assertDontSeeHtml('data-bowl-standings-waiting')
            ->html();

        expect(bowlRowText($html, $me))->toBe('1 You 0 of 0 correct 0 points');
    });

    it('has its line in all three registers, each naming what starts the table', function () {
        $lines = collect(ContentRating::cases())
            ->map(fn (ContentRating $rating) => Voice::line('bowl.standings.waiting', for: User::factory()->make(['content_rating' => $rating])));

        expect($lines->unique()->count())->toBe(3)
            ->and($lines->every(fn (string $line) => str_contains($line, 'first final')))->toBeTrue();
    });
});

describe('who can read it', function () {
    it('shows a guest the table and one button, to the door', function () {
        $slate = bowlScreen([6]);
        $leader = bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);

        $html = $this->get(route('bowl.standings'))->assertOk()->getContent();

        expect(bowlRowText($html, $leader))->toBe('1 Peyton M. 1 of 1 correct 4 points')
            ->and($html)->toMatch('/<a\b[^>]*href="[^"]*\/bowl"[^>]*data-bowl-join/s')
            ->not->toContain('data-bowl-start')
            ->not->toContain('data-bowl-confirm')
            ->not->toContain('data-bowl-me')
            ->not->toContain('data-bowl-door');
    });

    it('refuses a guest\'s forged group', function () {
        bowlScreen([6]);

        Livewire::test('bowl-standings')->set('groupName', 'Sneaky')->call('createGroup')->assertForbidden();

        expect(Group::query()->bowlGroups()->exists())->toBeFalse();
    });

    it('seats a signed-in reader on arrival, like the pick list', function () {
        bowlScreen([6]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('bowl.standings'))->assertOk();

        expect(Bowl::seatOf($user))->not->toBeNull();
    });

    it('is one plain line while the bowl is closed, and the real thing for an admin', function () {
        bowlSlate([6]);

        $this->get(route('bowl.standings'))->assertOk()
            ->assertSeeHtml('data-bowl-closed')
            ->assertSee(Voice::line('bowl.closed'))
            ->assertDontSeeHtml('data-bowl-bar>');

        $member = User::factory()->create();
        $this->actingAs($member)->get(route('bowl.standings'))->assertOk()
            ->assertSeeHtml('data-bowl-closed')
            ->assertDontSeeHtml('data-bowl-start');

        expect(Bowl::seatOf($member))->toBeNull();

        $this->actingAs(pickemAdmin())->get(route('bowl.standings'))->assertOk()
            ->assertDontSeeHtml('data-bowl-closed')
            ->assertSeeHtml('data-bowl-start');
    });

    it('carries the unconfirmed band, which says why a row is marked or missing', function () {
        bowlScreen([6]);
        $user = bowlScreenPlayer(['email_verified_at' => null]);

        $this->actingAs($user)->get(route('bowl.standings'))->assertOk()
            ->assertSeeHtml('data-bowl-confirm="window"')
            ->assertSee('Sun, Dec 20 at 7:00am ET');
    });
});

describe('whose standings', function () {
    it('reads ?group= in any case, and a made-up one as everybody', function () {
        bowlScreen([6]);
        $group = Group::factory()->bowlGroup('UT Work')->create();
        $me = bowlScreenPlayer();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $me->id]);

        Livewire::withQueryParams(['group' => Str::lower($group->code)])->actingAs($me)->test('bowl-standings')
            ->assertSet('scope', $group->code);

        Livewire::withQueryParams(['group' => 'NOSUCH1'])->actingAs($me)->test('bowl-standings')
            ->assertSet('scope', 'overall')
            ->assertSeeHtml('data-bowl-start');
    });

    it('offers no menu to a reader with nothing to choose between', function () {
        bowlScreen([6]);

        Livewire::actingAs(bowlScreenPlayer())->test('bowl-standings')->assertDontSeeHtml('bowl-scope');
    });
});

describe('the table', function () {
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

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();

        // The order and the numbers are BowlBoard's own.
        $board = BowlBoard::rows($slate);
        preg_match_all('/data-bowl-row="(\d+)"/', $html, $rendered);

        expect(array_map('intval', $rendered[1]))->toBe($board->map(fn ($row) => $row['user']->id)->all())
            ->toBe([$leader->id, $me->id, $last->id])
            ->and(bowlRowText($html, $leader))->toBe('1 Peyton M. 1 of 1 correct 4 points')
            ->and(bowlRowText($html, $me))->toBe('2 You 1 of 1 correct 2 points')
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

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();

        expect(bowlRowText($html, $late))->toContain('Late C.')->toContain('Unconfirmed')
            ->and(bowlRowText($html, $me))->not->toContain('Unconfirmed')
            ->and(substr_count($html, 'data-bowl-unconfirmed'))->toBe(1);

        $this->travel(Bowl::CONFIRMATION_DAYS + 1)->days();

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();

        expect($html)->not->toContain('data-bowl-row="'.$late->id.'"')
            ->toContain('data-bowl-row="'.$me->id.'"');
    });

    it('asks nobody but BowlBoard and Bowl who counts', function () {
        // The screen formats rows. A second opinion about who counts — the
        // entries table, the verified column, the window's length — would
        // be one more place for the pick action and the standings to
        // disagree, so none of them may appear in any screen or in what they share.
        $screen = file_get_contents(resource_path('views/livewire/bowl-standings.blade.php'))
            .file_get_contents(resource_path('views/livewire/bowl.blade.php'))
            .file_get_contents(resource_path('views/livewire/bowl-home.blade.php'))
            .file_get_contents(app_path('Livewire/Concerns/ReadsBowlStandings.php'))
            .file_get_contents(app_path('Livewire/Concerns/PlaysBowl.php'));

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

        $component = Livewire::actingAs($me)->test('bowl-standings');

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
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $me->id]);

        Livewire::withQueryParams(['group' => $group->code])->actingAs($me)->test('bowl-standings')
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

        $html = Livewire::actingAs($me)->test('bowl-standings')
            ->set('scope', $theirs->code)
            ->html();

        // Overall: both rows, not the other group's one.
        expect($html)->toContain('data-bowl-row="'.$me->id.'"')
            ->toContain('data-bowl-row="'.$member->id.'"');
    });

    it('says so when nobody is on the standings yet', function () {
        bowlScreen([6]);
        $me = bowlScreenPlayer();

        Livewire::actingAs($me)->test('bowl-standings')
            ->assertSeeHtml('data-bowl-standings-empty')
            ->assertSee(Voice::line('bowl.standings.empty', for: $me));
    });
});

describe('the reader\'s Bowl Groups', function () {
    it('lists the reader\'s own in the menu, and opens the chosen one over its link', function () {
        bowlScreen([6]);
        $mine = Group::factory()->bowlGroup('UT Work')->create();
        $other = Group::factory()->bowlGroup('Not Mine')->create();
        $user = bowlScreenPlayer();
        GroupMember::factory()->create(['group_id' => $mine->id, 'user_id' => $user->id]);

        $component = Livewire::actingAs($user)->test('bowl-standings');

        // Everybody: the way to start one, and the reader's own to choose from.
        expect($component->html())->toContain('data-bowl-start')
            ->toContain('UT Work')
            ->not->toContain('Not Mine')
            ->not->toContain('data-bowl-group=');

        $html = $component->set('scope', $mine->code)->html();

        expect($html)->toContain('data-bowl-group="'.$mine->code.'"')
            // The share panel prints the link without its scheme.
            ->toContain(Str::after(route('bowl.group', ['code' => $mine->code]), '://'))
            ->not->toContain('data-bowl-start')
            ->not->toContain('data-bowl-group="'.$other->code.'"');
    });
});

describe('where the reader stands', function () {
    /** The you-strip's one line, from its hook to its closing tag. */
    function bowlYouText(string $html): string
    {
        $strip = substr($html, strpos($html, 'data-bowl-you'));
        $strip = substr($strip, strpos($strip, '>') + 1, strpos($strip, '</p>') - strpos($strip, '>') - 1);

        return trim(preg_replace('/\s+/', ' ', strip_tags($strip)));
    }

    it('is said above the table, in the row\'s own numbers', function () {
        $slate = bowlScreen([6]);

        $leader = bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $me = bowlScreenEntrant($slate, 2, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        $last = bowlScreenEntrant($slate, 0, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();

        expect(bowlYouText($html))->toBe('You: Place 2nd of 3 · Correct 1 of 1 · Points 2 pts')
            ->and(strpos($html, 'data-bowl-you'))->toBeLessThan(strpos($html, 'data-bowl-row="'.$leader->id.'"'))
            // The table is untouched: the reader's row still reads as it did, and is still the one marked.
            ->and(bowlRowText($html, $me))->toBe('2 You 1 of 1 correct 2 points')
            ->and(substr_count($html, 'data-bowl-me'))->toBe(1);

        // The leader reads their own, off the same board.
        expect(bowlYouText(Livewire::actingAs($leader)->test('bowl-standings')->html()))
            ->toBe('You: Place 1st of 3 · Correct 1 of 1 · Points 4 pts')
            ->and(bowlYouText(Livewire::actingAs($last)->test('bowl-standings')->html()))
            ->toBe('You: Place 3rd of 3 · Correct 0 of 1 · Points 0 pts');
    });

    it('says a shared place is shared, by BowlBoard\'s rank and nobody else\'s', function () {
        $slate = bowlScreen([6]);

        bowlScreenEntrant($slate, 4, ['first_name' => 'Peyton', 'last_name' => 'Manning']);
        $me = bowlScreenEntrant($slate, 2, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();
        $rank = BowlBoard::rows($slate)->firstWhere(fn (array $row) => $row['user']->id === $me->id)['rank'];

        expect($rank)->toBe(2)
            ->and(bowlYouText($html))->toBe('You: Place T-2nd of 3 · Correct 1 of 1 · Points 2 pts');
    });

    it('is not said in a field of one, or to a reader who is not on the board', function () {
        $slate = bowlScreen([6]);

        // Alone on the board: "1st of 1" is a trophy for turning up.
        $only = bowlScreenEntrant($slate, 4);

        expect(Livewire::actingAs($only)->test('bowl-standings')->html())
            ->not->toContain('data-bowl-you')
            ->toContain('data-bowl-row="'.$only->id.'"');

        // Past the window: off the board, so there is no place to state.
        bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);
        $lapsed = bowlScreenEntrant($slate, 6, ['email_verified_at' => null]);

        $this->travel(Bowl::CONFIRMATION_DAYS + 1)->days();

        expect(Livewire::actingAs($lapsed)->test('bowl-standings')->html())
            ->not->toContain('data-bowl-you')
            ->not->toContain('data-bowl-me')
            ->toContain('data-bowl-row="'.$only->id.'"');
    });

    it('marks the reader\'s row in the viewer blue, with a bar that takes no room', function () {
        $slate = bowlScreen([6]);

        $me = bowlScreenEntrant($slate, 4);
        $other = bowlScreenEntrant($slate, 2, ['first_name' => 'Al', 'last_name' => 'Wilson']);

        $html = Livewire::actingAs($me)->test('bowl-standings')->html();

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

describe('a Bowl Group\'s invite', function () {
    it('is one row, its name over its link, and it arrives open', function () {
        bowlScreen([6]);
        $mine = Group::factory()->bowlGroup('UT Work')->create();
        $user = bowlScreenPlayer();
        GroupMember::factory()->create(['group_id' => $mine->id, 'user_id' => $user->id]);

        $html = Livewire::actingAs($user)->test('bowl-standings')->set('scope', $mine->code)->html();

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

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl-standings')->html();
        $form = substr($html, strpos($html, 'data-bowl-start'));
        $form = substr($form, 0, strpos($form, '</form>'));

        expect($form)->toContain('min-h-11 w-full')
            ->and(substr_count($form, 'type="submit"'))->toBe(1);
    });
});
