<?php

use App\Enums\ContentRating;
use App\Jobs\Middleware\ThrottleMail;
use App\Jobs\SendMemberMessage;
use App\Models\Contest;
use App\Models\FeedRun;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\MemberMessage;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\User;
use App\Notifications\BowlInvite;
use App\Notifications\MemberMessageNotification;
use App\Notifications\SeasonWrap;
use App\Support\MemberMessages;
use App\Support\Voice;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use NotificationChannels\WebPush\WebPushChannel;
use Symfony\Component\Mime\Email;

/*
 * THE TWO MEMBER MESSAGES (bowl-pickem.md, slice 7): the season's thank-you
 * (pickem:season-wrap) and the bowl opening (pickem:bowl-invite).
 *
 * The invariants: each goes to exactly its audience, on exactly the
 * channels each reader allows; --dry sends nothing and --user sends to one;
 * a second run sends nothing to anyone who has it; every mail is counted
 * against the daily budget; every button that signs somebody in says it is
 * theirs alone and signs in that account and no other; and the opening
 * refuses to go to everybody while the bowl is closed.
 *
 * Mostly REAL sends through the array mailer rather than Notification::fake(),
 * because the mail is the thing: its links, its lines and its headers are
 * read off the message that was actually built.
 */

/**
 * A private group that played this season: one weekly slate to pick on.
 *
 * @return array{0: Group, 1: Slate}
 */
function wrapSeason(string $name = 'Woodshed'): array
{
    [, $group, $contest] = pickemContest();
    $group->update(['name' => $name]);

    return [$group->fresh(), pickemDraftSlate($contest)];
}

/** A member of the group with one pick on its slate — somebody who played this season. */
function wrapPicker(Group $group, Slate $slate, array $attributes = []): User
{
    $user = User::factory()->create($attributes);

    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);
    wrapPick($user, $slate);

    return $user;
}

function wrapPick(User $user, Slate $slate): Pick
{
    $slateGame = $slate->games()->with('game')->orderBy('position')->first();

    return Pick::factory()->create([
        'slate_game_id' => $slateGame->id,
        'user_id' => $user->id,
        'picked_team_id' => $slateGame->game->home_team_id,
    ]);
}

/** Bowl Pick'em open, the way it is on launch day. */
function bowlInviteOpen(): void
{
    bowlSlate([6]);

    test()->travelTo('2026-12-13 12:00:00');
    config(['cfb.bowl_open' => true]);
}

/**
 * Every mail the array transport is holding.
 *
 * @return Collection<int, Email>
 */
function memberMails(): Collection
{
    return Mail::mailer()->getSymfonyTransport()->messages()->map->getOriginalMessage()->values();
}

function memberMailTo(User $user): ?Email
{
    return memberMails()->first(fn (Email $mail) => $mail->getTo()[0]->getAddress() === $user->email);
}

/**
 * The blocks a member message's mail is built from.
 *
 * @return Collection<int, array<string, string>>
 */
function memberBlocks(MemberMessageNotification $notification, User $user): Collection
{
    return collect($notification->toMail($user)->viewData['blocks']);
}

/** Run a command and hand back its exit code and everything it printed. */
function memberCommand(string $command, array $arguments = []): array
{
    $code = Artisan::call($command, $arguments);

    return [$code, Artisan::output()];
}

beforeEach(function () {
    RateLimiter::clear(ThrottleMail::KEY);
});

describe('the member\'s own weekly group', function () {
    it('is the private group they played this season in', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        expect($pat->seasonGroup()?->id)->toBe($group->id);
    });

    it('is never a public room or a bowl-kind group', function () {
        [, $week] = pickemSeasonWeek();
        $pat = User::factory()->create();

        $room = Group::factory()->room($week->id)->create();
        Contest::factory()->create(['group_id' => $room->id]);
        [$house] = bowlHouse();
        $bowlGroup = Group::factory()->bowlGroup()->create();

        foreach ([$room, $house, $bowlGroup] as $group) {
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $pat->id]);
        }

        expect($pat->seasonGroup())->toBeNull();
    });

    it('needs a contest for this season, so the standings it opens are this season\'s', function () {
        pickemSeasonWeek();
        $pat = User::factory()->create();

        $lastYear = Group::factory()->create();
        Contest::factory()->create(['group_id' => $lastYear->id, 'season_year' => 2025]);
        $neverPlayed = Group::factory()->create();

        foreach ([$lastYear, $neverPlayed] as $group) {
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $pat->id]);
        }

        expect($pat->seasonGroup())->toBeNull();
    });

    it('is the one they have sat in longest, for somebody in several', function () {
        pickemSeasonWeek();
        $pat = User::factory()->create();

        $newer = Group::factory()->create(['name' => 'Newer']);
        $older = Group::factory()->create(['name' => 'Older']);

        foreach ([[$newer, '2026-10-01 12:00:00'], [$older, '2026-08-20 12:00:00']] as [$group, $joined]) {
            Contest::factory()->create(['group_id' => $group->id]);
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $pat->id, 'created_at' => $joined]);
        }

        expect($pat->seasonGroup()?->id)->toBe($older->id);
    });
});

