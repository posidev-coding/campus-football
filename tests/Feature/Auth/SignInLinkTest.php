<?php

use App\Actions\SendSignInLink;
use App\Enums\SignInDestination;
use App\Jobs\MailSignInLink;
use App\Jobs\Middleware\ThrottleMail;
use App\Models\Contest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\SignInLinkUse;
use App\Models\User;
use App\Notifications\SignInLinkNotification;
use App\Notifications\VerificationReminderNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/*
 * Sign in by emailed link (bowl pick'em, slice 3). The invariants: a link
 * signs in exactly one account, exactly once, and only by a tap — never by
 * being opened; the first use confirms the address and ends every other
 * session; a passwordless account gets ONE mail wherever a confirmation mail
 * goes out; and the send form never says who is a member.
 */

/** Open the link as a browser that has never seen this app. */
function freshBrowser(): void
{
    test()->flushSession();
    Auth::forgetGuards();
}

beforeEach(function () {
    RateLimiter::clear(ThrottleMail::KEY);
});

describe('the password form', function () {
    it('answers a passwordless account with the ordinary failure, not an error', function () {
        $user = User::factory()->passwordless()->create();

        Livewire::test('auth.login')
            ->set('email', $user->email)
            ->set('password', 'anything-at-all')
            ->call('login')
            ->assertHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
        expect($user->fresh()->password)->toBeNull();
    });
});

describe('opening a link', function () {
    it('shows one button and signs nobody in, so a mail scanner cannot spend it', function () {
        $user = User::factory()->create(['first_name' => 'Pat']);
        $url = SignInLink::requested($user);

        $this->get($url)
            ->assertOk()
            ->assertSee('data-sign-in-link', false)
            ->assertSee('Sign me in')
            ->assertSee('Pat');

        $this->assertGuest();
        expect(SignInLinkUse::count())->toBe(0);
    });

    it('draws that one button for a thumb', function () {
        $html = $this->get(SignInLink::requested(User::factory()->create()))->assertOk()->getContent();

        $page = substr($html, strpos($html, 'data-sign-in-link'));
        $form = substr($page, strpos($page, '<form'), strpos($page, '</form>') - strpos($page, '<form'));

        // The whole page is this button: 48px, the bowl door's size, not a form's 40.
        expect(substr_count($form, 'type="submit"'))->toBe(1)
            ->and($form)->toMatch('/<button[^>]*type="submit"[^>]*class="[^"]*\bmin-h-12\b[^"]*\bw-full\b/s');
    });

    it('signs in the account it was minted for and no other', function () {
        $pat = User::factory()->create();
        $other = User::factory()->create();

        $this->post(SignInLink::requested($pat))->assertRedirect(route('home', absolute: false));

        $this->assertAuthenticatedAs($pat);
        expect(SignInLinkUse::sole()->user_id)->toBe($pat->id)
            ->and($other->fresh()->remember_token)->toBe($other->remember_token);
    });

    it('switches a browser signed in to somebody else over to the link\'s account', function () {
        $pat = User::factory()->create();
        $other = User::factory()->create();

        $this->actingAs($other)->post(SignInLink::requested($pat));

        $this->assertAuthenticatedAs($pat);
    });

    it('spends itself without a tap in a browser already signed in to its account', function () {
        $pat = User::factory()->create();

        $this->actingAs($pat)->get(SignInLink::requested($pat))->assertRedirect(route('home', absolute: false));

        $this->assertAuthenticatedAs($pat);
        expect(SignInLinkUse::count())->toBe(1);
    });
});

describe('a link works once', function () {
    it('signs nobody in on a second use in the same browser, and just goes to the destination', function () {
        $pat = User::factory()->create();
        $url = SignInLink::mailed($pat);

        $this->post($url);
        $this->assertAuthenticatedAs($pat);

        Auth::logout();

        $this->get($url)->assertRedirect(route('home', absolute: false));
        $this->assertGuest();

        $this->post($url)->assertRedirect(route('home', absolute: false));
        $this->assertGuest();
    });

    it('signs nobody in from a second browser — a forwarded mail does not hand over the account', function () {
        $pat = User::factory()->create();
        $url = SignInLink::mailed($pat);

        $this->post($url);
        $this->assertAuthenticatedAs($pat);

        freshBrowser();

        $this->get($url)->assertRedirect(route('home', absolute: false));
        $this->assertGuest();

        $this->post($url)->assertRedirect(route('home', absolute: false));
        $this->assertGuest();

        expect(SignInLinkUse::count())->toBe(1);
    });
});

