<?php

use App\Actions\EnterBowlDoor;
use App\Enums\ContentRating;
use App\Models\GroupMember;
use App\Models\User;
use App\Notifications\VerificationReminderNotification;
use App\Notifications\VerifyEmailNotification;
use App\Support\Bowl;
use App\Support\Voice;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * THE CONFIRMATION COPY STOPS SELLING A TALLBOY (bowl-pickem.md slice 10,
 * part 1).
 *
 * A person who came in through the bowl door used to be mailed "Confirming
 * pays out your first Tallboy and XP — and unlocks Pick'em when it opens."
 * They were in already, Tallboys and XP are no part of Bowl Pick'em, and the
 * weekly game is dark. The one true thing was missing: confirm within seven
 * days or the picks come off the standings.
 *
 * Two readers, on every confirmation surface:
 *
 *  - seated in the bowl house: the STANDINGS line. Bowl::confirmationLine()
 *    hands the mail, the day-11 warning and the nudge on Home and Account the
 *    bowl screen's own band (the deadline inside the window, no date past it
 *    or when it cannot be read); the landing and Home's celebration say the
 *    confirmed half.
 *  - everybody else: a plain line. Confirming keeps the account, and picks
 *    need it.
 *
 * The grant itself is untouched: GrantVerificationReward still pays on the
 * tap. Nothing here advertises it.
 *
 * Mail is built COLD, with no actingAs: Voice::line falls back to
 * auth()->user(), and a signed-in recipient would let a missing `for:` pass.
 */

/** Seat joined Sun Dec 13, 7:00am ET: the window closes seven days on, to the minute. */
const CONFIRMATION_COPY_JOINED = '2026-12-13 12:00:00';

const CONFIRMATION_COPY_DEADLINE = 'Sun, Dec 20 at 7:00am ET';

/**
 * Somebody who came in through the bowl door: no password, no handle,
 * unconfirmed, seated in the house at `$joined` (null: a seat with no join
 * time, whose deadline cannot be read).
 */
function bowlDoorReader(ContentRating $rating = ContentRating::Pg13, ?string $joined = CONFIRMATION_COPY_JOINED): User
{
    bowlPostseason();
    [$house] = bowlHouse();

    $reader = User::factory()->unverified()->passwordless()->handleless()->create([
        'first_name' => 'Pat',
        'last_name' => 'Summitt',
        'content_rating' => $rating,
    ]);

    GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $reader->id])
        ->forceFill(['created_at' => $joined])
        ->save();

    expect(Bowl::seatOf($reader))->not->toBeNull();

    return $reader;
}

/** Everything a rendered mail says, as its reader sees it and as a plain-text client does. */
function confirmationMailText(object $mail): string
{
    return strip_tags((string) $mail->render()).' '.implode(' ', [...$mail->introLines, ...$mail->outroLines]);
}

/** The reward the copy no longer advertises, and the dark game it no longer promises. */
function expectNoRewardIn(string $text, string $where): void
{
    expect(preg_match('/tallboy/i', $text))->toBe(0, "{$where} names a Tallboy.")
        ->and(preg_match('/\bXP\b/i', $text))->toBe(0, "{$where} names XP.")
        ->and(str_contains($text, 'when it opens'))->toBeFalse("{$where} promises a door that is dark.");
}

/**
 * Every Voice key a confirmation surface can print. One list, read by the
 * register test and by the source sweep that keeps it complete.
 *
 * @return list<string>
 */
function confirmationCopyKeys(): array
{
    return [
        // The keys slice 10 named.
        'mail.verify.intro',
        'mail.verify.reward',
        'verify.callout.body',
        'verify.landing.reward',
        'verify.landing.body',
        'verify.celebration.body',
        'mail.reminder.outro',
        // The bowl-house reader's lines.
        'mail.verify.bowl',
        'verify.landing.bowl',
        'verify.celebration.bowl',
        'bowl.confirm.window',
        'bowl.confirm.lapsed',
        // Everything else those surfaces print through Voice.
        'verify.landing.title',
        'verify.landing.body_app',
        'verify.picks.body',
        'mail.reminder.subject',
        'mail.reminder.intro',
    ];
}

/** A weekday-and-date, the shape Bowl::deadlineLabel() prints. */
const CONFIRMATION_COPY_DATED = '/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun), [A-Z][a-z]{2} \d/';

dataset('registers', [
    'Mild' => [ContentRating::Pg],
    'Medium' => [ContentRating::Pg13],
    'Spicy' => [ContentRating::R],
]);

