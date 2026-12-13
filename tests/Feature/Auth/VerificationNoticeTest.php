<?php

use App\Enums\ContentRating;
use App\Models\GroupMember;
use App\Models\User;
use App\Support\Bowl;
use App\Support\Voice;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/**
 * Somebody the bowl door made: no password, unconfirmed, seated in the bowl
 * house. Seated the way MakeBowlPickTest and BowlGroupsTest seat one.
 */
function noticeBowlPlayer(array $attributes = []): User
{
    bowlPostseason();
    [$house] = bowlHouse();

    $player = User::factory()->unverified()->passwordless()->create($attributes);

    GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $player->id]);

    expect(Bowl::seatOf($player))->not->toBeNull();

    return $player;
}

/**
 * The verify notice screen's poll — the reader is standing at the door they
 * just knocked on, and the mail click happens in ANOTHER tab. checkVerified
 * is how this one finds out: it flashes verify.moment and redirects, which
 * both lands the celebration and ends the poll.
 */
describe('the waiting surface', function () {
    it('polls while unverified, and only exists while unverified', function () {
        // 10s: the wait it measures is "open the mail app, find the
        // message, tap the link" — a 3s cadence spent twenty queries
        // learning nothing while the reader read their inbox.
        $this->actingAs(User::factory()->unverified()->create())
            ->get(route('verification.notice'))
            ->assertOk()
            ->assertSee('wire:poll.10s="checkVerified"', escape: false);
    });

    it('bounces an already-verified visitor straight home', function () {
        $this->actingAs(User::factory()->create())
            ->get(route('verification.notice'))
            ->assertRedirect(route('home'));
    });

    it('does nothing while the email stays unverified', function () {
        Livewire::actingAs(User::factory()->unverified()->create())
            ->test('auth.verify-email')
            ->call('checkVerified')
            ->assertNoRedirect();
    });

    it('flashes the moment and leaves when verification lands', function () {
        $user = User::factory()->unverified()->create();

        $component = Livewire::actingAs($user)->test('auth.verify-email');

        $user->forceFill(['email_verified_at' => now()])->save();

        $component->call('checkVerified')->assertRedirect(route('home'));

        // The flash must survive into the landing render — this is the
        // whole reason the poll redirects rather than just re-rendering.
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-verified-celebration', escape: false);
    });
});

/**
 * WHERE THE WAIT ENDS. The poll, the already-confirmed bounce and the resend
 * button all leave this screen by one door. With no intended URL in the
 * session that door asks Bowl::confirmationLanding() — the answer the mailed
 * sign-in-and-confirm link is minted from, so the tab that waited and the tab
 * that clicked agree. Somebody seated in the bowl house got here from /bowls's
 * band, a plain link that stores no intended URL, and Home opens onboarding
 * and the team picker, which are on no bowl path (bowl-pickem.md, "Not
 * building"). Everybody else lands on Home, exactly as before.
 */