describe('who the thank-you is for', function () {
    it('is every confirmed account that made a pick on a weekly slate this season, and nobody else', function () {
        [$group, $slate] = wrapSeason();

        $played = wrapPicker($group, $slate);
        $unconfirmed = wrapPicker($group, $slate, ['email_verified_at' => null]);

        // Seated and confirmed, and never picked.
        $watched = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $watched->id]);

        // Picked last season only.
        $lastYear = User::factory()->create();
        $old = Slate::factory()->create([
            'contest_id' => Contest::factory()->create(['season_year' => 2025])->id,
            'week_id' => $slate->week_id,
        ]);
        SlateGame::factory()->create(['slate_id' => $old->id, 'game_id' => $slate->games()->first()->game_id, 'position' => 1]);
        wrapPick($lastYear, $old);

        // Walked in through the bowl door and picked a bowl: not the season.
        $bowlOnly = User::factory()->create();
        wrapPick($bowlOnly, bowlSlate([6]));

        expect(MemberMessages::seasonWrapAudience()->pluck('id')->all())->toBe([$played->id]);

        // Break-back for the bowl half: without the Saturday filter the
        // bowl-only picker is in. The bowl slate is this season's too.
        expect(Slate::query()->whereNull('saturday')->whereHas('contest', fn ($c) => $c->where('season_year', 2026))->exists())->toBeTrue()
            ->and($unconfirmed->picks()->exists())->toBeTrue();
    });

    it('counts a pick in a public room: playing is playing', function () {
        [, $week] = pickemSeasonWeek();
        $room = Group::factory()->room($week->id)->create();
        $slate = pickemDraftSlate(Contest::factory()->create(['group_id' => $room->id]));

        $pat = User::factory()->create();
        wrapPick($pat, $slate);

        expect(MemberMessages::seasonWrapAudience()->pluck('id')->all())->toBe([$pat->id]);
    });
});