describe('the confirmation mail for a bowl-house reader', function () {
    it('says they are in already and names the deadline, never a Tallboy', function (ContentRating $rating) {
        $this->travelTo('2026-12-14 12:00:00');

        $reader = bowlDoorReader($rating);
        $mail = (new VerifyEmailNotification)->toMail($reader);

        expect($mail->introLines)->toBe([
            Voice::line('mail.verify.bowl', for: $reader),
            Voice::line('bowl.confirm.window', ['deadline' => CONFIRMATION_COPY_DEADLINE], $reader),
        ])
            ->and($mail->introLines[0])->toContain("already in Bowl Pick'em")
            ->and($mail->introLines[1])->toContain(CONFIRMATION_COPY_DEADLINE)
            // The general pair is gone whole, not added to.
            ->and($mail->introLines)->not->toContain(Voice::line('mail.verify.intro', for: $reader))
            ->and($mail->introLines)->not->toContain(Voice::line('mail.verify.reward', for: $reader));

        $text = confirmationMailText($mail);

        expect($text)->toContain(CONFIRMATION_COPY_DEADLINE);
        expectNoRewardIn($text, "The {$rating->value} bowl mail");
    })->with('registers');

    it('reads the deadline off the seat, in the league\'s timezone', function () {
        // 02:30 UTC on the 14th is 9:30pm ET on the 13th: the day a UTC
        // reading would get wrong.
        $this->travelTo('2026-12-14 12:00:00');

        $reader = bowlDoorReader(joined: '2026-12-14 02:30:00');

        expect((new VerifyEmailNotification)->toMail($reader)->introLines[1])
            ->toContain('Sun, Dec 20 at 9:30pm ET');
    });

    it('names no date once the window has closed, or when no deadline can be read', function (?string $joined) {
        $this->travelTo('2026-12-30 12:00:00');

        $reader = bowlDoorReader(joined: $joined);
        $mail = (new VerifyEmailNotification)->toMail($reader);

        expect($mail->introLines)->toBe([
            Voice::line('mail.verify.bowl', for: $reader),
            Voice::line('bowl.confirm.lapsed', for: $reader),
        ])
            ->and(preg_match(CONFIRMATION_COPY_DATED, implode(' ', $mail->introLines)))->toBe(0)
            ->and(implode(' ', $mail->introLines))->not->toContain(':deadline');

        expectNoRewardIn(confirmationMailText($mail), 'The lapsed bowl mail');
    })->with([
        'past the window' => [CONFIRMATION_COPY_JOINED],
        'a seat with no join time' => [null],
    ]);

    it('goes out from the bowl door itself already saying it, seven days from the tap', function () {
        Notification::fake();

        bowlSlate([6]);
        $this->travelTo('2026-12-14 15:00:00');
        config(['cfb.bowl_open' => true]);

        $entered = app(EnterBowlDoor::class)->handle('Pat', 'Summitt', 'newcomer@example.com', '127.0.0.1');

        expect($entered['outcome'])->toBe(EnterBowlDoor::SEATED);

        $newcomer = $entered['user'];

        // Seated BEFORE Registered: the mail the door triggers finds the seat.
        Notification::assertSentTo($newcomer, VerifyEmailNotification::class, function (VerifyEmailNotification $sent) use ($newcomer) {
            return $sent->toMail($newcomer)->introLines === [
                Voice::line('mail.verify.bowl', for: $newcomer),
                Voice::line('bowl.confirm.window', ['deadline' => 'Mon, Dec 21 at 10:00am ET'], $newcomer),
            ];
        });
    });
});

describe('the confirmation mail for everybody else', function () {
    it('keeps the intro and says what confirming does, with a bowl house standing', function (ContentRating $rating) {
        bowlPostseason();
        bowlHouse();

        // A weekly seat is not a bowl seat.
        $reader = User::factory()->unverified()->create(['content_rating' => $rating]);
        GroupMember::factory()->create(['user_id' => $reader->id]);

        expect(Bowl::seatOf($reader))->toBeNull();

        $mail = (new VerifyEmailNotification)->toMail($reader);

        expect($mail->introLines)->toBe([
            Voice::line('mail.verify.intro', for: $reader),
            Voice::line('mail.verify.reward', for: $reader),
        ])
            ->and($mail->introLines[1])->toContain('keeps your account')
            ->and($mail->introLines[1])->toContain('picks')
            ->and(implode(' ', $mail->introLines))->not->toContain('standings');

        expectNoRewardIn(confirmationMailText($mail), "The {$rating->value} general mail");
    })->with('registers');
});

