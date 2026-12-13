<?php

use App\Enums\ContentRating;
use App\Filament\Resources\Users\Actions\InviteToBowlGroup;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Jobs\Middleware\ThrottleMail;
use App\Jobs\SendMemberMessage;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\MemberMessage;
use App\Models\User;
use App\Notifications\BowlGroupInvite;
use App\Notifications\BowlInvite;
use App\Support\Bowl;
use App\Support\MemberMessages;
use App\Support\Voice;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;

/*
 * THE TWO INVITES. The founder asks some people into his own group by name
 * (pickem:group-invite), and everybody else then hears the general opening
 * (pickem:bowl-invite). The promise is that nobody hears both, and that a
 * name mistyped in the first is loud, because the second would cover it up.
 *
 * Real sends through the array mailer, like MemberMessagesTest.
 */

/**
 * The bowl open, and a private group somebody started.
 *
 * @return array{0: Group, 1: User}
 */
function inviteGroup(string $name = 'Friends & Family', array $owner = []): array
{
    bowlInviteOpen();

    $user = User::factory()->create(['first_name' => 'Pat', 'last_name' => 'Summitt', ...$owner]);
    $group = Group::factory()->bowlGroup($name)->create(['code' => 'FAMILY22']);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id, 'role' => GroupMember::COMMISSIONER]);

    return [$group, $user];
}

beforeEach(fn () => RateLimiter::clear(ThrottleMail::KEY));