describe('pickem:season-wrap', function () {
    it('sends each reader the inbox row, and mail only to a confirmed address on the pick\'em list', function () {
        [$group, $slate] = wrapSeason();

        $pat = wrapPicker($group, $slate);
        $quiet = wrapPicker($group, $slate, ['pickem_notify_opt_in' => false]);
        $unconfirmed = wrapPicker($group, $slate, ['email_verified_at' => null]);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        // Pat hears it everywhere she allows; the unsubscribed member gets
        // no mail and still gets the inbox row; the unconfirmed one is not
        // in the audience at all.
        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($pat))->not->toBeNull()
            ->and($pat->notifications()->where('type', SeasonWrap::class)->count())->toBe(1)
            ->and($quiet->notifications()->where('type', SeasonWrap::class)->count())->toBe(1)
            ->and($unconfirmed->notifications()->count())->toBe(0);

        $row = $pat->notifications()->sole();

        expect($row->data['kind'])->toBe('season-wrap')
            ->and($row->data['key'])->toBe('notify.season_wrap.inbox')
            ->and($row->data['url'])->toBe(route('pickem.group', ['group' => $group, 'view' => 'standings']))
            ->and(Voice::line($row->data['key'], $row->data['replace'], for: $pat))->not->toBe('');
    });

    it('adds a push for a device that subscribed, and never a sign-in link in it or in the inbox row', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $pat->updatePushSubscription('https://push.example.test/send/wrap', 'key', 'token');

        $note = new SeasonWrap(mail: true);

        expect($note->via($pat->fresh()))->toBe(['mail', 'database', WebPushChannel::class]);

        $push = $note->toWebPush($pat)->toArray();
        $standings = route('pickem.group', ['group' => $group, 'view' => 'standings']);

        expect($push['data']['url'])->toBe($standings)
            ->and($note->toArray($pat)['url'])->toBe($standings)
            ->and(json_encode([$push, $note->toArray($pat)]))->not->toContain('sign-in');
    });

    it('sends nothing on --dry, claims nobody, and says who would get what on which channel', function () {
        [$group, $slate] = wrapSeason();

        $pat = wrapPicker($group, $slate, ['first_name' => 'Pat', 'last_name' => 'Summitt']);
        $quiet = wrapPicker($group, $slate, ['first_name' => 'Quiet', 'last_name' => 'Reader', 'pickem_notify_opt_in' => false]);

        // Picked in a room and sits in no private group: no button for her.
        [, $week] = pickemSeasonWeek();
        $roomSlate = pickemDraftSlate(Contest::factory()->create(['group_id' => Group::factory()->room($week->id)->create()->id]));
        $roomer = User::factory()->create(['first_name' => 'Room', 'last_name' => 'Only']);
        wrapPick($roomer, $roomSlate);

        [$code, $output] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        expect($code)->toBe(0)
            ->and($output)->toContain("#{$pat->id} Pat Summitt <{$pat->email}>")
            ->and($output)->toContain('yes, sign-in links')
            ->and($output)->toContain('Woodshed standings')
            ->and($output)->toContain("no: unsubscribed from pick'em mail")
            ->and($output)->toContain('none: no weekly group')
            ->and($output)->toContain('no: no device subscribed')
            ->and($output)->toContain('3 in the audience, 0 already sent, 3 to send: 3 inbox, 2 mail, 0 push.')
            ->and($output)->toContain('Dry run. Nothing sent and nobody claimed.');

        expect(memberMails())->toHaveCount(0)
            ->and(MemberMessage::count())->toBe(0)
            ->and($pat->notifications()->count() + $quiet->notifications()->count() + $roomer->notifications()->count())->toBe(0)
            // A preview is not a run, so it stays off the ledger.
            ->and(FeedRun::query()->where('command', 'season-wrap')->count())->toBe(0);
    });

    it('sends nothing on a second run to anyone who already has it', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        // Somebody who made their first pick between the two runs.
        $late = wrapPicker($group, $slate);

        [$code, $output] = memberCommand('pickem:season-wrap');

        expect($code)->toBe(0)
            ->and($output)->toContain('2 in the audience, 1 already sent, 1 to send')
            ->and(memberMails())->toHaveCount(2)
            ->and(memberMails()->filter(fn (Email $mail) => $mail->getTo()[0]->getAddress() === $pat->email))->toHaveCount(1)
            ->and($pat->notifications()->count())->toBe(1)
            ->and($late->notifications()->count())->toBe(1);

        // And a third finds nobody at all.
        [, $third] = memberCommand('pickem:season-wrap');

        expect($third)->toContain('Nobody to send to.')
            ->and(memberMails())->toHaveCount(2);
    });

    it('claims a reader for exactly one caller, ever', function () {
        $pat = User::factory()->create();
        $key = MemberMessages::key(MemberMessages::SEASON_WRAP);

        expect(MemberMessages::claim($pat->id, $key))->toBeTrue()
            ->and(MemberMessages::claim($pat->id, $key))->toBeFalse()
            ->and(MemberMessage::count())->toBe(1)
            // The opening is its own message, with its own claim.
            ->and(MemberMessages::claim($pat->id, MemberMessages::key(MemberMessages::BOWL_INVITE)))->toBeTrue();
    });

    it('loses a race cleanly: a reader another run claimed after this one planned is not sent it twice', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $sam = wrapPicker($group, $slate);

        // The other run. It claims Pat the moment after this one has read who already has the message.
        $raced = false;

        DB::listen(function (QueryExecuted $query) use ($pat, &$raced) {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'member_messages')) {
                return;
            }

            $raced = true;

            MemberMessages::claim($pat->id, MemberMessages::key(MemberMessages::SEASON_WRAP));
        });

        [$code, $output] = memberCommand('pickem:season-wrap');

        expect($raced)->toBeTrue()
            ->and($code)->toBe(0)
            // Planned for both, queued for the one it won.
            ->and($output)->toContain('2 in the audience, 0 already sent, 2 to send')
            ->and($output)->toContain('Queued 1 message')
            ->and(memberMailTo($pat))->toBeNull()
            ->and($pat->notifications()->count())->toBe(0)
            ->and(memberMailTo($sam))->not->toBeNull();
    });

    it('prints a name somebody typed as text, never as console markup', function () {
        [$group, $slate] = wrapSeason('<error>Woodshed</error>');
        wrapPicker($group, $slate, ['first_name' => '<info>0 to send</info>', 'last_name' => 'Pat']);

        [, $output] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        expect($output)->toContain('<info>0 to send</info> Pat')
            ->and($output)->toContain('<error>Woodshed</error> standings');
    });

    it('shows an already-sent reader as such on --dry', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        MemberMessage::factory()->create(['user_id' => $pat->id, 'created_at' => '2026-09-01 16:00:00']);

        [, $output] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        expect($output)->toContain('no: already sent Sep 1, 12:00pm')
            ->and($output)->toContain('1 in the audience, 1 already sent, 0 to send');
    });

    it('sends to one account only on --user, by id or by email, and the full run then skips them', function (string $by) {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $other = wrapPicker($group, $slate);

        $this->artisan('pickem:season-wrap', ['--user' => $by === 'id' ? (string) $pat->id : strtoupper($pat->email)])->assertSuccessful();

        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($pat))->not->toBeNull()
            ->and($other->notifications()->count())->toBe(0)
            ->and(MemberMessage::query()->pluck('user_id')->all())->toBe([$pat->id]);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        expect(memberMails())->toHaveCount(2)
            ->and($pat->notifications()->count())->toBe(1)
            ->and($other->notifications()->count())->toBe(1);
    })->with(['id', 'email']);

    it('narrows with --user and never widens: an account outside the audience is sent nothing and told why', function () {
        [$group, $slate] = wrapSeason();
        wrapPicker($group, $slate);

        $watched = User::factory()->create();
        $unconfirmed = wrapPicker($group, $slate, ['email_verified_at' => null]);

        [$noPick, $noPickOutput] = memberCommand('pickem:season-wrap', ['--user' => (string) $watched->id]);
        [$noProof, $noProofOutput] = memberCommand('pickem:season-wrap', ['--user' => (string) $unconfirmed->id]);
        [$nobody, $nobodyOutput] = memberCommand('pickem:season-wrap', ['--user' => 'nobody@example.com']);

        expect([$noPick, $noProof, $nobody])->toBe([1, 1, 1])
            ->and($noPickOutput)->toContain('they made no pick on a weekly slate this season')
            ->and($noProofOutput)->toContain('their address is not confirmed')
            ->and($nobodyOutput)->toContain('No account matches --user=nobody@example.com')
            ->and(memberMails())->toHaveCount(0)
            ->and(MemberMessage::count())->toBe(0);
    });

    it('records a real run on the ledger with zero upstream requests', function () {
        [$group, $slate] = wrapSeason();
        wrapPicker($group, $slate);
        wrapPicker($group, $slate);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        $run = FeedRun::query()->where('command', 'season-wrap')->sole();

        expect($run->status)->toBe(FeedRun::COMPLETE)
            ->and($run->records)->toBe(2)
            ->and($run->requests)->toBe(0)
            ->and($run->batch_id)->not->toBeNull();
    });

    it('drains on default, off the live queue a game day depends on', function () {
        Bus::fake();
        [$group, $slate] = wrapSeason();
        wrapPicker($group, $slate);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        Bus::assertBatched(fn ($batch) => $batch->queue() === 'default' && $batch->jobs->count() === 1);
    });
});