describe('the day-11 warning', function () {
    it('tells a bowl-house reader what the tap does for their picks', function (ContentRating $rating) {
        // Eleven days after the door: the window closed four days ago.
        $this->travelTo('2026-12-24 12:00:00');

        $reader = bowlDoorReader($rating);
        $mail = (new VerificationReminderNotification)->toMail($reader);

        expect($mail->introLines)->toBe([
            Voice::line('mail.reminder.intro', ['days' => User::VERIFICATION_REMINDER_LEAD_DAYS], $reader),
            Voice::line('bowl.confirm.lapsed', for: $reader),
        ]);

        expectNoRewardIn(confirmationMailText($mail), "The {$rating->value} bowl warning");
    })->with('registers');

    it('still names the deadline for a bowl-house reader whose window is open', function () {
        // An older account that took its bowl seat late: warned about the
        // account while the seat's own seven days are still running.
        $this->travelTo('2026-12-18 12:00:00');

        $reader = bowlDoorReader();

        expect((new VerificationReminderNotification)->toMail($reader)->introLines[1])
            ->toBe(Voice::line('bowl.confirm.window', ['deadline' => CONFIRMATION_COPY_DEADLINE], $reader));
    });

    it('tells everybody else it keeps the account, and nothing about a Tallboy', function (ContentRating $rating) {
        bowlPostseason();
        bowlHouse();

        $reader = User::factory()->unverified()->create(['content_rating' => $rating]);
        $mail = (new VerificationReminderNotification)->toMail($reader);

        expect($mail->introLines[1])
            ->toBe(Voice::line('mail.reminder.outro', ['days' => User::VERIFICATION_REMINDER_LEAD_DAYS], $reader))
            ->toContain('keeps it');

        expectNoRewardIn(confirmationMailText($mail), "The {$rating->value} general warning");
    })->with('registers');
});

describe('the nudge on Home and Account', function () {
    it('says the standings line, deadline and all, to a bowl-house reader', function (string $route) {
        $this->travelTo('2026-12-14 12:00:00');

        $reader = bowlDoorReader();

        $html = $this->actingAs($reader)->get(route($route))->assertOk()->getContent();
        $row = substr($html, strpos($html, 'data-verify-callout'), 2500);

        expect($row)
            ->toContain(e(Voice::line('bowl.confirm.window', ['deadline' => CONFIRMATION_COPY_DEADLINE], $reader)))
            ->not->toContain(e(Voice::line('verify.callout.body', for: $reader)))
            // Still the nudge it was: its poll, and the way to resend.
            ->toContain('Resend');

        expectNoRewardIn(strip_tags($row), "The nudge on {$route}");
    })->with(['home', 'account']);

    it('says the lapsed line, with no date, once the window has closed', function () {
        $this->travelTo('2026-12-30 12:00:00');

        $reader = bowlDoorReader();

        Livewire::actingAs($reader)->test('verify-callout')
            ->assertSet('bodyKey', 'bowl.confirm.lapsed')
            ->assertSet('bodyReplace', [])
            ->assertSee(Voice::line('bowl.confirm.lapsed', for: $reader))
            ->assertDontSee(Voice::line('verify.callout.body', for: $reader));
    });

    it('holds the line it mounted with across the poll', function () {
        $this->travelTo('2026-12-14 12:00:00');

        $reader = bowlDoorReader();
        $line = Voice::line('bowl.confirm.window', ['deadline' => CONFIRMATION_COPY_DEADLINE], $reader);

        Livewire::actingAs($reader)->test('verify-callout')
            ->assertSet('bodyKey', 'bowl.confirm.window')
            ->assertSet('bodyReplace', ['deadline' => CONFIRMATION_COPY_DEADLINE])
            ->assertSee($line)
            ->call('check')
            ->assertNotDispatched('email-verified')
            ->assertSee($line);
    });

    it('gives a reader with no bowl seat the plain line', function (ContentRating $rating) {
        bowlPostseason();
        bowlHouse();

        $reader = User::factory()->unverified()->create(['content_rating' => $rating]);
        $line = Voice::line('verify.callout.body', for: $reader);

        Livewire::actingAs($reader)->test('verify-callout')
            ->assertSet('bodyKey', 'verify.callout.body')
            ->assertSet('bodyReplace', [])
            ->assertSee($line);

        expect($line)->toContain('Confirm your email');
        expectNoRewardIn($line, "The {$rating->value} nudge");
    })->with('registers');

    it('leaves a host that names its own line exactly as it asked', function () {
        $this->travelTo('2026-12-14 12:00:00');

        // The picks gate keeps explaining the gate, even to a bowl player.
        Livewire::actingAs(bowlDoorReader())
            ->test('verify-callout', ['bodyKey' => 'verify.picks.body', 'dismissable' => false])
            ->assertSet('bodyKey', 'verify.picks.body')
            ->assertSet('bodyReplace', []);
    });
});

