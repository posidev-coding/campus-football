<?php

use App\Enums\ContentRating;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;

it('renders the login screen', function () {
    $this->get(route('login'))->assertOk()->assertSee('Welcome back');
});

it('logs a user in with valid credentials', function () {
    $user = User::factory()->create();

    Livewire::test('auth.login')
        ->set('email', $user->email)
        ->set('password', 'password')
        ->call('login')
        ->assertHasNoErrors();

    $this->assertAuthenticatedAs($user);
});

it('rejects an invalid password', function () {
    $user = User::factory()->create();

    Livewire::test('auth.login')
        ->set('email', $user->email)
        ->set('password', 'not-the-password')
        ->call('login')
        ->assertHasErrors('email');

    $this->assertGuest();
});

it('registers a new user and fires the Registered event', function () {
    Event::fake();

    Livewire::test('auth.register')
        ->set('first_name', 'Gunner')
        ->set('last_name', 'Stockton')
        ->set('email', 'gunner@example.com')
        ->set('password', 'password-that-passes')
        ->set('password_confirmation', 'password-that-passes')
        ->call('register')
        ->assertHasNoErrors();

    // Registered drives the verification email, which is what makes the
    // MustVerifyEmail contract actually do something.
    Event::assertDispatched(Registered::class);

    $user = User::whereEmail('gunner@example.com')->sole();

    expect($user->admin)->toBeFalse()
        ->and($user->first_name)->toBe('Gunner')
        ->and($user->last_name)->toBe('Stockton')
        // Registration no longer asks for a handle; null means never claimed,
        // and claiming lives on Account. Never a generated default.
        ->and($user->handle)->toBeNull()
        // Plenty of places just want to print a person, so `name` still works.
        ->and($user->name)->toBe('Gunner Stockton')
        // Untouched by the form, so the default is what lands.
        ->and($user->content_rating)->toBe(ContentRating::Pg13);

    $this->assertAuthenticatedAs($user);
});

it('hands a fresh registrant to the team picker, same as the wizard', function () {
    /*
     * The gap this pins shut: header-form registrants used to land on plain
     * Home with the picker closed, finished with zero teams, and — because
     * the tour needs something to point at — never saw the tour either.
     * The session flash opens the picker exactly like the overlay's own
     * hand-off — and the redirect is a CLEAN url, because a query param
     * here was captured into installed web clips and haunted every launch.
     */
    Livewire::test('auth.register')
        ->set('first_name', 'Gunner')
        ->set('last_name', 'Stockton')
        ->set('email', 'gunner@example.com')
        ->set('password', 'password-that-passes')
        ->set('password_confirmation', 'password-that-passes')
        ->call('register')
        ->assertRedirect(route('home', absolute: false));

    expect(session()->has('onboarding.moment'))->toBeTrue();
});

it('will not register a duplicate email', function () {
    User::factory()->create(['email' => 'taken@example.com']);

    Livewire::test('auth.register')
        ->set('first_name', 'Someone')
        ->set('last_name', 'Else')
        ->set('email', 'taken@example.com')
        ->set('password', 'password-that-passes')
        ->set('password_confirmation', 'password-that-passes')
        ->call('register')
        ->assertHasErrors('email');
});

it('logs a user out', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post(route('logout'))
        ->assertRedirect('/');

    $this->assertGuest();
});

it('does not leak whether an email exists on password reset', function () {
    // An unknown address must look exactly like a known one, or the form
    // becomes an account-enumeration oracle.
    Livewire::test('auth.forgot-password')
        ->set('email', 'nobody@example.com')
        ->call('sendPasswordResetLink')
        ->assertHasNoErrors()
        ->assertSet('status', 'If that email is on file, a reset link is on its way.');
});

/*
 * The handle rules (required-once-claimed, case-insensitive uniqueness, the
 * typing mask, min length) now live where the handle is actually claimed —
 * Account — and are covered by HandleClaimTest. Registration asks nothing.
 */

