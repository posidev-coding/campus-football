<?php

use App\Models\GroupMember;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Support\Facades\URL;

/**
 * Where a verify click LANDS — the branch VerifyEmailController takes on
 * User::hasInstalled(). An installed reader's tab has one job (bounce them
 * back to the app); everyone else lands on Home wearing the one-load
 * verify.moment flash. The ?verified=1 param this replaced was state in a
 * URL that nothing read — and a home-screen install captures the tab URL,
 * which is exactly why the flash idiom exists.
 */
function signedVerifyUrl(User $user): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);
}

/**
 * Seat somebody in the bowl house, the way MakeBowlPickTest and
 * BowlGroupsTest seat one. The readers here HAVE a password: a passwordless
 * account is mailed a sign-in link instead and never reaches this controller.
 */
function seatInBowlHouse(User $user): User
{
    bowlPostseason();
    [$house] = bowlHouse();

    GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

    expect(Bowl::seatOf($user))->not->toBeNull();

    return $user;
}

/** The opening tag of one of the off-ramp's two exits, found by its own marker. */
function verifiedExitTag(string $html, string $which): string
{
    preg_match('/<a\b[^>]*data-verified-exit="'.$which.'"[^>]*>/', $html, $tag);

    expect($tag)->not->toBeEmpty();

    return $tag[0];
}

describe('the landing branch', function () {
    it('sends an installed reader to the off-ramp, ignoring intended()', function () {
        $user = User::factory()->unverified()->installed()->create();

        // A stale deep link must not hijack the off-ramp — the tab's job is
        // to end, and the intended URL survives for its next consumer.
        $this->withSession(['url.intended' => route('account')])
            ->actingAs($user)
            ->get(signedVerifyUrl($user))
            ->assertRedirect(route('verification.done'))
            ->assertSessionMissing('verify.moment');
    });

    it('sends a browser-only reader to Home with the one-load flash', function () {
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)
            ->get(signedVerifyUrl($user))
            ->assertRedirect(route('home'))
            ->assertSessionHas('verify.moment');
    });

    it('lets an intended URL win on the browser branch, the register() precedent', function () {
        $user = User::factory()->unverified()->create();

        // The flash dies unread on that landing — accepted, same wording as
        // the onboarding hand-off.
        $this->withSession(['url.intended' => route('account')])
            ->actingAs($user)
            ->get(signedVerifyUrl($user))
            ->assertRedirect(route('account'));
    });

    it('treats a stale re-clicked link exactly like a fresh one', function () {
        $user = User::factory()->installed()->create(); // already verified

        $this->actingAs($user)
            ->get(signedVerifyUrl($user))
            ->assertRedirect(route('verification.done'));

        // The keyed grant pays nothing twice.
        expect($user->fresh()->walletEntries()->count())->toBeLessThanOrEqual(1);
    });
});

/**
 * A BOWL PLAYER'S CLICK. Every landing after a confirmation asks
 * Bowl::confirmationLanding(): the sign-in link a passwordless account is
 * mailed, the notice screen's waiting tab, and this controller. Somebody
 * seated in the bowl house lands on /bowls; Home opens onboarding and the team
 * picker, which are on no bowl path. Everybody else is untouched.
 */
describe('a bowl player\'s click', function () {
    it('lands a seated bowl player on /bowls, confirmed', function () {
        $player = seatInBowlHouse(User::factory()->unverified()->create());

        $this->actingAs($player)
            ->get(signedVerifyUrl($player))
            ->assertRedirect(route('bowl'));

        expect($player->fresh()->hasVerifiedEmail())->toBeTrue();
    });

    it('still lands a reader with no bowl seat on Home, with a bowl house standing', function () {
        bowlPostseason();
        bowlHouse();

        // A weekly seat is not a bowl seat.
        $user = User::factory()->unverified()->create();
        GroupMember::factory()->create(['user_id' => $user->id]);

        expect(Bowl::seatOf($user))->toBeNull();

        $this->actingAs($user)
            ->get(signedVerifyUrl($user))
            ->assertRedirect(route('home'))
            ->assertSessionHas('verify.moment');
    });

    it('lets an intended URL win over /bowls, as it wins over Home', function () {
        $player = seatInBowlHouse(User::factory()->unverified()->create());

        $this->withSession(['url.intended' => route('account')])
            ->actingAs($player)
            ->get(signedVerifyUrl($player))
            ->assertRedirect(route('account'));
    });

    it('lands a stale re-clicked link on /bowls too', function () {
        $player = seatInBowlHouse(User::factory()->create()); // already verified

        $this->actingAs($player)
            ->get(signedVerifyUrl($player))
            ->assertRedirect(route('bowl'));
    });

    it('still sends an installed bowl player to the off-ramp, whose exits lead to /bowls', function () {
        $player = seatInBowlHouse(User::factory()->unverified()->installed()->create());

        // The tab's job is still to end: the off-ramp wins over /bowls exactly
        // as it wins over an intended URL.
        $this->actingAs($player)
            ->get(signedVerifyUrl($player))
            ->assertRedirect(route('verification.done'));

        $html = $this->get(route('verification.done'))->assertOk()->content();

        expect(verifiedExitTag($html, 'browser'))->toContain('href="'.route('bowl').'"')
            ->and(verifiedExitTag($html, 'app'))->toContain('href="'.route('bowl').'"');

        // The button names the place it goes; the quiet link's label is the
        // same for everybody.
        $this->get(route('verification.done'))
            ->assertSee('Continue in browser')
            ->assertSee("Go to Bowl Pick'em")
            ->assertDontSee('Go to Home');
    });

    it('keeps both off-ramp exits on Home for a reader with no bowl seat', function () {
        bowlPostseason();
        bowlHouse();

        $html = $this->actingAs(User::factory()->installed()->create())
            ->get(route('verification.done'))
            ->assertOk()
            ->assertSee('Go to Home')
            ->assertDontSee("Go to Bowl Pick'em")
            ->content();

        expect(verifiedExitTag($html, 'browser'))->toContain('href="'.route('home').'"')
            ->and(verifiedExitTag($html, 'app'))->toContain('href="'.route('home').'"');
    });
});

describe('the off-ramp screen', function () {
    it('renders both stylesheet-branched bodies, coaching and in-app alike', function () {
        /*
         * The browser body coaches back to the icon; the in-app body exists
         * because Android link capturing can land this same screen INSIDE
         * the PWA. The split is CSS (data-install-only vs the inverse
         * marker), never JS, so neither can flash — a feature test can only
         * hold the markers and the copy.
         */
        $this->actingAs(User::factory()->installed()->create())
            ->get(route('verification.done'))
            ->assertOk()
            ->assertSee('data-install-only', escape: false)
            ->assertSee('data-standalone-only', escape: false)
            ->assertSee('Continue in browser')
            ->assertSee('Go to Home')
            ->assertSee(route('home'));
    });

    it('keeps the auth layout escape hatches', function () {
        // The depth-aware Back — this screen is still a screen someone can
        // change their mind on, installed app or not.
        $this->actingAs(User::factory()->installed()->create())
            ->get(route('verification.done'))
            ->assertOk()
            ->assertSee('window.cfbAppDepth > 1', false)
            ->assertSee('>Back</button>', false);
    });

    it('never claims a verification that has not happened', function () {
        $this->actingAs(User::factory()->unverified()->create())
            ->get(route('verification.done'))
            ->assertRedirect(route('verification.notice'));
    });

    it('is gated behind auth like the rest of the flow', function () {
        $this->get(route('verification.done'))->assertRedirect(route('login'));
    });
});