describe('the thank-you itself', function () {
    it('says thanks, that bowls are next, that championship week was on us, and how sign-in works now', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate, ['first_name' => 'Pat']);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        $mail = memberMailTo($pat);
        $text = $mail->getTextBody();

        expect($mail->getSubject())->toStartWith('Thanks for the season. Bowls are next.')
            ->and($text)->toContain('Hey, Pat.')
            ->and($text)->toContain(Voice::line('notify.season_wrap.thanks', for: $pat))
            ->and($text)->toContain(Voice::line('notify.season_wrap.bowl', for: $pat))
            ->and($text)->toContain('Championship week never got a slate, and that was on us.')
            ->and($text)->toContain(Voice::line('notify.season_wrap.sign_in', for: $pat))
            ->and($text)->toContain(SeasonWrap::BUTTON);
    });

    it('keeps the championship-week sentence a line of its own, so deleting it deletes nothing else', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        $lines = memberBlocks(new SeasonWrap(mail: true), $pat)->where('type', 'line')->pluck('text');

        expect($lines->all())->toContain('Championship week never got a slate, and that was on us.')
            ->and($lines->filter(fn (string $line) => str_contains($line, 'Championship week')))->toHaveCount(1);

        // What deleting the key does: a line that resolves empty is not a
        // block at all, and the lines either side close up around it.
        $gone = new class(true) extends SeasonWrap
        {
            protected function blocks(User $notifiable): array
            {
                return [
                    ...$this->line('notify.season_wrap.thanks', $notifiable),
                    ...$this->line('notify.season_wrap.no_such_line', $notifiable),
                    ...$this->line('notify.season_wrap.sign_in', $notifiable),
                ];
            }
        };

        expect(memberBlocks($gone, $pat)->pluck('text')->all())->toBe([
            Voice::line('notify.season_wrap.thanks', for: $pat),
            Voice::line('notify.season_wrap.sign_in', for: $pat),
        ]);
    });

    it('signs the reader in to their own group\'s standings from its one button, and says the button is theirs alone', function () {
        config(['cfb.pickem_open' => true]);
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate, ['first_name' => 'Pat']);
        $other = wrapPicker($group, $slate);

        $blocks = memberBlocks(new SeasonWrap(mail: true), $pat);
        $buttons = $blocks->where('type', 'button')->values();

        expect($buttons)->toHaveCount(1)
            ->and($buttons[0]['label'])->toBe('See how the season finished')
            ->and($buttons[0]['url'])->toContain('/sign-in/'.$pat->id.'/')
            ->and($buttons[0]['url'])->toContain('to=group-standings')
            // The line under the button, naming whose it is.
            ->and($blocks->last())->toBe(['type' => 'line', 'text' => Voice::line('notify.member.yours_alone', ['name' => 'Pat'], for: $pat)])
            ->and($blocks->last()['text'])->toContain('yours alone');

        $standings = route('pickem.group', ['group' => $group, 'view' => 'standings'], absolute: false);

        $this->post($buttons[0]['url'])->assertRedirect($standings);
        $this->assertAuthenticatedAs($pat);
        expect($other->fresh()->remember_token)->toBe($other->remember_token);

        $this->get($standings)->assertOk();
    });

    it('gives a member with no weekly group no button at all', function () {
        [, $week] = pickemSeasonWeek();
        $slate = pickemDraftSlate(Contest::factory()->create(['group_id' => Group::factory()->room($week->id)->create()->id]));
        $pat = User::factory()->create();
        wrapPick($pat, $slate);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        $mail = memberMailTo($pat);

        expect($mail)->not->toBeNull()
            ->and($mail->getHtmlBody())->not->toContain('/sign-in/')
            ->and($mail->getTextBody())->not->toContain(SeasonWrap::BUTTON)
            ->and($mail->getTextBody())->not->toContain('yours alone')
            // And an inbox row that points nowhere rather than at somebody else's group.
            ->and($pat->notifications()->sole()->data['url'])->toBeNull();
    });

    it('gives an admin plain links, because the sign-in link is refused for an admin', function () {
        [$group, $slate] = wrapSeason();
        $admin = wrapPicker($group, $slate, ['admin' => true]);

        $blocks = memberBlocks(new SeasonWrap(mail: true), $admin);

        expect($blocks->where('type', 'button')->sole()['url'])->toBe(route('pickem.group', ['group' => $group, 'view' => 'standings']))
            ->and($blocks->pluck('text')->filter()->implode(' '))->not->toContain('yours alone');
    });

    it('carries the pick\'em list\'s one-click unsubscribe, in the headers and in the footer', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        $mail = memberMailTo($pat);
        $header = $mail->getHeaders()->get('List-Unsubscribe')->getBodyAsString();
        $url = trim($header, '<>');

        expect($url)->toContain('/unsubscribe/'.$pat->id)
            ->and($url)->toContain('list=pickem')
            ->and($mail->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString())->toBe('List-Unsubscribe=One-Click')
            ->and($mail->getHtmlBody())->toContain("Stop pick'em emails</a>");

        // And it works: one click takes them off the pick'em list, not the weekly email.
        $this->post($url)->assertOk();

        expect($pat->fresh()->pickem_notify_opt_in)->toBeFalse()
            ->and($pat->fresh()->newsletter_opt_in)->toBeTrue();
    });

    it('speaks the reader\'s register, with no authenticated user to fall back on', function () {
        // Deliberately no actingAs: these render inside a queued job.
        [$group, $slate] = wrapSeason();
        $pg = wrapPicker($group, $slate, ['content_rating' => ContentRating::Pg]);
        $r = wrapPicker($group, $slate, ['content_rating' => ContentRating::R]);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        $pgText = memberMailTo($pg)->getTextBody();
        $rText = memberMailTo($r)->getTextBody();

        foreach (['thanks', 'bowl', 'sign_in'] as $line) {
            expect($pgText)->toContain(Voice::line("notify.season_wrap.{$line}", for: $pg))
                ->and($rText)->toContain(Voice::line("notify.season_wrap.{$line}", for: $r))
                ->and($pgText)->not->toContain(Voice::line("notify.season_wrap.{$line}", for: $r));
        }
    });
});

