<?php

use App\Enums\ContentRating;
use App\Jobs\Middleware\ThrottleMail;
use App\Jobs\SendMemberMessage;
use App\Models\FeedRun;
use App\Models\MemberMessage;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\User;
use App\Notifications\BowlConfirmNudge;
use App\Notifications\BowlReminder;
use App\Support\Bowl;
use App\Support\MemberMessages;
use App\Support\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;

/*
 * THE GAME-DAY REMINDER (pickem:bowl-remind) and THE CONFIRMATION NUDGE
 * (pickem:bowl-nudge), bowl-pickem.md slice 8.
 *
 * The invariants: a reminder goes to members who owe a pick THAT day, the
 * ones who never picked above all; once per person per game day, whichever
 * evening or morning it was sent; an unconfirmed address is mailed the nudge
 * and never a reminder; and nothing is mailed about a game that has locked.
 *
 * Real sends through the array mailer, like MemberMessagesTest. The clock
 * reads Friday Dec 18, 8:00am ET unless a test moves it.
 */

/**
 * Friday: three bowls at 11:00am, 2:30pm and 8:00pm ET. Saturday: one at noon.
 */
function remindSlate(): Slate
{
    $slate = bowlSlate([6, 6, 4, 6]);
    $kickoffs = ['2026-12-18 16:00:00', '2026-12-18 19:30:00', '2026-12-19 01:00:00', '2026-12-19 17:00:00'];

    foreach (remindGames($slate) as $i => $slateGame) {
        $slateGame->game->update(['kickoff_at' => $kickoffs[$i]]);
    }

    config(['cfb.bowl_open' => true]);
    test()->travelTo('2026-12-18 13:00:00');

    return $slate;
}

/** @return list<SlateGame> in slate order */
function remindGames(Slate $slate): array
{
    return $slate->games()->with('game')->orderBy('position')->get()->all();
}

function remindPick(User $user, SlateGame $slateGame): Pick
{
    SlateEntry::query()->firstOrCreate(['slate_id' => $slateGame->slate_id, 'user_id' => $user->id]);

    return Pick::factory()->create([
        'slate_game_id' => $slateGame->id, 'user_id' => $user->id, 'picked_team_id' => $slateGame->game->home_team_id,
    ]);
}

/** Unconfirmed, with no password: what the bowl door makes. */
function remindUnconfirmed(string $joined, array $attributes = []): User
{
    return bowlScreenPlayer(['email_verified_at' => null, 'password' => null, ...$attributes], $joined);
}

beforeEach(fn () => RateLimiter::clear(ThrottleMail::KEY));

