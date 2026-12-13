<?php

use App\Actions\EnterBowlDoor;
use App\Actions\SendSignInLink;
use App\Enums\SignInDestination;
use App\Jobs\Middleware\ThrottleMail;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\User;
use App\Notifications\SignInLinkNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\Bowl;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * THE BOWL DOOR (bowl-pickem.md, slice 5): first name, last name, email, one
 * button. A new address is signed in and seated; a held one is mailed a
 * sign-in link that lands back on the same /bowls/{code}; a signed-in reader
 * has no door and is seated. Closed, nobody but an admin gets past "not open
 * yet", and the door creates nothing.
 */

function openTheBowl(): void
{
    bowlSlate([6]);

    test()->travelTo('2026-12-20 12:00:00');
    config(['cfb.bowl_open' => true]);

    expect(Bowl::isOpen())->toBeTrue();
}

function walkThroughTheDoor(string $email, ?string $code = null, string $first = 'Pat', string $last = 'Summitt')
{
    return Livewire::test('bowl', $code === null ? [] : ['code' => $code])
        ->set('firstName', $first)
        ->set('lastName', $last)
        ->set('email', $email)
        ->call('enter');
}

beforeEach(function () {
    Notification::fake();
});

describe('an address nobody holds', function () {
    it('creates a passwordless account, signs it in remembered, seats it and sends one confirm mail', function () {
        openTheBowl();
        [$house] = bowlHouse();
        $group = Group::factory()->bowlGroup()->create();
        Event::fake([Registered::class]);

        walkThroughTheDoor('New.Player@Example.com', $group->code)
            ->assertHasNoErrors()
            ->assertRedirect(route('bowl.group', ['code' => $group->code], absolute: false));

        $user = User::query()->where('email', 'new.player@example.com')->sole();

        expect($user->first_name)->toBe('Pat')
            ->and($user->last_name)->toBe('Summitt')
            ->and($user->password)->toBeNull()
            ->and($user->hasVerifiedEmail())->toBeFalse()
            ->and(auth()->id())->toBe($user->id)
            ->and(auth()->viaRemember() || $user->fresh()->remember_token !== null)->toBeTrue()
            ->and(Bowl::seatOf($user, $house))->not->toBeNull()
            ->and(GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $user->id])->exists())->toBeTrue();

        Event::assertDispatchedTimes(Registered::class, 1);
    });

    it('sends exactly one mail, the sign-in-and-confirm one, and lands its link on /bowls', function () {
        openTheBowl();

        walkThroughTheDoor('newcomer@example.com');

        $user = User::query()->where('email', 'newcomer@example.com')->sole();

        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 1);
        Notification::assertCount(1);

        $mail = (new VerifyEmailNotification)->toMail($user);

        expect($mail->actionUrl)->toContain('/sign-in/')
            ->and($mail->actionUrl)->toContain('to='.SignInDestination::Bowl->value);
    });

    it('counts the new account\'s mail against the daily budget', function () {
        openTheBowl();
        config(['cfb.mail_daily_budget' => 100]);

        walkThroughTheDoor('budget@example.com');

        expect(RateLimiter::attempts(ThrottleMail::KEY))->toBe(1);
    });
});

describe('an address somebody holds', function () {
    it('signs nobody in, mails a link back to the same /bowls/{code}, and offers the password', function () {
        openTheBowl();
        $group = Group::factory()->bowlGroup()->create();
        $member = User::factory()->create(['email' => 'member@example.com']);

        walkThroughTheDoor('Member@Example.com', $group->code, 'Some', 'Stranger')
            ->assertHasNoErrors()
            ->assertSet('linkSent', true)
            ->assertSeeHtml('data-bowl-link-sent')
            ->assertSee(Voice::line('bowl.door.sent'))
            ->assertSee('Use your password instead');

        expect(auth()->check())->toBeFalse()
            ->and(User::query()->where('email', 'member@example.com')->count())->toBe(1)
            ->and($member->fresh()->first_name)->not->toBe('Some')
            ->and(GroupMember::query()->where('user_id', $member->id)->exists())->toBeFalse()
            ->and(session('url.intended'))->toBe(route('bowl.group', ['code' => $group->code], absolute: false));

        Notification::assertSentTo($member, SignInLinkNotification::class, function (SignInLinkNotification $link) use ($group) {
            return $link->to === SignInDestination::Bowl && $link->code === $group->code;
        });
    });

    it('never mails a dead code in the link', function () {
        openTheBowl();
        $member = User::factory()->create(['email' => 'member@example.com']);

        walkThroughTheDoor('member@example.com', 'NOSUCH99');

        Notification::assertSentTo($member, SignInLinkNotification::class, fn (SignInLinkNotification $link) => $link->code === null);
    });

    it('lands the member\'s link back on /bowls/{code} and seats them there', function () {
        openTheBowl();
        [$house] = bowlHouse();
        $group = Group::factory()->bowlGroup()->create();
        $member = User::factory()->create();

        $url = SignInLink::requested($member, SignInDestination::Bowl, $group->code);

        $this->post($url)->assertRedirect(route('bowl.group', ['code' => $group->code], absolute: false));
        $this->assertAuthenticatedAs($member);

        $this->get(route('bowl.group', ['code' => $group->code]))
            ->assertOk()
            ->assertSeeHtml('data-bowl-seated');

        expect(Bowl::seatOf($member, $house))->not->toBeNull()
            ->and(GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $member->id])->exists())->toBeTrue();
    });
});