describe('the daily mail budget', function () {
    it('counts every mail, and only the mails', function () {
        config(['cfb.mail_daily_budget' => 50]);
        [$group, $slate] = wrapSeason();

        wrapPicker($group, $slate);
        wrapPicker($group, $slate);
        // An inbox row and no mail: nothing to count.
        wrapPicker($group, $slate, ['pickem_notify_opt_in' => false]);

        $this->artisan('pickem:season-wrap')->assertSuccessful();

        expect(memberMails())->toHaveCount(2)
            ->and(RateLimiter::attempts(ThrottleMail::KEY))->toBe(2)
            ->and(ThrottleMail::remaining())->toBe(48);
    });

    it('puts a job that will mail under the budget and leaves one that will not alone', function () {
        $mailing = new SendMemberMessage(1, 'season-wrap:2026', mail: true);
        $inboxOnly = new SendMemberMessage(1, 'season-wrap:2026', mail: false);

        expect($mailing->middleware())->toHaveCount(1)
            ->and($mailing->middleware()[0])->toBeInstanceOf(ThrottleMail::class)
            ->and($inboxOnly->middleware())->toBe([])
            // A release still burns an attempt (NewsletterTest pins the others).
            ->and($mailing->tries)->toBe(5)
            ->and($mailing->timeout)->toBe(60)
            ->and($mailing->maxExceptions)->toBe(1);
    });

    it('can only mail from a job that passed the budget', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        // Planned without a mail — unconfirmed then, confirmed since. The
        // job carried no ThrottleMail, so the notification must not mail.
        expect((new SeasonWrap(mail: false))->via($pat))->toBe(['database'])
            ->and((new SeasonWrap(mail: true))->via($pat))->toBe(['mail', 'database']);

        // And the other way: planned with one, unsubscribed since.
        $pat->forceFill(['pickem_notify_opt_in' => false])->save();

        expect((new SeasonWrap(mail: true))->via($pat->fresh()))->toBe(['database']);
    });

    it('says on --dry whether the budget covers the audience', function () {
        [$group, $slate] = wrapSeason();
        wrapPicker($group, $slate);
        wrapPicker($group, $slate);
        wrapPicker($group, $slate);

        config(['cfb.mail_daily_budget' => 10]);
        [, $covered] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        config(['cfb.mail_daily_budget' => 2]);
        // One already spent today by something else.
        ThrottleMail::count();
        [, $short] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        config(['cfb.mail_daily_budget' => 0]);
        [, $uncapped] = memberCommand('pickem:season-wrap', ['--dry' => true]);

        expect($covered)->toContain('Mail budget: 10 a day, 10 left today. It covers the 3 mail(s) in this send.')
            ->and($short)->toContain('Mail budget: 2 a day, 1 left today. It does NOT cover this send: 2 of the 3 mail(s) would wait for a later day\'s budget.')
            ->and($uncapped)->toContain('Mail budget: none set (MAIL_DAILY_BUDGET is 0)')
            // Asking is a read: the dry runs spent nothing.
            ->and(memberMails())->toHaveCount(0);
    });

    it('is sent in-job, never double-queued past the budget', function () {
        expect(new SeasonWrap(mail: true))->not->toBeInstanceOf(ShouldQueue::class)
            ->and(new BowlInvite(mail: true))->not->toBeInstanceOf(ShouldQueue::class);
    });
});