describe('where the wait ends', function () {
    it('lands a seated bowl player back on /bowls when the poll sees the confirmation', function () {
        // The real walk: the bowl is open, a signed-in reader is seated on
        // arrival at /bowls, and the band's Resend opens this screen.
        bowlSlate([6]);
        $this->travelTo('2026-12-20 12:00:00');
        config(['cfb.bowl_open' => true]);

        $player = User::factory()->unverified()->passwordless()->create();

        // The band is on the page, and its Resend is a link to this screen.
        $this->actingAs($player)
            ->get(route('bowl'))
            ->assertOk()
            ->assertSee('data-bowl-confirm="window"', escape: false)
            ->assertSee('href="'.route('verification.notice').'"', escape: false);

        expect(Bowl::seatOf($player))->not->toBeNull();

        // Nothing on that walk says where to go back to, so the screen's own
        // default is the whole answer.
        $this->get(route('verification.notice'))
            ->assertOk()
            ->assertSessionMissing('url.intended');

        $component = Livewire::actingAs($player)->test('auth.verify-email');

        $player->forceFill(['email_verified_at' => now()])->save();

        $component->call('checkVerified')->assertRedirect(route('bowl'));

        $this->get(route('bowl'))->assertOk();
    });

    it('still lands a reader with no bowl seat on Home, with a bowl house standing', function () {
        bowlPostseason();
        bowlHouse();

        // A weekly seat is not a bowl seat.
        $user = User::factory()->unverified()->create();
        GroupMember::factory()->create(['user_id' => $user->id]);

        expect(Bowl::seatOf($user))->toBeNull();

        $component = Livewire::actingAs($user)->test('auth.verify-email');

        $user->forceFill(['email_verified_at' => now()])->save();

        $component->call('checkVerified')->assertRedirect(route('home'));

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('data-verified-celebration', escape: false);
    });

    it('lets an intended URL win over /bowls, as it wins over Home', function () {
        $player = noticeBowlPlayer();

        session(['url.intended' => route('account', absolute: false)]);

        $component = Livewire::actingAs($player)->test('auth.verify-email');

        $player->forceFill(['email_verified_at' => now()])->save();

        $component->call('checkVerified')->assertRedirect(route('account'));
    });

    it('bounces an already-confirmed bowl player to /bowls, never to Home', function () {
        $player = noticeBowlPlayer(['email_verified_at' => now()]);

        $this->actingAs($player)
            ->get(route('verification.notice'))
            ->assertRedirect(route('bowl'));
    });

    it('sends the resend button the same way once the confirmation has landed', function (bool $seated, string $landing) {
        Notification::fake();

        // Confirmed in the other tab, then Resend tapped before the poll ticked.
        $reader = $seated ? noticeBowlPlayer() : User::factory()->unverified()->create();

        $component = Livewire::actingAs($reader)->test('auth.verify-email');

        $reader->forceFill(['email_verified_at' => now()])->save();

        $component->call('sendVerification')->assertRedirect(route($landing));

        Notification::assertNothingSent();
    })->with([
        'a seated bowl player' => [true, 'bowl'],
        'everybody else' => [false, 'home'],
    ]);
});

describe('the Home celebration', function () {
    it('agrees with itself before Alpine boots: flash present means no cloak', function () {
        /*
         * The server value feeds BOTH the Alpine initial state and the
         * conditional x-cloak (the opensToMoment pattern) — these pin the
         * two renders so pre-paint can never disagree with post-boot.
         */
        session()->flash('verify.moment', true);

        $html = $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->content();

        $celebration = substr($html, strpos($html, 'data-verified-celebration') - 400, 500);

        expect($celebration)->toContain('celebrated: true')
            ->and($celebration)->not->toContain('x-cloak');
    });

    it('renders cloaked and inert without the flash', function () {
        $html = $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->content();

        $celebration = substr($html, strpos($html, 'data-verified-celebration') - 400, 500);

        expect($celebration)->toContain('celebrated: false')
            ->and($celebration)->toContain('x-cloak');
    });

    it('is one-load by construction: gone on the reload', function () {
        // Through the REAL flow: the verify request itself flashes, the
        // next request celebrates, the one after does not. Priming the
        // flash outside a request skips an aging cycle and lies here.
        $user = User::factory()->unverified()->create();

        $url = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
            'id' => $user->id,
            'hash' => sha1($user->email),
        ]);

        $this->actingAs($user)->get($url)->assertRedirect(route('home'));

        $landing = $this->get(route('home'))->assertOk()->content();
        $celebration = substr($landing, strpos($landing, 'data-verified-celebration') - 400, 500);

        expect($celebration)->toContain('celebrated: true');

        $reload = $this->get(route('home'))->assertOk()->content();
        $celebration = substr($reload, strpos($reload, 'data-verified-celebration') - 400, 500);

        expect($celebration)->toContain('celebrated: false');
    });
});

describe('the voice', function () {
    it('speaks every landing and celebration line in every register, escalating', function () {
        $keys = [
            'verify.landing.title', 'verify.landing.reward', 'verify.landing.body',
            'verify.landing.body_app', 'verify.celebration.body',
        ];

        foreach ($keys as $key) {
            $pg = Voice::line($key, for: User::factory()->make(['content_rating' => ContentRating::Pg]));
            $r = Voice::line($key, for: User::factory()->make(['content_rating' => ContentRating::R]));

            expect($pg)->not->toBe('')
                ->and($r)->not->toBe('')
                ->and($r)->not->toBe($pg);
        }
    });

    it('keeps the coach-back instruction legible in every register', function () {
        // The joke rides around the instruction, never through it.
        foreach (ContentRating::cases() as $rating) {
            $line = Voice::line('verify.landing.body', for: User::factory()->make(['content_rating' => $rating]));

            expect(str_contains($line, 'home screen'))->toBeTrue();
        }
    });
});