describe('content rating', function () {
    it('starts on the middle heat rather than blank', function () {
        // A preference with a sensible middle. An unset radio group reads as a
        // decision you must research before you are allowed to sign up.
        Livewire::test('auth.register')->assertSet('content_rating', ContentRating::Pg13->value);
    });

    it('offers a heat scale, and never a film rating', function () {
        /*
         * The 2026-08-31 relabel. Film ratings described a scale this app is
         * forbidden to deliver — measured across all 239 Voice families, PG
         * and PG-13 carry no profanity and R carries one mild word — so "R /
         * Anything Goes" over-promised the reader and volunteered a maturity
         * claim the copy never cashes. The values behind them are DATA and
         * stay put; only the names moved.
         */
        expect(ContentRating::Pg->label())->toBe('Mild')
            ->and(ContentRating::Pg13->label())->toBe('Medium')
            ->and(ContentRating::R->label())->toBe('Spicy')
            ->and(ContentRating::Pg->subLabel())->toBe('Light Ribbing')
            ->and(ContentRating::Pg13->subLabel())->toBe('Locker Room')
            ->and(ContentRating::R->subLabel())->toBe('No Mercy')
            // The stored values are the Voice map's keys and the users column:
            // renaming them to match the labels is a migration plus 239
            // rewritten families for nothing anybody can see.
            ->and(ContentRating::Pg13->value)->toBe('pg13')
            ->and(ContentRating::R->value)->toBe('r');

        // And the signup card — the first surface a marketed user meets —
        // shows the scale with no film rating left anywhere on it.
        $screen = Livewire::test('auth.register');

        $screen->assertSee('Spicy')
            ->assertSee('No Mercy')
            ->assertSee('how hot it runs')
            ->assertDontSee('PG-13')
            ->assertDontSee('Anything Goes');
    });

    it('stores the chosen rating', function () {
        Livewire::test('auth.register')
            ->set('first_name', 'Gunner')
            ->set('last_name', 'Stockton')
            ->set('email', 'gunner@example.com')
            ->set('password', 'password-that-passes')
            ->set('password_confirmation', 'password-that-passes')
            ->set('content_rating', ContentRating::R->value)
            ->call('register')
            ->assertHasNoErrors();

        expect(User::whereEmail('gunner@example.com')->sole()->content_rating)
            ->toBe(ContentRating::R);
    });

    it('refuses a rating that is not one of the three', function () {
        Livewire::test('auth.register')
            ->set('first_name', 'Gunner')
            ->set('last_name', 'Stockton')
            ->set('email', 'gunner@example.com')
            ->set('password', 'password-that-passes')
            ->set('password_confirmation', 'password-that-passes')
            ->set('content_rating', 'nc17')
            ->call('register')
            ->assertHasErrors('content_rating');
    });
});

/*
 * The screens somebody new meets first are drawn for a thumb (bowl-pickem.md,
 * slice 10): fields at 44px and the one action at 48, where Flux draws a form
 * at 40. The bowl door and the page a mailed link opens are held to the same
 * sizes in their own tests.
 */
describe('a front door, drawn for a thumb', function () {
    /** The first form on the page, from its tag to its close. */
    function frontDoorForm(string $html): string
    {
        $form = substr($html, strpos($html, '<form wire:submit'));

        return substr($form, 0, strpos($form, '</form>'));
    }

    it('sizes the sign-in screen: two fields, one action, and the way in without a password', function () {
        $html = $this->get(route('login'))->assertOk()->getContent();
        $form = frontDoorForm($html);

        expect(substr_count($form, 'min-h-11'))->toBe(2)
            ->and($form)->toMatch('/<button[^>]*type="submit"[^>]*class="[^"]*\bmin-h-12\b/s')
            ->and(substr_count($form, 'min-h-12'))->toBe(1);

        // "Email me a sign-in link" is the second way in, not the first: 44, not 48.
        $link = substr($html, strpos($html, 'data-sign-in-link-form'));
        $link = substr($link, 0, strpos($link, '</button>'));

        expect($link)->toContain('min-h-11')->not->toContain('min-h-12');
    });

    it('sizes the register screen: five fields and one action', function () {
        $form = frontDoorForm($this->get(route('register'))->assertOk()->getContent());

        expect(substr_count($form, 'min-h-11'))->toBe(5)
            ->and($form)->toMatch('/<button[^>]*type="submit"[^>]*class="[^"]*\bmin-h-12\b/s')
            ->and(substr_count($form, 'min-h-12'))->toBe(1);
    });

    it('gives "Forgot password?" a 44px target without moving it', function () {
        $html = $this->get(route('login'))->assertOk()->getContent();

        // 20px of type over the password field's label; its ::after adds
        // 12px above and below, which is the room it has on both sides.
        expect($html)->toMatch('/<a[^>]*class="[^"]*\bafter:absolute after:-inset-x-2 after:-inset-y-3\b[^"]*"[^>]*>\s*Forgot password\?\s*<\/a>/s');
    });

    it('gives the way out a 44px target without moving it', function () {
        $html = $this->get(route('login'))->assertOk()->getContent();

        // The tag holds Alpine code with a `>` in it, so it is cut out by
        // position: from the button's opening to its label.
        $end = strpos($html, '>Back</button>');
        $tag = substr($html, strrpos(substr($html, 0, $end), '<button'), $end);

        // A 32px button in the corner; its ::after adds 6px on every side.
        expect($end)->not->toBeFalse()
            ->and($tag)->toMatch('/class="relative [^"]*\bafter:absolute after:-inset-1\.5\b/');
    });
});