describe('a send that fails', function () {
    it('gives the claim back when the mail itself fails, so the next run sends to them', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $key = MemberMessages::key(MemberMessages::SEASON_WRAP);

        app(ChannelManager::class)->extend('mail', fn () => new class
        {
            public function send(): never
            {
                throw new RuntimeException('The mail provider is down.');
            }
        });

        MemberMessages::claim($pat->id, $key);

        expect(fn () => (new SendMemberMessage($pat->id, $key, mail: true))->handle())
            ->toThrow(RuntimeException::class, 'The mail provider is down.');

        // Nothing reached her — no inbox row either — and she is free to be sent to.
        expect(MemberMessages::claimed($pat->id, $key))->toBeFalse()
            ->and($pat->notifications()->count())->toBe(0);
    });

    it('keeps the claim when something after the mail fails: they have the message', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $key = MemberMessages::key(MemberMessages::SEASON_WRAP);

        app(ChannelManager::class)->extend('database', fn () => new class
        {
            public function send(): never
            {
                throw new RuntimeException('The inbox write failed.');
            }
        });

        MemberMessages::claim($pat->id, $key);

        expect(fn () => (new SendMemberMessage($pat->id, $key, mail: true))->handle())
            ->toThrow(RuntimeException::class, 'The inbox write failed.');

        expect(memberMailTo($pat))->not->toBeNull()
            ->and(MemberMessages::claimed($pat->id, $key))->toBeTrue();
    });

    it('sends nothing from a job with no claim behind it, so a retried failure cannot mail twice', function () {
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);

        (new SendMemberMessage($pat->id, MemberMessages::key(MemberMessages::SEASON_WRAP), mail: true))->handle();

        expect(memberMails())->toHaveCount(0)
            ->and($pat->notifications()->count())->toBe(0);
    });

    it('skips a reader deleted between the plan and the send', function () {
        (new SendMemberMessage(999_999, MemberMessages::key(MemberMessages::SEASON_WRAP), mail: true))->handle();

        expect(memberMails())->toHaveCount(0);
    });
});