describe('refusals', function () {
    it('expires: an old link signs nobody in and lands on login with a way to get a fresh one', function () {
        $pat = User::factory()->create();
        $url = SignInLink::requested($pat);

        $this->travel(SignInLink::REQUESTED_MINUTES + 1)->minutes();

        $this->get($url)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', Voice::line('auth.link.expired', for: $pat));

        $this->post($url)->assertRedirect(route('login'));

        $this->assertGuest();
        expect(SignInLinkUse::count())->toBe(0);
    });

    it('lives seven days when mailed unasked', function () {
        $pat = User::factory()->create();
        $url = SignInLink::mailed($pat);

        $this->travelTo(now()->addDays(SignInLink::MAILED_DAYS)->subMinute());
        $this->post($url);
        $this->assertAuthenticatedAs($pat);
    });

    it('refuses a link whose account was edited', function () {
        $pat = User::factory()->create();
        $other = User::factory()->create();
        $url = str_replace('/sign-in/'.$pat->id.'/', '/sign-in/'.$other->id.'/', SignInLink::requested($pat));

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();

        $this->assertGuest();
    });

    it('refuses a link whose destination was edited', function () {
        $pat = User::factory()->create();
        $url = str_replace('to=home', 'to=account', SignInLink::requested($pat));

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();

        $this->assertGuest();
    });

    it('refuses a correctly signed destination that is not on the list, rather than going anywhere else', function () {
        $pat = User::factory()->create();
        $url = URL::temporarySignedRoute('sign-in.link', now()->addHour(), [
            'user' => $pat->id,
            'nonce' => str_repeat('a', 40),
            'to' => 'https://elsewhere.example',
        ]);

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();

        $this->assertGuest();
        expect(SignInLinkUse::count())->toBe(0);
    });

    it('refuses an admin — they sign in through the panel', function () {
        $admin = User::factory()->admin()->create();
        $url = SignInLink::requested($admin);

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();

        $this->assertGuest();
        expect(SignInLinkUse::count())->toBe(0);
    });
});

describe('the standings destination', function () {
    /*
     * GroupStandings (bowl-pickem.md, slice 7) is the one destination that is
     * not the same place for everybody: it opens the final standings of the
     * group the link's OWN account sits in. It carries no value to say which.
     */

    /** A private group with a contest this season, and `$user` seated in it. */
    function standingsGroupFor(User $user): Group
    {
        pickemSeasonWeek();

        $group = Group::factory()->create();
        Contest::factory()->create(['group_id' => $group->id]);
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);

        return $group;
    }

    it('lands on the standings of the account\'s own weekly group', function () {
        $pat = User::factory()->create();
        $group = standingsGroupFor($pat);

        $this->post(SignInLink::mailed($pat, SignInDestination::GroupStandings))
            ->assertRedirect(route('pickem.group', ['group' => $group, 'view' => 'standings'], absolute: false));

        $this->assertAuthenticatedAs($pat);
    });

    it('lands on Home, signed in, when the account has no weekly group — never on somebody else\'s', function () {
        $pat = User::factory()->create();
        standingsGroupFor(User::factory()->create());

        $this->post(SignInLink::mailed($pat, SignInDestination::GroupStandings))
            ->assertRedirect(route('home', absolute: false));

        $this->assertAuthenticatedAs($pat);
    });

    it('reads the group off the link\'s account, not off whoever holds the browser', function () {
        $pat = User::factory()->create();
        $other = User::factory()->create();
        $patsGroup = standingsGroupFor($pat);
        $othersGroup = standingsGroupFor($other);

        $this->actingAs($other)
            ->post(SignInLink::mailed($pat, SignInDestination::GroupStandings))
            ->assertRedirect(route('pickem.group', ['group' => $patsGroup, 'view' => 'standings'], absolute: false));

        $this->assertAuthenticatedAs($pat);
        expect($patsGroup->id)->not->toBe($othersGroup->id);
    });

    it('carries nothing that says which group: there is no value in the link to edit', function () {
        $pat = User::factory()->create();
        $group = standingsGroupFor($pat);

        parse_str((string) parse_url(SignInLink::mailed($pat, SignInDestination::GroupStandings), PHP_URL_QUERY), $query);

        expect(array_keys($query))->toEqualCanonicalizing(['expires', 'signature', 'to'])
            ->and($query['to'])->toBe('group-standings')
            ->and(implode(' ', $query))->not->toContain((string) $group->code);
    });

    it('takes no code: none is minted, and a correctly signed one is refused', function () {
        $pat = User::factory()->create();
        standingsGroupFor($pat);

        expect(fn () => SignInLink::mailed($pat, SignInDestination::GroupStandings, 'ABCD2345'))
            ->toThrow(InvalidArgumentException::class);

        $url = URL::temporarySignedRoute('sign-in.link', now()->addHour(), [
            'user' => $pat->id,
            'nonce' => str_repeat('a', 40),
            'to' => SignInDestination::GroupStandings->value,
            'code' => 'ABCD2345',
        ]);

        $this->get($url)->assertForbidden();
        $this->post($url)->assertForbidden();

        $this->assertGuest();
        expect(SignInLinkUse::count())->toBe(0);
    });

    it('signs nobody in from a forwarded, spent link, and the group\'s own seat check still turns a stranger away', function () {
        config(['cfb.pickem_open' => true]);

        $pat = User::factory()->create();
        $group = standingsGroupFor($pat);
        $standings = route('pickem.group', ['group' => $group, 'view' => 'standings'], absolute: false);
        $url = SignInLink::mailed($pat, SignInDestination::GroupStandings);

        $this->post($url);
        freshBrowser();

        // Somebody else opens the same mail: no session, straight to a door that asks who they are.
        $this->post($url)->assertRedirect($standings);
        $this->assertGuest();
        $this->get($standings)->assertRedirect(route('login'));

        // And a stranger who IS signed in has no seat there.
        $this->actingAs(User::factory()->create())->get($standings)->assertForbidden();
    });
});