describe('the page a mail click opens', function () {
    it('tells a bowl-house reader their picks stay on the standings', function () {
        bowlPostseason();
        [$house] = bowlHouse();

        $player = User::factory()->installed()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $player->id]);

        $html = $this->actingAs($player)->get(route('verification.done'))->assertOk()->getContent();

        expect($html)
            ->toContain(e(Voice::line('verify.landing.bowl', for: $player)))
            ->not->toContain(e(Voice::line('verify.landing.reward', for: $player)));

        expectNoRewardIn(strip_tags($html), 'The bowl landing');
    });

    it('tells everybody else the account is kept', function () {
        bowlPostseason();
        bowlHouse();

        $member = User::factory()->installed()->create();

        $html = $this->actingAs($member)->get(route('verification.done'))->assertOk()->getContent();

        expect($html)
            ->toContain(e(Voice::line('verify.landing.reward', for: $member)))
            ->not->toContain(e(Voice::line('verify.landing.bowl', for: $member)));

        expectNoRewardIn(strip_tags($html), 'The general landing');
    });
});

describe("Home's one-load celebration", function () {
    /** The celebration row's own text, on the load the flash rides. */
    function celebrationRow(User $user): string
    {
        $html = test()->actingAs($user)
            ->withSession(['verify.moment' => true])
            ->get(route('home'))
            ->assertOk()
            ->getContent();

        return substr($html, strpos($html, 'data-verified-celebration'), 2500);
    }

    it('tells a bowl-house reader their picks stay on the standings', function () {
        bowlPostseason();
        [$house] = bowlHouse();

        $player = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $player->id]);

        expect(celebrationRow($player))
            ->toContain(e(Voice::line('verify.celebration.bowl', for: $player)))
            ->not->toContain(e(Voice::line('verify.celebration.body', for: $player)));
    });

    it('tells everybody else the account is kept', function () {
        bowlPostseason();
        bowlHouse();

        $member = User::factory()->create();
        $row = celebrationRow($member);

        expect($row)
            ->toContain(e(Voice::line('verify.celebration.body', for: $member)))
            ->not->toContain(e(Voice::line('verify.celebration.bowl', for: $member)));

        expectNoRewardIn(strip_tags($row), "Home's celebration");
    });

    it('holds its line still under a later morph', function () {
        // The flash that chose the line is gone on every later request, so
        // the paragraph is the server's once and Livewire leaves it alone.
        expect(celebrationRow(User::factory()->create()))->toContain('<p wire:ignore');
    });
});

describe('every line a confirmation surface can say', function () {
    it('is written in all three registers and names no Tallboy and no XP', function (string $key) {
        $lines = [];

        foreach (ContentRating::cases() as $rating) {
            $lines[$rating->value] = Voice::line(
                $key,
                ['deadline' => CONFIRMATION_COPY_DEADLINE, 'days' => User::VERIFICATION_REMINDER_LEAD_DAYS],
                User::factory()->make(['content_rating' => $rating]),
            );
        }

        foreach ($lines as $register => $line) {
            expect($line)->not->toBe('', "{$key} has no {$register} line.")
                ->and($line)->not->toContain(':deadline')
                ->and($line)->not->toContain(':days');

            expectNoRewardIn($line, "{$key} ({$register})");
        }

        // Written on purpose at each level: a register left out falls DOWN
        // the ladder and reads as a copy of the one beneath it.
        expect(array_unique($lines))->toHaveCount(3, "{$key} is not written in three distinct registers.");
    })->with(confirmationCopyKeys());

    it('covers every Voice key the confirmation surfaces read', function () {
        /*
         * A source sweep, so a line added to one of these surfaces later
         * cannot slip past the register test above by not being listed.
         */
        $sources = [
            app_path('Notifications/VerifyEmailNotification.php'),
            app_path('Notifications/VerificationReminderNotification.php'),
            resource_path('views/livewire/auth/verified.blade.php'),
            resource_path('views/livewire/verify-callout.blade.php'),
        ];

        $read = [];

        foreach ($sources as $source) {
            preg_match_all("/'((?:mail|verify|bowl)\.[a-z_.]+)'/", file_get_contents($source), $found);

            $read = [...$read, ...$found[1]];
        }

        // Bowl::confirmationLine() names the standings pair for all of them.
        preg_match_all("/'(bowl\.confirm\.[a-z]+)'/", file_get_contents(app_path('Support/Bowl.php')), $found);

        $read = array_values(array_unique([...$read, ...$found[1]]));

        expect($read)->not->toBeEmpty()
            ->and(array_values(array_diff($read, confirmationCopyKeys())))->toBe([]);
    });
});