describe('pickem:bowl-remind', function () {
    it('reaches a member who has never picked, and counts only what is left to pick that day', function () {
        [$boca, $gasparilla] = remindGames(remindSlate());
        $never = bowlScreenPlayer();
        $some = bowlScreenPlayer();
        remindPick($some, $boca);
        remindPick($some, $gasparilla);

        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        // Saturday's game is nobody's business on Friday.
        expect(memberMailTo($never)->getSubject())->toStartWith('Your Friday picks are due')
            ->and(memberMailTo($never)->getTextBody())->toContain('You have 3 games left to pick for Friday.')->toContain('the first is at 11:00am ET')
            ->and(memberMailTo($some)->getTextBody())->toContain('You have 1 game left to pick for Friday.')->toContain('the first is at 8:00pm ET')
            ->and(SlateEntry::query()->where('user_id', $never->id)->exists())->toBeFalse();

        $row = $never->notifications()->sole();

        expect($row->type)->toBe(BowlReminder::class)
            ->and($row->data['url'])->toBe(route('bowl'));

        // Read whenever, so the row says the date and never the weekday alone.
        $this->actingAs($never)->get(route('notifications'))->assertOk()->assertSee('Fri, Dec 18: 3 games left to pick.');
    });

    it('says nothing to a member with every game of the day picked, or to somebody not in it', function () {
        $games = remindGames(remindSlate());
        $done = bowlScreenPlayer();
        collect($games)->take(3)->each(fn (SlateGame $slateGame) => remindPick($done, $slateGame));
        $stranger = User::factory()->create();

        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMails())->toBeEmpty()
            ->and($done->notifications()->count())->toBe(0)
            ->and($stranger->notifications()->count())->toBe(0);
    });

    it('never counts a game that has locked or is waiting on a team', function () {
        [$boca, $gasparilla, $playoff] = remindGames(remindSlate());
        $pat = bowlScreenPlayer();
        $playoff->game->update(['home_team_id' => null]);
        test()->travelTo('2026-12-18 16:00:00');

        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMailTo($pat)->getTextBody())->toContain('You have 1 game left')->toContain('the first is at 2:30pm ET');
    });

    it('sends nothing on a second run the same day, and a fresh one the next game day', function () {
        remindSlate();
        $pat = bowlScreenPlayer();

        $this->artisan('pickem:bowl-remind')->assertSuccessful();
        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMails())->toHaveCount(1)
            ->and($pat->notifications()->count())->toBe(1);

        test()->travelTo('2026-12-19 13:00:00');
        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMails())->toHaveCount(2)
            ->and(memberMails()->last()->getSubject())->toStartWith('Your Saturday picks are due');
    });

    it('can go out the evening before, and the morning run then finds only who joined since', function () {
        remindSlate();
        $pat = bowlScreenPlayer();
        test()->travelTo('2026-12-17 23:00:00');

        $this->artisan('pickem:bowl-remind', ['--day' => '2026-12-18'])->assertSuccessful();

        expect(memberMailTo($pat)->getSubject())->toStartWith('Your Friday picks are due')
            ->and(MemberMessage::query()->sole()->message)->toBe('bowl-remind:2026-12-18');

        $late = bowlScreenPlayer();
        test()->travelTo('2026-12-18 13:00:00');
        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMails())->toHaveCount(2)
            ->and(memberMailTo($late))->not->toBeNull()
            ->and($pat->notifications()->count())->toBe(1);
    });

    it('never mails a reminder to an unconfirmed address, and tells a lapsed entry nothing at all', function () {
        remindSlate();
        $inside = remindUnconfirmed('2026-12-16 12:00:00');
        $lapsed = remindUnconfirmed('2026-12-10 12:00:00');
        $unsubscribed = bowlScreenPlayer(['pickem_notify_opt_in' => false]);

        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        // Inside the window the entry counts, so the app itself may say it.
        expect(memberMails())->toBeEmpty()
            ->and($inside->notifications()->count())->toBe(1)
            ->and($unsubscribed->notifications()->count())->toBe(1)
            ->and($lapsed->notifications()->count())->toBe(0);
    });

    it('prints the plan on --dry and sends nothing', function () {
        remindSlate();
        $pat = bowlScreenPlayer();

        [$code, $output] = memberCommand('pickem:bowl-remind', ['--dry' => true, '--day' => '2026-12-18']);

        expect($code)->toBe(0)
            ->and($output)->toContain('Fri, Dec 18: 3 game(s) open, first kickoff 11:00am ET.')
            ->toContain($pat->email)->toContain('Owes')
            ->toContain('1 in the audience, 0 already sent, 1 to send: 1 inbox, 1 mail, 0 push.')
            ->toContain('Dry run. Nothing sent')
            ->and(memberMails())->toBeEmpty()
            ->and(MemberMessage::count())->toBe(0);
    });

    it('sends to one person with --user, who the full run then leaves alone', function () {
        remindSlate();
        $pat = bowlScreenPlayer();
        $other = bowlScreenPlayer();

        $this->artisan('pickem:bowl-remind', ['--user' => $pat->email])->assertSuccessful();

        expect(memberMails())->toHaveCount(1)->and(memberMailTo($pat))->not->toBeNull();

        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        expect(memberMails())->toHaveCount(2)->and(memberMailTo($other))->not->toBeNull();
    });

    it('says why --user was sent nothing', function () {
        $games = remindGames(remindSlate());
        $done = bowlScreenPlayer();
        collect($games)->take(3)->each(fn (SlateGame $slateGame) => remindPick($done, $slateGame));

        foreach ([
            [$done, 'every game that day is already picked'],
            [remindUnconfirmed('2026-12-10 12:00:00'), 'the window has closed'],
            [User::factory()->create(), 'not in Bowl Pick\'em'],
        ] as [$user, $why]) {
            [$code, $output] = memberCommand('pickem:bowl-remind', ['--user' => (string) $user->id]);

            expect($code)->toBe(1)->and($output)->toContain($why);
        }

        expect(memberMails())->toBeEmpty();
    });

    it('refuses a day that is not one, that has no games, or that is too far off to mail everybody about', function (string $day, string $why) {
        remindSlate();
        bowlScreenPlayer();
        test()->travelTo('2026-12-17 13:00:00');

        [$code, $output] = memberCommand('pickem:bowl-remind', ['--day' => $day]);

        expect($code)->toBe(1)->and($output)->toContain($why)
            ->and(memberMails())->toBeEmpty()
            ->and(MemberMessage::count())->toBe(0);
    })->with([
        'a typo' => ['2026-13-18', 'YYYY-MM-DD'],
        'a word' => ['friday', 'YYYY-MM-DD'],
        'today, with no games' => ['2026-12-17', 'No slate game is still to be picked'],
        'two days off' => ['2026-12-19', 'more than a day away'],
    ]);

    it('records an ordinary zero on a day with no games, and sends nothing while the bowl is closed', function () {
        remindSlate();
        bowlScreenPlayer();

        test()->travelTo('2026-12-17 13:00:00');
        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        config(['cfb.bowl_open' => false]);
        test()->travelTo('2026-12-18 13:00:00');
        $this->artisan('pickem:bowl-remind')->assertSuccessful();

        $runs = FeedRun::query()->where('command', 'bowl-remind')->get();

        expect(memberMails())->toBeEmpty()
            ->and($runs)->toHaveCount(2)
            ->and($runs->every(fn (FeedRun $run): bool => $run->status === FeedRun::COMPLETE && $run->records === 0))->toBeTrue();
    });

    it('drops a reminder the mail budget held until the games had locked, and gives the claim back', function () {
        remindSlate();
        $pat = bowlScreenPlayer();
        $key = MemberMessages::reminderKey('2026-12-18');
        MemberMessages::claim($pat->id, $key);

        test()->travelTo('2026-12-19 13:00:00');
        (new SendMemberMessage($pat->id, $key, true))->handle();

        expect(memberMails())->toBeEmpty()
            ->and($pat->notifications()->count())->toBe(0)
            ->and(MemberMessages::claimed($pat->id, $key))->toBeFalse();
    });

    it('signs the reader in from the mail, and never from the inbox row', function () {
        remindSlate();
        $pat = bowlScreenPlayer();
        $note = fn (): BowlReminder => new BowlReminder(true, '2026-12-18', collect(remindGames(Slate::query()->whereNull('saturday')->sole()))->take(3));

        $button = memberBlocks($note(), $pat)->where('type', 'button')->sole();

        expect(json_encode($note()->toArray($pat)))->not->toContain('sign-in')
            ->and($button['url'])->toContain('/sign-in/'.$pat->id.'/');

        $this->post($button['url'])->assertRedirect(route('bowl', absolute: false));
        $this->assertAuthenticatedAs($pat);
    });
});