describe('the sign-in link\'s bowl destination', function () {
    it('refuses a tampered code', function () {
        $member = User::factory()->create();
        $url = SignInLink::requested($member, SignInDestination::Bowl, 'ABCD1234');

        $this->get(str_replace('code=ABCD1234', 'code=WXYZ9876', $url))->assertForbidden();
        $this->assertGuest();
    });

    it('refuses a signed code the destination does not take', function (string $to, string $code) {
        $member = User::factory()->create();

        // Signed by the app's own key: only a minting bug could make these,
        // and the controller still refuses them rather than redirecting.
        $url = URL::temporarySignedRoute('sign-in.link', now()->addHour(), [
            'user' => $member->id, 'nonce' => str_repeat('a', 40), 'to' => $to, 'code' => $code,
        ]);

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();
        $this->assertGuest();
    })->with([
        'a code on Home' => ['home', 'ABCD1234'],
        'a path for a code' => ['bowl', '../admin'],
        'a URL for a code' => ['bowl', 'https://evil.example'],
        'lower case' => ['bowl', 'abcd1234'],
    ]);

    it('refuses to mint a link the controller would refuse', function () {
        $member = User::factory()->create();

        expect(fn () => SignInLink::requested($member, SignInDestination::Home, 'ABCD1234'))->toThrow(InvalidArgumentException::class)
            ->and(fn () => SignInLink::requested($member, SignInDestination::Bowl, '//evil'))->toThrow(InvalidArgumentException::class);
    });

    it('builds the bowl paths with route(), never from input', function () {
        expect(SignInDestination::Bowl->url())->toBe('/bowls')
            ->and(SignInDestination::Bowl->url('ABCD1234'))->toBe('/bowls/ABCD1234')
            ->and(Bowl::PATH)->toBe(route('bowl', absolute: false));
    });
});

describe('the old address', function () {
    it('still works, code, query string and all, for every link already sent', function (string $old, string $new) {
        // 302: a browser keeps a 301 forever.
        $this->get($old)->assertStatus(302)->assertRedirect($new);
    })->with([
        'the house' => ['/bowl', '/bowls'],
        'a group link' => ['/bowl/ABCD1234', '/bowls/ABCD1234'],
        'the standings of one group' => ['/bowl/standings?group=ABCD1234', '/bowls/standings?group=ABCD1234'],
        'a code nobody has' => ['/bowl/not-a-code', '/bowls/not-a-code'],
    ]);
});

describe('signed in already', function () {
    it('shows no door and seats them, in the Bowl Group when the code is live', function () {
        openTheBowl();
        [$house] = bowlHouse();
        $group = Group::factory()->bowlGroup()->create();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('bowl.group', ['code' => strtolower($group->code)]))
            ->assertOk()
            ->assertSeeHtml('data-bowl-seated')
            ->assertDontSeeHtml('data-bowl-door')
            ->assertSee(Voice::line('bowl.seated_group', ['group' => $group->name], $user));

        expect(Bowl::seatOf($user, $house))->not->toBeNull()
            ->and(GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $user->id])->exists())->toBeTrue();
    });
});

describe('a dead code', function () {
    it('says so on the page, never a 404, and the door still seats the house', function () {
        openTheBowl();

        $this->get('/bowls/not-a-code')
            ->assertOk()
            ->assertSeeHtml('data-bowl-dead-code')
            ->assertSeeHtml('data-bowl-door');
    });

    it('is a weekly group\'s code too: this door never seats into one', function () {
        openTheBowl();
        $private = Group::factory()->create();
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('bowl.group', ['code' => $private->code]))
            ->assertOk()
            ->assertSeeHtml('data-bowl-dead-code');

        expect(GroupMember::query()->where(['group_id' => $private->id, 'user_id' => $user->id])->exists())->toBeFalse()
            ->and(Bowl::seatOf($user))->not->toBeNull();
    });

    it('is not the house\'s own code', function () {
        openTheBowl();
        [$house] = bowlHouse();

        $this->get(route('bowl.group', ['code' => $house->code]))
            ->assertOk()
            ->assertDontSeeHtml('data-bowl-dead-code');
    });
});