describe('pickem:bowl-invite', function () {
    it('refuses to send to everybody while the bowl is closed, with nothing sent and nobody claimed', function () {
        bowlSlate([6]);
        $pat = User::factory()->create();

        [$code, $output] = memberCommand('pickem:bowl-invite');

        expect($code)->toBe(1)
            ->and($output)->toContain('Bowl Pick\'em is not open')
            ->and($output)->toContain('Nothing sent')
            ->and(memberMails())->toHaveCount(0)
            ->and($pat->notifications()->count())->toBe(0)
            ->and(MemberMessage::count())->toBe(0);
    });

    it('refuses on the flag alone and on the calendar alone', function (bool $flag, string $now) {
        // Both halves of Bowl::isOpen(): the switch, and the postseason in view.
        bowlSlate([6]);
        User::factory()->create();

        $this->travelTo($now);
        config(['cfb.bowl_open' => $flag]);

        $this->artisan('pickem:bowl-invite')->assertFailed();

        expect(memberMails())->toHaveCount(0);
    })->with([
        'switch off in bowl season' => [false, '2026-12-13 12:00:00'],
        'switch on in September' => [true, '2026-09-02 12:00:00'],
    ]);

    it('still does --dry and --user while the bowl is closed', function () {
        bowlSlate([6]);
        $pat = User::factory()->create();
        $other = User::factory()->create();

        [$dry, $dryOutput] = memberCommand('pickem:bowl-invite', ['--dry' => true]);

        expect($dry)->toBe(0)
            ->and($dryOutput)->toContain('Bowl Pick\'em is not open. A send to everybody is refused until it is.')
            ->and(memberMails())->toHaveCount(0);

        $this->artisan('pickem:bowl-invite', ['--user' => (string) $pat->id])->assertSuccessful();

        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($pat))->not->toBeNull()
            ->and($other->notifications()->count())->toBe(0);
    });

    it('goes to every account once the bowl is open: mail to a confirmed address, the inbox to everybody', function () {
        bowlInviteOpen();

        $member = User::factory()->create();
        $quiet = User::factory()->create(['pickem_notify_opt_in' => false]);
        $unconfirmed = User::factory()->unverified()->passwordless()->create();

        $this->artisan('pickem:bowl-invite')->assertSuccessful();

        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($member)->getSubject())->toStartWith('Bowl Pick\'em is open');

        foreach ([$member, $quiet, $unconfirmed] as $reader) {
            $row = $reader->notifications()->sole();

            expect($row->type)->toBe(BowlInvite::class)
                ->and($row->data['kind'])->toBe('bowl-invite')
                ->and($row->data['url'])->toBe(route('bowl'));
        }
    });

    it('sends nothing on a second run, and is a different message from the thank-you', function () {
        bowlInviteOpen();
        [$group, $slate] = wrapSeason();
        $pat = wrapPicker($group, $slate);
        $accounts = User::count();

        $this->artisan('pickem:season-wrap')->assertSuccessful();
        $this->artisan('pickem:bowl-invite')->assertSuccessful();
        $this->artisan('pickem:bowl-invite')->assertSuccessful();

        // Pat has one of each; the thank-you did not spend her opening.
        expect($pat->notifications()->where('type', SeasonWrap::class)->count())->toBe(1)
            ->and($pat->notifications()->where('type', BowlInvite::class)->count())->toBe(1)
            ->and(MemberMessage::query()->where('message', 'bowl-invite:2026')->count())->toBe($accounts)
            ->and(MemberMessage::query()->where('message', 'season-wrap:2026')->count())->toBe(1);
    });

    it('offers a button and a plain share link for each named Bowl Group, in the order named', function () {
        bowlInviteOpen();
        $family = Group::factory()->bowlGroup('Friends & Family')->create(['code' => 'FAMILY22']);
        $work = Group::factory()->bowlGroup('UT Work')->create(['code' => 'UTWORK33']);
        $pat = User::factory()->create(['first_name' => 'Pat']);

        [$code, $output] = memberCommand('pickem:bowl-invite', ['--groups' => ' utwork33 , FAMILY22 ', '--user' => (string) $pat->id]);

        expect($code)->toBe(0)
            ->and($output)->toContain('UT Work ('.route('bowl.group', ['code' => 'UTWORK33']).'), Friends & Family ('.route('bowl.group', ['code' => 'FAMILY22']).')');

        $text = memberMailTo($pat)->getTextBody();
        $html = memberMailTo($pat)->getHtmlBody();

        // The plain link per group, and the line saying it is the one to share.
        // In BOTH parts: the plain-text part strips anything shaped like a tag, a bracketed URL included.
        foreach (['UTWORK33', 'FAMILY22'] as $groupCode) {
            $plain = route('bowl.group', ['code' => $groupCode]);

            expect($html)->toContain('href="'.$plain.'"')
                // On the line under the sentence that says to share it.
                ->and($text)->toMatch('/'.preg_quote(Voice::line('notify.bowl_invite.share', for: $pat), '/').'\s*\n'.preg_quote($plain, '/').'\n/');
        }

        expect(substr_count($text, Voice::line('notify.bowl_invite.share', for: $pat)))->toBe(2)
            ->and(Voice::line('notify.bowl_invite.share', for: $pat))->toContain('safe to forward')
            ->and($text)->toContain(Voice::line('notify.bowl_invite.groups', for: $pat))
            ->and(strpos($text, 'Join UT Work'))->toBeLessThan(strpos($text, 'Join Friends & Family'))
            ->and($html)->toContain('Join Friends &amp; Family');

        // Three buttons that sign her in, and each one says it is hers alone.
        expect(substr_count($html, '/sign-in/'.$pat->id.'/'))->toBe(3)
            ->and(substr_count($text, Voice::line('notify.member.yours_alone', ['name' => 'Pat'], for: $pat)))->toBe(3);
    });

    it('signs the reader in from each button and lands where the button says', function () {
        bowlInviteOpen();
        $family = Group::factory()->bowlGroup('Friends & Family')->create(['code' => 'FAMILY22']);
        $pat = User::factory()->create();
        $other = User::factory()->create();

        $buttons = memberBlocks(new BowlInvite(mail: true, groupIds: [$family->id]), $pat)->where('type', 'button')->values();

        expect($buttons->pluck('label')->all())->toBe(['Make my bowl picks', 'Join Friends & Family']);

        $this->post($buttons[0]['url'])->assertRedirect(route('bowl', absolute: false));
        $this->assertAuthenticatedAs($pat);

        freshMemberBrowser();

        $this->post($buttons[1]['url'])->assertRedirect(route('bowl.group', ['code' => 'FAMILY22'], absolute: false));
        $this->assertAuthenticatedAs($pat);

        // Landing there seats her in the group, and nobody else was touched.
        $this->get(route('bowl.group', ['code' => 'FAMILY22']))->assertOk();

        expect($family->members()->whereKey($pat->id)->exists())->toBeTrue()
            ->and($other->fresh()->remember_token)->toBe($other->remember_token);
    });

    it('offers the plain /bowl link to share when no group is named', function () {
        bowlInviteOpen();
        $pat = User::factory()->create();

        $blocks = memberBlocks(new BowlInvite(mail: true), $pat);

        expect($blocks->where('type', 'link')->values()->all())->toBe([
            ['type' => 'link', 'text' => Voice::line('notify.bowl_invite.share', for: $pat), 'url' => route('bowl')],
        ])
            ->and($blocks->where('type', 'button'))->toHaveCount(1)
            ->and($blocks->pluck('text')->filter()->all())->not->toContain(Voice::line('notify.bowl_invite.groups', for: $pat));
    });

    it('stops on a code that is not a Bowl Group\'s, dry or not, with nothing sent', function (string $which) {
        bowlInviteOpen();
        User::factory()->create();

        [$house] = bowlHouse();
        $weekly = Group::factory()->create();
        Group::factory()->bowlGroup()->create(['code' => 'FAMILY22']);

        $bad = match ($which) {
            'unknown' => 'NOSUCH99',
            'the bowl house' => $house->code,
            'a weekly group' => $weekly->code,
            'not a code at all' => 'bowl/../x',
        };

        foreach ([[], ['--dry' => true]] as $mode) {
            [$code, $output] = memberCommand('pickem:bowl-invite', ['--groups' => "FAMILY22,{$bad}"] + $mode);

            expect($code)->toBe(1)
                ->and($output)->toContain('No Bowl Group has the code '.strtoupper($bad));
        }

        expect(memberMails())->toHaveCount(0)
            ->and(MemberMessage::count())->toBe(0);
    })->with(['unknown', 'the bowl house', 'a weekly group', 'not a code at all']);

    it('leaves out a group deleted between the send being queued and the mail being built', function () {
        bowlInviteOpen();
        $family = Group::factory()->bowlGroup('Friends & Family')->create(['code' => 'FAMILY22']);
        $gone = Group::factory()->bowlGroup('Gone')->create(['code' => 'GONEGONE']);
        $pat = User::factory()->create();

        $note = new BowlInvite(mail: true, groupIds: [$gone->id, $family->id]);
        $gone->delete();

        expect(memberBlocks($note, $pat)->where('type', 'button')->pluck('label')->all())
            ->toBe(['Make my bowl picks', 'Join Friends & Family']);
    });

    it('never lets a group\'s name become a link or markup in the mail', function () {
        bowlInviteOpen();
        // groups.name is 40 wide, which is room enough for both tricks.
        $group = Group::factory()->bowlGroup('[x](https://evil.example)<img src=x>')->create(['code' => 'SNEAKY99']);
        $pat = User::factory()->create();

        $html = (string) (new BowlInvite(mail: true, groupIds: [$group->id]))->toMail($pat)->render();

        expect($html)->not->toContain('href="https://evil.example"')
            ->and($html)->not->toContain('<img src=x>')
            // It is there, as the text somebody typed.
            ->and($html)->toContain('Join [x](https://evil.example)&lt;img src=x&gt;');
    });

    it('keeps a group name with a blank line in it inside the button, where Markdown cannot read it', function () {
        bowlInviteOpen();
        // A blank line ends the button's HTML block, and what follows it would be Markdown again.
        $group = Group::factory()->bowlGroup("x\n\n[y](https://evil.example)")->create(['code' => 'SNEAKY98']);
        $pat = User::factory()->create();

        $notification = new BowlInvite(mail: true, groupIds: [$group->id]);

        expect(memberBlocks($notification, $pat)->where('type', 'button')->last()['label'])->toBe('Join x [y](https://evil.example)')
            ->and((string) $notification->toMail($pat)->render())->not->toContain('href="https://evil.example"');
    });

    it('gives an admin plain links and no line about a button being theirs alone', function () {
        bowlInviteOpen();
        $family = Group::factory()->bowlGroup('Friends & Family')->create(['code' => 'FAMILY22']);
        $admin = User::factory()->admin()->create();

        $blocks = memberBlocks(new BowlInvite(mail: true, groupIds: [$family->id]), $admin);

        expect($blocks->where('type', 'button')->pluck('url')->all())->toBe([route('bowl'), route('bowl.group', ['code' => 'FAMILY22'])])
            ->and($blocks->pluck('text')->filter()->implode(' '))->not->toContain('yours alone')
            // The share link is not a sign-in matter; the admin still gets it.
            ->and($blocks->where('type', 'link'))->toHaveCount(1);
    });

    it('lists every account and the buttons on --dry', function () {
        bowlInviteOpen();
        Group::factory()->bowlGroup('Friends & Family')->create(['code' => 'FAMILY22']);
        $member = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Summitt']);
        $unconfirmed = User::factory()->unverified()->create(['first_name' => 'New', 'last_name' => 'Arrival']);
        $admin = User::factory()->admin()->create(['first_name' => 'The', 'last_name' => 'Founder']);
        $accounts = User::count();

        [$code, $output] = memberCommand('pickem:bowl-invite', ['--dry' => true, '--groups' => 'FAMILY22']);

        expect($code)->toBe(0)
            ->and($output)->toContain("Buttons: Bowl Pick'em (".route('bowl').'), Friends & Family ('.route('bowl.group', ['code' => 'FAMILY22']).')')
            ->and($output)->toContain("#{$member->id} Pat Summitt <{$member->email}>")
            ->and($output)->toContain('no: address not confirmed')
            ->and($output)->toContain('yes, plain links (admin)')
            ->and($output)->toContain("{$accounts} in the audience, 0 already sent, {$accounts} to send")
            ->and(memberMails())->toHaveCount(0)
            ->and($unconfirmed->notifications()->count() + $admin->notifications()->count())->toBe(0);
    });
});

/** Open the next link as a browser that has never seen this app. */
function freshMemberBrowser(): void
{
    test()->flushSession();
    auth()->forgetGuards();
}