describe('the first use confirms the address', function () {
    it('confirms an unconfirmed account and fires Verified once', function () {
        Event::fake([Verified::class]);

        $pat = User::factory()->passwordless()->unverified()->create();
        $url = SignInLink::mailed($pat);

        $this->post($url)->assertSessionHas('verify.moment', true);

        expect($pat->fresh()->hasVerifiedEmail())->toBeTrue();
        Event::assertDispatchedTimes(Verified::class, 1);

        $this->post(SignInLink::mailed($pat));
        Event::assertDispatchedTimes(Verified::class, 1);
    });

    it('ends every other session of the account, and keeps the one that used the link', function () {
        $pat = User::factory()->passwordless()->unverified()->create();
        $rememberBefore = $pat->remember_token;

        // The reader's own browser uses the link...
        freshBrowser();
        $this->post(SignInLink::mailed($pat));
        $this->assertAuthenticatedAs($pat);
        $this->get(route('account'))->assertOk();
        $this->assertAuthenticatedAs($pat);

        // ...and a session somebody else signed in with before that, stamped
        // with the old epoch, is signed out on its next request.
        freshBrowser();
        $this->actingAs($pat->fresh())->get(route('account'))->assertRedirect(route('login'));
        $this->assertGuest();

        // The remember token rolled, so no "keep me logged in" cookie can
        // sign that browser straight back in.
        expect($pat->fresh()->remember_token)->not->toBe($rememberBefore)
            ->and($pat->fresh()->session_epoch)->not->toBeNull();
    });

    it('ends nothing, and keeps the password, when the account was already confirmed', function () {
        $pat = User::factory()->create();

        $this->post(SignInLink::requested($pat));

        expect($pat->fresh()->session_epoch)->toBeNull()
            ->and($pat->fresh()->hasPassword())->toBeTrue();

        freshBrowser();
        $this->actingAs($pat)->get(route('account'))->assertOk();
    });

    it('clears a password nobody proved the inbox for, so whoever registered the address cannot sign back in', function () {
        // Somebody registers the owner's address with a password of their own...
        $pat = User::factory()->unverified()->create(['email' => 'pat@example.com']);

        // ...the real owner gets in by link, which confirms the address...
        $this->post(SignInLink::requested($pat));
        $this->assertAuthenticatedAs($pat);
        expect($pat->fresh()->hasVerifiedEmail())->toBeTrue();

        // ...and the password the registrant chose no longer opens it.
        freshBrowser();

        Livewire::test('auth.login')
            ->set('email', 'pat@example.com')
            ->set('password', 'password')
            ->call('login')
            ->assertHasErrors(['email' => __('auth.failed')]);

        $this->assertGuest();
        expect($pat->fresh()->hasPassword())->toBeFalse();
    });

    it('keeps a later password sign-in signed in after sessions were ended', function () {
        $pat = User::factory()->unverified()->create();

        $this->post(SignInLink::mailed($pat));
        freshBrowser();

        // A password set AFTER the confirmation — by the inbox owner, through
        // a reset — signs in and is stamped with the new epoch.
        $pat->fresh()->forceFill(['password' => 'a-fresh-password'])->save();

        Livewire::test('auth.login')
            ->set('email', $pat->email)
            ->set('password', 'a-fresh-password')
            ->call('login')
            ->assertHasNoErrors();

        expect(session(SignInLink::EPOCH_KEY))->toBe($pat->fresh()->session_epoch);
        $this->get(route('account'))->assertOk();
    });
});