describe('the personal invite', function () {
    it('goes to exactly the people named, from the group\'s owner', function () {
        inviteGroup();
        $aunt = User::factory()->create();
        $uncle = User::factory()->create();
        $other = User::factory()->create();

        [$code, $output] = memberCommand('pickem:group-invite', ['code' => 'family22', '--to' => ' '.strtoupper($aunt->email).", {$uncle->id},{$aunt->email}"]);

        expect($code)->toBe(0)
            ->and($output)->toContain('From Pat Summitt, into Friends & Family')
            ->and(memberMails())->toHaveCount(2)
            ->and(memberMailTo($aunt)->getSubject())->toStartWith('Pat Summitt invited you to Friends & Family')
            ->and(memberMailTo($uncle))->not->toBeNull()
            ->and($other->notifications()->count())->toBe(0);

        $row = $aunt->notifications()->sole();

        expect($row->type)->toBe(BowlGroupInvite::class)
            ->and($row->data['url'])->toBe(route('bowl.group', ['code' => 'FAMILY22']));

        // The inbox resolves the line at read time, from the names on the row.
        $this->actingAs($aunt)->get(route('notifications'))->assertOk()
            ->assertSee(Voice::line('notify.bowl_group_invite.inbox', ['inviter' => 'Pat Summitt', 'group' => 'Friends & Family'], $aunt));
    });

    it('signs them in and seats them in the group and the Challenge from its one button', function () {
        [$group, $pat] = inviteGroup();
        $aunt = User::factory()->create();

        $blocks = memberBlocks(new BowlGroupInvite(true, $group, $pat), $aunt);
        $button = $blocks->where('type', 'button')->sole();

        expect($button['label'])->toBe('Join Friends & Family')
            // A private group's owner picks who is in it: no link to pass around.
            ->and($blocks->where('type', 'link'))->toBeEmpty()
            ->and($blocks->flatMap(fn (array $block): array => array_values($block))->implode(' '))->toContain(Bowl::CHALLENGE)->toContain(Bowl::PRIZE);

        $this->post($button['url'])->assertRedirect(route('bowl.group', ['code' => 'FAMILY22'], absolute: false));
        $this->get(route('bowl.group', ['code' => 'FAMILY22']))->assertOk()->assertSee(Bowl::PRIZE);

        expect($group->members()->whereKey($aunt->id)->exists())->toBeTrue()
            ->and(Bowl::seatOf($aunt))->not->toBeNull();
    });

    it('sends nothing to anybody when one name matches no account', function () {
        inviteGroup();
        $aunt = User::factory()->create();

        [$code, $output] = memberCommand('pickem:group-invite', ['code' => 'FAMILY22', '--to' => "{$aunt->email},nobody@example.com"]);

        expect($code)->toBe(1)
            ->and($output)->toContain('No account matches nobody@example.com. Nothing sent to anybody.')
            ->and($output)->toContain(route('bowl.group', ['code' => 'FAMILY22']))
            ->and(memberMails())->toBeEmpty()
            ->and(MemberMessage::count())->toBe(0);
    });

    it('refuses without names, without a real Bowl Group, and while the bowl is closed', function () {
        [, $pat] = inviteGroup();
        $aunt = User::factory()->create();
        [$house] = bowlHouse();

        foreach ([
            ['code' => 'FAMILY22'],
            ['code' => 'NOSUCH99', '--to' => $aunt->email],
            ['code' => $house->code, '--to' => $aunt->email],
        ] as $arguments) {
            expect(memberCommand('pickem:group-invite', $arguments)[0])->toBe(1);
        }

        config(['cfb.bowl_open' => false]);

        expect(memberCommand('pickem:group-invite', ['code' => 'FAMILY22', '--to' => $aunt->email])[0])->toBe(1)
            ->and(memberMails())->toBeEmpty()
            ->and(MemberMessage::count())->toBe(0);
    });

    it('sends nothing on --dry, and only once for real', function () {
        inviteGroup();
        $aunt = User::factory()->create();
        $to = ['code' => 'FAMILY22', '--to' => $aunt->email];

        [, $output] = memberCommand('pickem:group-invite', [...$to, '--dry' => true]);

        expect($output)->toContain($aunt->email)->toContain('Dry run. Nothing sent')
            ->and(memberMails())->toBeEmpty()
            ->and(MemberMessage::count())->toBe(0);

        $this->artisan('pickem:group-invite', $to)->assertSuccessful();
        $this->artisan('pickem:group-invite', $to)->assertSuccessful();

        expect(memberMails())->toHaveCount(1);
    });

    it('does not invite somebody already in the group, the owner included', function () {
        [, $pat] = inviteGroup();

        [$code, $output] = memberCommand('pickem:group-invite', ['code' => 'FAMILY22', '--to' => $pat->email]);

        expect($code)->toBe(0)
            ->and($output)->toContain('Already in the group, so not invited')->toContain('Nobody to send to.')
            ->and(memberMails())->toBeEmpty();
    });

    it('never lets a typed name become a link or markup', function () {
        [$group, $pat] = inviteGroup('[x](https://evil.example)<b>y</b>', ['first_name' => '[Pat](https://evil.example)', 'last_name' => '*S*']);

        $html = (string) (new BowlGroupInvite(true, $group, $pat))->toMail(User::factory()->create())->render();

        expect($html)->not->toContain('href="https://evil.example')
            ->and($html)->not->toContain('<b>y</b>')
            ->and($html)->not->toContain('<em>S</em>');
    });

    it('gives the claim back when the group is gone before the mail is built', function () {
        [$group] = inviteGroup();
        $aunt = User::factory()->create();
        $key = MemberMessages::key(MemberMessages::BOWL_GROUP_INVITE);
        MemberMessages::claim($aunt->id, $key);
        $id = $group->id;
        $group->delete();

        (new SendMemberMessage($aunt->id, $key, true, [$id]))->handle();

        expect(memberMails())->toBeEmpty()
            ->and(MemberMessages::claimed($aunt->id, $key))->toBeFalse()
            ->and(MemberMessages::bowlInviteAudience()->whereKey($aunt->id)->exists())->toBeTrue();
    });

    it('names the inviter, the group and the prize in every register', function (ContentRating $rating) {
        [$group, $pat] = inviteGroup();
        $aunt = User::factory()->create(['content_rating' => $rating]);
        $text = memberBlocks(new BowlGroupInvite(true, $group, $pat), $aunt)->flatMap(fn (array $block): array => array_values($block))->implode(' ');

        expect($text)->toContain('Pat Summitt')->toContain('Friends & Family')->toContain(Bowl::CHALLENGE)->toContain(Bowl::PRIZE)
            // Two contests in one mail: which is which has to be said.
            ->toContain('Site-wide')->toContain('separate from Friends & Family')
            ->not->toMatch('/(?<!\w):[a-z_]+/');
    })->with(ContentRating::cases());
});

