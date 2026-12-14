<?php

use App\Enums\ContentRating;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Notifications\BowlInvite;
use App\Support\Bowl;
use App\Support\PageMeta;
use App\Support\Voice;
use Livewire\Livewire;

/*
 * THE STOCKING STUFFER BOWL CHALLENGE AND THE PRIVATE GROUPS, kept apart
 * (bowl-season-refresh.md, "Last-minute changes"). Everybody who plays is in
 * the Challenge and it alone pays; a private group is the same picks ranked
 * against fewer people. One misread costs somebody a prize they thought they
 * were winning, so every screen that shows either has to say which it is.
 */

/** A Bowl Group this reader is in. */
function challengeGroup(User $user, string $name = 'Rocky Top Regulars'): Group
{
    $group = Group::factory()->bowl()->create(['name' => $name]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);

    return $group;
}

/** The bowl's own copy: every family a bowl screen or the opening mail prints. */
function bowlLines(): array
{
    return array_filter(
        (new ReflectionClass(Voice::class))->getConstant('LINES'),
        fn (string $key) => str_starts_with($key, 'bowl.') || str_starts_with($key, 'notify.bowl_invite.') || str_starts_with($key, 'notify.bowl_group_invite.') || str_starts_with($key, 'notify.bowl_reminder.') || str_starts_with($key, 'notify.bowl_nudge.') || str_starts_with($key, 'notify.member.'),
        ARRAY_FILTER_USE_KEY,
    );
}

describe('the prize', function () {
    it('is on every screen somebody can arrive at, signed out', function (string $route) {
        bowlScreen([6, 6]);

        $this->get(route($route))->assertOk()
            ->assertSeeHtml('data-bowl-challenge')
            ->assertSee(Bowl::CHALLENGE)
            ->assertSee(Bowl::PRIZE);
    })->with(['home', 'bowl', 'bowl.standings', 'bowl.challenge']);

    it('is on every one of them signed in', function (string $route) {
        bowlScreen([6, 6]);

        $this->actingAs(bowlScreenPlayer())->get(route($route))->assertOk()
            ->assertSeeHtml('data-bowl-challenge')
            ->assertSee(Bowl::CHALLENGE)
            ->assertSee(Bowl::PRIZE);
    })->with(['home', 'bowl', 'bowl.standings', 'bowl.challenge']);

    it('has a page of its own: the prize, how it is won and where it goes, and everybody', function () {
        $slate = bowlScreen([6]);
        $field = collect(range(1, 8))->map(fn (int $i) => bowlScreenEntrant($slate, 20 - $i));
        $me = bowlScreenEntrant($slate, 1);

        $page = Livewire::actingAs($me)->test('bowl-challenge')->assertSeeHtml('data-bowl-gift');

        foreach (['who', 'win', 'tie', 'delivery'] as $rule) {
            $page->assertSee(Voice::line('bowl.challenge.'.$rule, for: $me));
        }

        preg_match_all('/data-bowl-row="(\d+)"/', $page->html(), $rows);

        expect(array_map(intval(...), $rows[1]))->toBe([...$field->pluck('id')->all(), $me->id])
            // The installed app has no back button.
            ->and($page->html())->toContain('href="'.route('bowl.standings').'"')
            ->not->toContain('data-bowl-private');
    });

    it('is opened by every card that names it', function () {
        bowlScreen([6, 6]);
        $me = bowlScreenPlayer();

        foreach (['bowl-home', 'bowl', 'bowl-standings'] as $screen) {
            expect(Livewire::actingAs($me)->test($screen)->html())
                ->toMatch('/<a\b[^>]*href="[^"]*\/bowls\/challenge"[^>]*data-bowl-challenge\s*>/s', $screen);
        }
    });

    it('is drawn into the mail\'s picture, so changing either means drawing it again', function () {
        // public/brand/skin/gift-card.png has both words in it.
        expect(Bowl::PRIZE)->toBe('$25 Amazon eGift card')
            ->and(Bowl::CHALLENGE)->toBe('Stocking Stuffer Bowl Challenge');
    });

    it('is not promised while the bowl is closed', function () {
        bowlSlate([6]);

        foreach (['home', 'bowl', 'bowl.standings', 'bowl.challenge'] as $route) {
            $this->get(route($route))->assertOk()->assertDontSee(Bowl::PRIZE);
        }
    });

    it('moves nothing on a tap', function () {
        $slateGame = bowlScreen([6, 6])->games->first();
        $card = fn (string $html) => preg_match('/<a\b(?:(?!<a\b).)*?data-bowl-challenge.*?<\/a>/s', $html, $found) ? $found[0] : null;

        foreach (['bowl-home', 'bowl'] as $screen) {
            $page = Livewire::actingAs(bowlScreenPlayer())->test($screen);
            $before = $card($page->html());

            expect($before)->not->toBeNull()
                ->and($card($page->call('pick', $slateGame->id, $slateGame->game->home_team_id)->html()))->toBe($before);
        }
    });
});