describe('one mail, not two', function () {
    it('sends a passwordless account exactly one mail on sign-up, and its button signs in', function () {
        Notification::fake();

        $pat = User::factory()->passwordless()->unverified()->create();

        event(new Registered($pat));

        Notification::assertSentToTimes($pat, VerifyEmailNotification::class, 1);
        Notification::assertCount(1);

        $url = (new VerifyEmailNotification)->toMail($pat)->actionUrl;

        expect($url)->toContain('/sign-in/'.$pat->id.'/');

        $this->post($url);
        $this->assertAuthenticatedAs($pat);
        expect($pat->fresh()->hasVerifiedEmail())->toBeTrue();
    });

    it('keeps the framework link for an account with a password', function () {
        $pat = User::factory()->unverified()->create();

        expect((new VerifyEmailNotification)->toMail($pat)->actionUrl)->toContain('/verify-email/'.$pat->id.'/');
    });

    it('resends the sign-in link, not the framework one, to a passwordless account', function () {
        Notification::fake();

        $pat = User::factory()->passwordless()->unverified()->create();

        Livewire::actingAs($pat)->test('auth.verify-email')->call('sendVerification');

        Notification::assertSentToTimes($pat, VerifyEmailNotification::class, 1);
        Notification::assertCount(1);
    });

    it('puts a sign-in link in the day-11 warning to a passwordless account', function () {
        Notification::fake();

        $pat = User::factory()->passwordless()->unverified()->create(['created_at' => now()->subDays(12)]);

        $this->artisan('cfb:verification-reminders')->assertSuccessful();

        Notification::assertSentToTimes($pat, VerificationReminderNotification::class, 1);
        Notification::assertCount(1);

        expect((new VerificationReminderNotification)->toMail($pat)->actionUrl)->toContain('/sign-in/'.$pat->id.'/');
    });
});

describe('the login screen\'s send form', function () {
    it('gives the same answer whether or not the address has an account', function () {
        Queue::fake();

        $member = User::factory()->create(['email' => 'member@example.com']);

        $forMember = Livewire::test('auth.login')->set('email', 'member@example.com')->call('sendLink');
        $forStranger = Livewire::test('auth.login')->set('email', 'stranger@example.com')->call('sendLink');

        foreach ([$forMember, $forStranger] as $answer) {
            $answer->assertHasNoErrors()->assertSet('linkSent', true)
                ->assertSee(Voice::line('auth.link.sent', ['minutes' => SignInLink::REQUESTED_MINUTES]));
        }

        $html = fn ($c) => preg_replace('/wire:(id|snapshot|effects)="[^"]*"/', '', $c->html());
        expect($html($forMember))->toBe($html($forStranger));

        // Who is a member is decided off the request, in the job.
        Queue::assertPushed(MailSignInLink::class, 2);
        expect($member->exists)->toBeTrue();
    });

    it('mails the account a link that signs it in', function () {
        Notification::fake();

        $pat = User::factory()->passwordless()->create(['email' => 'pat@example.com']);

        Livewire::test('auth.login')->set('email', 'Pat@Example.com')->call('sendLink');

        Notification::assertSentTo($pat, SignInLinkNotification::class, function (SignInLinkNotification $n) use ($pat) {
            $mail = $n->toMail($pat);

            return str_contains($mail->actionUrl, '/sign-in/'.$pat->id.'/')
                && in_array(Voice::line('mail.link.intro', for: $pat), $mail->introLines, true);
        });

        $url = (new SignInLinkNotification)->toMail($pat)->actionUrl;
        $this->post($url);
        $this->assertAuthenticatedAs($pat);
    });

    it('mails nobody for an unknown address or an admin', function () {
        Notification::fake();

        User::factory()->admin()->create(['email' => 'boss@example.com']);

        Livewire::test('auth.login')->set('email', 'nobody@example.com')->call('sendLink')->assertSet('linkSent', true);
        Livewire::test('auth.login')->set('email', 'boss@example.com')->call('sendLink')->assertSet('linkSent', true);

        Notification::assertNothingSent();
    });

    it('needs only the email, not a password', function () {
        Queue::fake();

        Livewire::test('auth.login')->set('email', 'not-an-email')->call('sendLink')->assertHasErrors('email');
        Livewire::test('auth.login')->set('email', 'pat@example.com')->call('sendLink')->assertHasNoErrors(['password']);
    });

    it('works with every flag off, out of season — a passwordless account is never locked out', function () {
        Notification::fake();
        config(['cfb.pickem_open' => false]);
        $this->travelTo(now()->setDate(2027, 3, 15));

        $pat = User::factory()->passwordless()->create(['email' => 'pat@example.com']);

        $this->get(route('login'))->assertOk()->assertSee('data-sign-in-link-form', false);

        Livewire::test('auth.login')->set('email', 'pat@example.com')->call('sendLink')->assertSet('linkSent', true);

        Notification::assertSentTo($pat, SignInLinkNotification::class);
    });
});