describe('not open yet', function () {
    it('shows everybody but an admin a plain page with no door', function () {
        bowlSlate([6]);

        expect(Bowl::isOpen())->toBeFalse();

        $this->get(route('bowl'))
            ->assertOk()
            ->assertSeeHtml('data-bowl-closed')
            ->assertSee(Voice::line('bowl.closed'))
            ->assertDontSeeHtml('data-bowl-door');

        $member = User::factory()->create();

        $this->actingAs($member)->get(route('bowl'))
            ->assertOk()
            ->assertSeeHtml('data-bowl-closed')
            ->assertDontSeeHtml('data-bowl-start');

        expect(Bowl::seatOf($member))->toBeNull();
    });

    it('gives a signed-in admin the real thing', function () {
        bowlSlate([6]);
        $admin = User::factory()->create(['admin' => true]);

        $this->actingAs($admin)->get(route('bowl'))
            ->assertOk()
            ->assertDontSeeHtml('data-bowl-closed')
            ->assertSeeHtml('data-bowl-seated');

        // "Start a group" is on the Standings screen.
        $this->actingAs($admin)->get(route('bowl.standings'))
            ->assertOk()
            ->assertSeeHtml('data-bowl-start');
    });

    it('creates no account and seats nobody, even through a forged call', function () {
        bowlSlate([6]);

        walkThroughTheDoor('early@example.com')->assertHasErrors('email');

        expect(User::query()->where('email', 'early@example.com')->exists())->toBeFalse()
            ->and(GroupMember::query()->exists())->toBeFalse()
            ->and(auth()->check())->toBeFalse();

        Notification::assertNothingSent();
    });
});

describe('the door\'s limits', function () {
    it('holds a named limit per address, counted on every submission', function () {
        openTheBowl();
        User::factory()->create(['email' => 'held@example.com']);
        $door = app(EnterBowlDoor::class);

        foreach (range(1, EnterBowlDoor::PER_ADDRESS) as $attempt) {
            expect($door->handle('A', 'B', 'held@example.com', '10.0.0.'.$attempt)['outcome'])->toBe(EnterBowlDoor::LINK_SENT);

            // SendSignInLink keeps its own per-address count; clear it so
            // the refusal below can only be the DOOR's limit.
            RateLimiter::clear('sign-in-link:address:'.hash('sha256', 'held@example.com'));
        }

        $refused = $door->handle('A', 'B', 'HELD@example.com', '10.0.0.99');

        expect($refused['outcome'])->toBe(EnterBowlDoor::WAIT)
            ->and($refused['wait'])->toBeGreaterThan(0)
            ->and($refused['wait'])->toBeLessThanOrEqual(EnterBowlDoor::ADDRESS_WINDOW_SECONDS);
    });

    it('holds a named limit per IP, and a refused knock creates nothing', function () {
        openTheBowl();
        $door = app(EnterBowlDoor::class);

        foreach (range(1, EnterBowlDoor::PER_IP) as $n) {
            expect($door->handle('A', 'B', "new{$n}@example.com", '10.0.0.1')['outcome'])->toBe(EnterBowlDoor::SEATED);
        }

        expect($door->handle('A', 'B', 'one-more@example.com', '10.0.0.1')['outcome'])->toBe(EnterBowlDoor::WAIT)
            ->and(User::query()->where('email', 'one-more@example.com')->exists())->toBeFalse()
            // A different IP is its own count.
            ->and($door->handle('A', 'B', 'one-more@example.com', '10.0.0.2')['outcome'])->toBe(EnterBowlDoor::SEATED);
    });

    it('shows the throttle on the screen', function () {
        openTheBowl();

        foreach (range(1, EnterBowlDoor::PER_IP) as $n) {
            RateLimiter::hit('bowl-door:ip:127.0.0.1', EnterBowlDoor::IP_WINDOW_SECONDS);
        }

        walkThroughTheDoor('late@example.com')->assertHasErrors('email');

        expect(User::query()->where('email', 'late@example.com')->exists())->toBeFalse();
    });

    it('spells its windows out as positive constants', function () {
        expect(EnterBowlDoor::ADDRESS_WINDOW_SECONDS)->toBeGreaterThan(0)
            ->and(EnterBowlDoor::IP_WINDOW_SECONDS)->toBeGreaterThan(0)
            // The held-address path also rides SendSignInLink's own limits.
            ->and(SendSignInLink::PER_ADDRESS)->toBeGreaterThan(0);
    });
});