describe('a private group', function () {
    it('never wears the Challenge\'s card, and says where the prize is', function () {
        bowlScreen([6]);
        $me = bowlScreenPlayer();
        $group = challengeGroup($me);

        Livewire::actingAs($me)->test('bowl-standings')
            ->assertSeeHtml('data-bowl-challenge')
            ->assertSeeHtml('data-bowl-private');

        // Both are on the one page now, so each board is read on its own.
        $html = Livewire::actingAs($me)->test('bowl-standings')->html();
        $private = bowlBoard($html, $group->code);
        $challenge = bowlBoard($html, 'overall');

        expect($private)->toContain(Voice::line('bowl.groups.private', for: $me))
            ->not->toContain('data-bowl-challenge')
            ->not->toContain(Bowl::PRIZE)
            ->and($challenge)->toContain('data-bowl-challenge')
            ->toContain(Bowl::PRIZE)
            ->not->toContain('data-bowl-private');
    });

    it('is named for what it is, beside the Challenge by its name', function () {
        bowlScreen([6]);
        $me = bowlScreenPlayer();
        challengeGroup($me);

        Livewire::actingAs($me)->test('bowl-standings')
            ->assertSee('Rocky Top Regulars')
            ->assertDontSee('Everybody</');
    });

    it('is told on Home that one set of picks counts everywhere, and offered another', function () {
        bowlScreen([6]);
        $me = bowlScreenPlayer();

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSee(Voice::line('bowl.groups.same', Bowl::challenge(), $me))
            ->assertSeeHtml('data-bowl-start')
            ->assertDontSeeHtml('data-bowl-another');

        challengeGroup($me);

        Livewire::actingAs($me)->test('bowl-home')
            ->assertSeeHtml('href="'.route('bowl.standings').'#bowl-start"');
        Livewire::actingAs($me)->test('bowl-standings')->assertSeeHtml('id="bowl-start"');
    });
});

describe('what a link unfurls as', function () {
    $meta = fn (string $html, string $property) => preg_match('/<meta property="og:'.$property.'" content="([^"]*)"/', $html, $found)
        ? html_entity_decode($found[1], ENT_QUOTES)
        : null;

    it('is the game and its prize, not the regular season', function (string $route) use ($meta) {
        bowlScreen([6]);
        $html = $this->get(route($route))->assertOk()->getContent();

        expect($meta($html, 'title'))->toBe("Bowl Pick'em")
            ->and($meta($html, 'description'))->toBe(Voice::line('bowl.challenge.meta', Bowl::challenge()));
    })->with(['home', 'bowl', 'bowl.standings']);

    it('is the Challenge by name on its own page', function () use ($meta) {
        bowlScreen([6]);
        $html = $this->get(route('bowl.challenge'))->assertOk()->getContent();

        expect($meta($html, 'title'))->toBe(Bowl::CHALLENGE)
            ->and($meta($html, 'description'))->toContain(Bowl::PRIZE);
    });

    it('is the group\'s own name on a group\'s link', function () use ($meta) {
        bowlScreen([6]);
        $group = challengeGroup(bowlScreenPlayer());
        $html = $this->get(route('bowl.group', $group->code))->assertOk()->getContent();

        expect($meta($html, 'title'))->toBe("Rocky Top Regulars · Bowl Pick'em")
            ->and($meta($html, 'description'))->toContain('Rocky Top Regulars is picking every bowl')
            ->and($meta($html, 'description'))->toContain(Bowl::PRIZE);
    });

    it('is the brand\'s while the bowl is closed', function () use ($meta) {
        bowlSlate([6]);

        expect($meta($this->get(route('bowl'))->assertOk()->getContent(), 'title'))->toBe((new PageMeta)->title());
    });
});