describe('the mail stops after three reminders in a row with no new pick', function () {
    /** Five game days, Dec 18 to 22, two bowls each, and the clock at 8:00am on the first. */
    $days = function (): array {
        $slate = bowlSlate(array_fill(0, 10, 6));
        $games = remindGames($slate);

        foreach ($games as $i => $slateGame) {
            $slateGame->game->update(['kickoff_at' => CarbonImmutable::parse('2026-12-18 17:00:00')->addDays(intdiv($i, 2))]);
        }

        config(['cfb.bowl_open' => true]);

        return $games;
    };

    $morning = function (int $day): void {
        test()->travelTo("2026-12-{$day} 13:00:00");
        test()->artisan('pickem:bowl-remind')->assertSuccessful();
    };

    it('keeps the inbox going, says so on --dry, and starts mailing again after one new pick', function () use ($days, $morning) {
        $games = $days();
        $pat = bowlScreenPlayer(['email_verified_at' => '2026-12-13 12:00:00']);

        foreach ([18, 19, 20, 21] as $day) {
            $morning($day);
        }

        expect(memberMails())->toHaveCount(3)
            ->and($pat->notifications()->count())->toBe(4);

        test()->travelTo('2026-12-22 13:00:00');

        expect(memberCommand('pickem:bowl-remind', ['--dry' => true])[1])
            ->toContain('3 reminders in a row and no new pick')
            ->toContain('1 to send: 1 inbox, 0 mail, 0 push.');

        // One of the day's two, so there is still something to remind about.
        remindPick($pat, $games[8]);
        $morning(22);

        expect(memberMails())->toHaveCount(4)
            ->and($pat->notifications()->count())->toBe(5);
    });

    it('starts the count over at a pick, and a graded pick is not a new one', function () use ($days, $morning) {
        $games = $days();
        $picks = bowlScreenPlayer(['email_verified_at' => '2026-12-13 12:00:00']);
        $graded = bowlScreenPlayer(['email_verified_at' => '2026-12-13 12:00:00']);
        test()->travelTo('2026-12-17 13:00:00');
        $old = remindPick($graded, $games[0]);

        $morning(18);
        $morning(19);
        test()->travelTo('2026-12-19 14:00:00');
        remindPick($picks, $games[2]);
        $morning(20);
        $old->forceFill(['result' => Pick::WIN, 'points' => 2, 'updated_at' => now()])->save();
        $morning(21);

        $to = fn (User $user): int => memberMails()->filter(fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $user->email)->count();

        expect($to($picks))->toBe(4)
            ->and($to($graded))->toBe(3);
    });

    it('never counts a reminder from before the address was confirmed, because none of those was a mail', function () use ($days, $morning) {
        $days();
        $pat = remindUnconfirmed('2026-12-17 12:00:00');

        foreach ([18, 19, 20] as $day) {
            $morning($day);
        }

        expect(memberMails())->toBeEmpty();

        $pat->markEmailAsVerified();
        $morning(21);

        expect(memberMailTo($pat))->not->toBeNull();
    });
});