describe('abuse limits', function () {
    it('holds the per-address limit, member or not', function (bool $member) {
        Queue::fake();

        if ($member) {
            User::factory()->create(['email' => 'pat@example.com']);
        }

        for ($i = 0; $i < SendSignInLink::PER_ADDRESS; $i++) {
            Livewire::test('auth.login')->set('email', 'pat@example.com')->call('sendLink')->assertHasNoErrors();
        }

        Livewire::test('auth.login')->set('email', 'PAT@example.com')->call('sendLink')
            ->assertHasErrors('email')->assertSet('linkSent', false);

        Queue::assertPushed(MailSignInLink::class, SendSignInLink::PER_ADDRESS);

        $this->travel(SendSignInLink::ADDRESS_WINDOW_SECONDS + 1)->seconds();

        Livewire::test('auth.login')->set('email', 'pat@example.com')->call('sendLink')->assertHasNoErrors();
    })->with(['a member' => true, 'a stranger' => false]);

    it('holds the per-IP limit across addresses', function () {
        Queue::fake();

        for ($i = 0; $i < SendSignInLink::PER_IP; $i++) {
            Livewire::test('auth.login')->set('email', "person{$i}@example.com")->call('sendLink')->assertHasNoErrors();
        }

        Livewire::test('auth.login')->set('email', 'one-more@example.com')->call('sendLink')->assertHasErrors('email');

        Queue::assertPushed(MailSignInLink::class, SendSignInLink::PER_IP);
    });

    it('counts each link sent against the daily mail budget, and is never held by it', function () {
        Notification::fake();
        config(['cfb.mail_daily_budget' => 2]);

        $pat = User::factory()->create(['email' => 'pat@example.com']);

        foreach (range(1, 3) as $i) {
            (new MailSignInLink('pat@example.com', SignInDestination::Home))->handle();
        }

        expect(RateLimiter::attempts(ThrottleMail::KEY))->toBe(3);
        Notification::assertSentToTimes($pat, SignInLinkNotification::class, 3);

        // A stranger's address costs the budget nothing — nothing was sent.
        (new MailSignInLink('stranger@example.com', SignInDestination::Home))->handle();
        expect(RateLimiter::attempts(ThrottleMail::KEY))->toBe(3);
    });
});

describe('housekeeping', function () {
    it('prunes a spent link only once it is past its own expiry', function () {
        $pat = User::factory()->create();

        SignInLink::claim(str_repeat('a', 40), $pat, now()->subDays(2));
        SignInLink::claim(str_repeat('b', 40), $pat, now()->addDays(6));

        $this->artisan('model:prune', ['--model' => [SignInLinkUse::class]])->assertSuccessful();

        expect(SignInLinkUse::pluck('nonce')->all())->toBe([str_repeat('b', 40)]);
    });

    it('never signs out a session of an account no link has confirmed', function () {
        $pat = User::factory()->create();

        $this->actingAs($pat)->get(route('account'))->assertOk();
        $this->get(route('account'))->assertOk();
        $this->assertAuthenticatedAs($pat);
    });
});