describe('the copy', function () {
    it('names the Challenge and the prize in every register that sells either', function (ContentRating $rating) {
        $me = User::factory()->make(['content_rating' => $rating]);

        foreach (['bowl.challenge.meta', 'bowl.challenge.meta_group'] as $key) {
            expect(Voice::line($key, ['group' => 'Rocky Top', ...Bowl::challenge()], $me))
                ->toContain(Bowl::CHALLENGE)
                ->toContain(Bowl::PRIZE)
                ->not->toMatch('/:[a-z_]+/');
        }

        expect(Voice::line('bowl.challenge.prize', Bowl::challenge(), $me))->toContain(Bowl::PRIZE)
            // The founder's tie rule decides who is paid, so every reader gets it whole.
            ->and(Voice::line('bowl.challenge.tie', for: $me))->toContain("A tie goes to the closest guess at that game's total points")
            ->and(Voice::line('bowl.groups.same', Bowl::challenge(), $me))->toContain(Bowl::CHALLENGE);
    })->with(ContentRating::cases());

    it('swears in no register', function () {
        $lines = bowlLines();
        expect(count($lines))->toBeGreaterThan(30);

        foreach ($lines as $key => $variants) {
            foreach ($variants as $register => $line) {
                expect($line)->not->toMatch('/\b(damn\w*|goddamn\w*|hell|ass|asses|\w+ass|shit\w*|bullshit|piss\w*|bitch\w*|bastard\w*|crap\w*|fuck\w*|screw\w*)\b/i', "{$key}.{$register}: {$line}");
            }
        }
    });

    it('says outright that a private group has no prize, wherever it describes one', function (string $key) {
        foreach (ContentRating::cases() as $rating) {
            $me = User::factory()->make(['content_rating' => $rating]);

            expect(Voice::line($key, ['group' => 'Rocky Top', ...Bowl::challenge()], $me))->toMatch('/\bno prize\b/i', "{$key}.{$rating->value}");
        }
    })->with([
        'bowl.groups.same',
        'bowl.groups.private',
        'bowl.groups.start',
        'notify.bowl_invite.start',
        'notify.bowl_group_invite.challenge',
    ]);

    it('puts the prize in the opening mail, and never in its subject', function () {
        bowlScreen([6]);
        $pat = bowlScreenPlayer();
        $mail = (new BowlInvite(mail: true))->toMail($pat);

        $html = (string) $mail->render();

        // In the gold panel, naming whose first place pays.
        expect($html)->toContain('#f2b441')
            ->and(strip_tags($html))->toContain(Bowl::CHALLENGE)
            ->and($html)->toContain(e(Bowl::PRIZE))
            ->and($mail->subject)->not->toContain('gift')
            ->and($mail->subject)->not->toContain('$');
    });
});

describe('the gold card in a mail', function () {
    it('is the picture under the skin, and says the prize without it', function () {
        config(['cfb.skin' => 'holiday']);
        bowlScreen([6]);
        $mail = (new BowlInvite(mail: true))->toMail(bowlScreenPlayer());
        $html = (string) $mail->render();

        expect($html)->toMatch('/<img src="[^"]*brand\/skin\/gift-card\.png"[^>]*alt="First place: '.preg_quote(e(Bowl::PRIZE), '/').'/')
            // Blocked images leave the line under it, in words.
            ->and(html_entity_decode(strip_tags($html)))->toContain('First place wins a '.Bowl::PRIZE)
            // Twice the 358px it is shown at.
            ->and(array_slice(getimagesize(public_path('brand/skin/gift-card.png')), 0, 2))->toBe([716, 384]);
    });

    it('is the plain gold panel with no skin', function () {
        bowlScreen([6]);

        expect((string) (new BowlInvite(mail: true))->toMail(bowlScreenPlayer())->render())
            ->not->toContain('gift-card.png')
            ->toContain('#f2b441');
    });
});

describe('the string of lights on Home', function () {
    it('sticks for a seated reader, outside the scene that clips', function () {
        bowlScreen([6, 6]);

        $html = Livewire::actingAs(bowlScreenPlayer())->test('bowl-home')->html();

        expect($html)->toMatch('/class="sticky top-\[var\(--chrome-offset\)\][^"]*" data-bowl-string/')
            ->and(substr_count($html, 'data-bowl-lights'))->toBe(1)
            ->and(strpos($html, 'data-bowl-lights'))->toBeLessThan(strpos($html, 'data-bowl-scene'))
            ->and(substr_count($html, 'data-bowl-brand'))->toBe(1);
    });

    it('stays in the scene for a guest, who has nothing to light', function () {
        bowlScreen([6, 6]);

        $html = Livewire::test('bowl-home')->html();

        expect($html)->not->toContain('data-bowl-string')
            ->and(substr_count($html, 'data-bowl-lights'))->toBe(1)
            ->and(strpos($html, 'data-bowl-lights'))->toBeGreaterThan(strpos($html, 'data-bowl-scene'));
    });
});