describe('pickem:bowl-nudge', function () {
    it('mails an unconfirmed player once, the day before their window closes', function () {
        remindSlate();
        // Closes Sat Dec 19, 3:14pm ET.
        $tomorrow = remindUnconfirmed('2026-12-12 20:14:00');
        $later = remindUnconfirmed('2026-12-13 20:14:00');
        $lapsed = remindUnconfirmed('2026-12-10 12:00:00');
        $confirmed = bowlScreenPlayer(joined: '2026-12-12 20:14:00');

        $this->artisan('pickem:bowl-nudge')->assertSuccessful();

        // ONE mail: a mail-only message must not fall back to via() and go twice.
        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($tomorrow)->getSubject())->toStartWith('Confirm your email to keep your picks')
            ->and(memberMailTo($tomorrow)->getTextBody())->toContain('Sat, Dec 19 at 3:14pm ET')
            ->and($tomorrow->notifications()->count() + $later->notifications()->count() + $lapsed->notifications()->count() + $confirmed->notifications()->count())->toBe(0);

        test()->travelTo('2026-12-19 13:00:00');
        $this->artisan('pickem:bowl-nudge')->assertSuccessful();

        // The next morning is the later one's turn, and only theirs.
        expect(memberMails())->toHaveCount(2)
            ->and(memberMails()->filter(fn (Email $mail): bool => $mail->getTo()[0]->getAddress() === $tomorrow->email))->toHaveCount(1)
            ->and(memberMailTo($later))->not->toBeNull();
    });

    it('goes out on a day with no games', function () {
        remindSlate();
        test()->travelTo('2026-12-17 13:00:00');
        $pat = remindUnconfirmed('2026-12-11 20:00:00');

        $this->artisan('pickem:bowl-remind')->assertSuccessful();
        $this->artisan('pickem:bowl-nudge')->assertSuccessful();

        expect(memberMails())->toHaveCount(1)->and(memberMailTo($pat))->not->toBeNull();
    });

    it('confirms the address and signs the reader in from its one button', function () {
        remindSlate();
        $pat = remindUnconfirmed('2026-12-12 20:14:00');

        $button = memberBlocks(new BowlConfirmNudge(true), $pat)->where('type', 'button')->sole();
        $this->post($button['url'])->assertRedirect(route('bowl', absolute: false));

        $this->assertAuthenticatedAs($pat);
        expect($pat->fresh()->hasVerifiedEmail())->toBeTrue();
    });

    it('never sends the link that clears a password to somebody who has one', function () {
        remindSlate();
        $pat = remindUnconfirmed('2026-12-12 20:14:00', ['password' => 'correct-horse-battery']);

        $button = memberBlocks(new BowlConfirmNudge(true), $pat)->where('type', 'button')->sole();

        expect($button['url'])->not->toContain('/sign-in/');

        // Still good at the end of the window, not for the usual hour.
        test()->travelTo('2026-12-19 19:00:00');
        $this->actingAs($pat)->get($button['url'])->assertRedirect();

        expect($pat->fresh()->hasVerifiedEmail())->toBeTrue()
            ->and($pat->fresh()->hasPassword())->toBeTrue();
    });

    it('honors an unsubscribe, sends nothing on --dry or while closed, and drops a job that came too late', function () {
        remindSlate();
        remindUnconfirmed('2026-12-12 20:14:00', ['pickem_notify_opt_in' => false]);
        $pat = remindUnconfirmed('2026-12-12 20:14:00');

        [, $output] = memberCommand('pickem:bowl-nudge', ['--dry' => true]);

        expect($output)->toContain('1 to send: 0 inbox, 1 mail, 0 push.')->toContain('Sat, Dec 19 at 3:14pm ET')->toContain($pat->email);

        config(['cfb.bowl_open' => false]);
        $this->artisan('pickem:bowl-nudge')->assertSuccessful();
        config(['cfb.bowl_open' => true]);

        $key = MemberMessages::key(MemberMessages::BOWL_NUDGE);
        MemberMessages::claim($pat->id, $key);
        $pat->markEmailAsVerified();
        (new SendMemberMessage($pat->id, $key, true))->handle();

        expect(memberMails())->toBeEmpty()->and(MemberMessage::count())->toBe(0);
    });

    it('never widens with --user, and says why', function () {
        remindSlate();
        $pat = remindUnconfirmed('2026-12-16 12:00:00');

        [$code, $output] = memberCommand('pickem:bowl-nudge', ['--user' => $pat->email]);

        expect($code)->toBe(1)->and($output)->toContain('their window does not close by tomorrow')
            ->and(memberMails())->toBeEmpty();
    });
});

it('names the day, the count and the first lock in every register, and no prize', function (ContentRating $rating) {
    $slate = remindSlate();
    $pat = bowlScreenPlayer(['content_rating' => $rating]);
    $note = new BowlReminder(true, '2026-12-18', collect(remindGames($slate))->take(3));

    $mail = memberBlocks($note, $pat)->pluck('text')->filter()->implode(' ');
    $inbox = Voice::line('notify.bowl_reminder.inbox', $note->toArray($pat)['replace'], $pat);

    expect($mail)->toContain('3 games')->toContain('Friday')->toContain('11:00am ET')
        ->and($inbox)->toContain('3 games')->toContain('Fri, Dec 18')->toContain('11:00am ET')
        ->and($mail.$inbox)->not->toContain(Bowl::PRIZE)->not->toMatch('/(?<!\w):[a-z_]+/');
})->with(ContentRating::cases());

it('runs both every morning at 8:00am Eastern', function (string $command) {
    $entry = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains($event->command ?? '', $command));

    expect($entry->expression)->toBe('0 8 * * *')
        ->and((string) $entry->timezone)->toBe('America/New_York');
})->with(['pickem:bowl-remind', 'pickem:bowl-nudge']);