describe('inviting from the admin Users list', function () {
    $invite = fn (): TestAction => TestAction::make(InviteToBowlGroup::NAME)->table()->bulk();

    it('shows what everybody ticked would get, sends exactly that, and keeps the opening away from them', function () use ($invite) {
        [$group, $pat] = inviteGroup(owner: ['admin' => true]);
        $aunt = User::factory()->create(['first_name' => 'Aunt', 'last_name' => 'Edna']);
        $eddie = User::factory()->unverified()->create(['first_name' => 'Cousin', 'last_name' => 'Eddie']);
        $clark = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $clark->id]);
        $neighbor = User::factory()->create();

        Livewire::actingAs($pat)->test(ListUsers::class)
            ->selectTableRecords([$aunt->id, $eddie->id, $clark->id])
            ->mountAction($invite())
            ->assertMountedActionModalSee([
                '1 by email, 1 in the app only, 1 skipped',
                'Aunt Edna',
                'In the app only: address not confirmed',
                'Skipped: already in the group',
                route('bowl.group', ['code' => 'FAMILY22']),
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Invited 2 to Friends &amp; Family');

        expect(memberMails())->toHaveCount(1)
            ->and(memberMailTo($aunt)->getSubject())->toStartWith('Pat Summitt invited you to Friends & Family')
            ->and($eddie->notifications()->count())->toBe(1)
            ->and($clark->notifications()->count())->toBe(0)
            ->and($neighbor->notifications()->count())->toBe(0)
            ->and(MemberMessages::bowlInviteAudience()->pluck('id')->all())->toBe([$neighbor->id]);

        // Ticked again, nobody hears it twice.
        Livewire::actingAs($pat)->test(ListUsers::class)
            ->selectTableRecords([$aunt->id, $eddie->id])
            ->callAction($invite())
            ->assertNotified('Nobody new to invite');

        expect(memberMails())->toHaveCount(1);
    });

    it('offers only groups the admin started, and refuses a forged one', function () use ($invite) {
        [$group] = inviteGroup();
        $admin = User::factory()->create(['admin' => true]);
        $aunt = User::factory()->create();

        Livewire::actingAs($admin)->test(ListUsers::class)->assertActionHidden($invite());

        $own = Group::factory()->bowlGroup('Mine')->create(['code' => 'MINEMINE']);
        GroupMember::factory()->create(['group_id' => $own->id, 'user_id' => $admin->id, 'role' => GroupMember::COMMISSIONER]);

        Livewire::actingAs($admin)->test(ListUsers::class)
            ->selectTableRecords([$aunt->id])
            ->callAction($invite(), ['group' => $group->id]);

        expect(memberMails())->toBeEmpty()
            ->and($aunt->notifications()->count())->toBe(0);
    });

    it('says why when the command refuses', function () use ($invite) {
        [, $pat] = inviteGroup(owner: ['admin' => true]);
        $aunt = User::factory()->create();
        config(['cfb.bowl_open' => false]);

        Livewire::actingAs($pat)->test(ListUsers::class)
            ->selectTableRecords([$aunt->id])
            ->callAction($invite())
            ->assertNotified('Nothing sent');

        expect(memberMails())->toBeEmpty();
    });
});

describe('the general opening, after it', function () {
    it('reaches everybody who was not invited personally, and says who it skipped', function () {
        [$group] = inviteGroup();
        $aunt = User::factory()->create();
        $texted = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $texted->id]);
        $rest = User::factory()->count(2)->create();

        $this->artisan('pickem:group-invite', ['code' => 'FAMILY22', '--to' => $aunt->email])->assertSuccessful();
        Mail::mailer()->getSymfonyTransport()->flush();

        [, $dry] = memberCommand('pickem:bowl-invite', ['--dry' => true]);

        // The owner, the invited aunt, and somebody who came by the texted link.
        expect($dry)->toContain('Skipping 3 already invited to a private group, or in one.')
            ->and(strstr($dry, '+--', true))->toContain($aunt->email)->toContain($texted->email);

        $this->artisan('pickem:bowl-invite')->assertSuccessful();

        expect($rest->every(fn (User $user) => memberMailTo($user) !== null))->toBeTrue()
            ->and(memberMailTo($aunt))->toBeNull()
            ->and(memberMailTo($texted))->toBeNull()
            ->and($aunt->notifications()->where('type', BowlInvite::class)->exists())->toBeFalse();
    });

    it('does not treat a seat in the Challenge itself as an invitation', function () {
        bowlInviteOpen();
        [$house] = bowlHouse();
        $looked = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $looked->id]);

        expect(MemberMessages::bowlInviteAudience()->whereKey($looked->id)->exists())->toBeTrue();
    });

    it('can still be followed by a personal invite', function () {
        inviteGroup();
        $late = User::factory()->create();

        $this->artisan('pickem:bowl-invite')->assertSuccessful();
        $this->artisan('pickem:group-invite', ['code' => 'FAMILY22', '--to' => $late->email])->assertSuccessful();

        expect($late->notifications()->count())->toBe(2);
    });
});
