<?php

use App\Filament\Pages\BowlPickem;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Widgets\Bowl\BowlGroups;
use App\Filament\Widgets\Bowl\BowlJoins;
use App\Filament\Widgets\Bowl\BowlPicksByDay;
use App\Filament\Widgets\Bowl\BowlTotals;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\MemberMessage;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\User;
use App\Support\BowlStatus;
use App\Support\MemberMessages;
use Livewire\Livewire;

/*
 * The admin page that says whether Bowl Pick'em is working: who joined,
 * confirmed and picked, and who to nudge.
 *
 * The invariant: the list roots in ACCOUNTS. Somebody who never joined has
 * no seat, and somebody who joined and stopped has no entry and no picks.
 * Those two are who the page is for, so neither may fall off it.
 *
 * The clock reads Sunday Dec 13, 7:00am ET. Four games, one a day from
 * Tuesday Dec 15.
 */

beforeEach(function () {
    $this->slate = bowlScreen([6, 6, 4, 6]);
    $this->admin = pickemAdmin();
    $this->actingAs($this->admin);
});

function statusPick(User $user, Slate $slate, int ...$games): User
{
    foreach ($games as $index) {
        Pick::factory()->create([
            'slate_game_id' => $slate->games[$index]->id,
            'user_id' => $user->id,
            'picked_team_id' => $slate->games[$index]->game->home_team_id,
        ]);
    }

    return $user;
}

it('keeps everybody but an admin out', function () {
    $this->get(BowlPickem::getUrl())->assertOk();

    $this->actingAs(User::factory()->create())->get(BowlPickem::getUrl())->assertForbidden();
});

it('lists every account, the people to nudge first', function () {
    $this->admin->update(['last_name' => 'Zeier']);
    $picking = statusPick(bowlScreenPlayer(), $this->slate, 0, 1);
    $stopped = bowlScreenPlayer();

    // Joined with no picks, then never joined, then whoever is picking.
    Livewire::test(BowlPickem::class)
        ->assertCanSeeTableRecords([$stopped, $this->admin, $picking], inOrder: true)
        ->assertTableColumnStateSet('standing', 'No picks yet', $stopped)
        ->assertTableColumnStateSet('standing', 'Not joined', $this->admin)
        ->assertTableColumnStateSet('standing', 'Picking', $picking)
        ->assertTableColumnStateSet('picks_made', 2, $picking)
        ->assertSee('4 games to pick')
        ->assertSee(UserResource::getUrl('view', ['record' => $stopped]));
});

it('counts bowl picks only, never a weekly one', function () {
    $player = bowlScreenPlayer();
    [, , $contest] = pickemContest();
    statusPick($player, pickemDraftSlate($contest)->load('games.game'), 0);

    Livewire::test(BowlPickem::class)->assertTableColumnStateSet('picks_made', 0, $player);
});

it('does not take a seat in a private group for having joined', function () {
    $group = Group::factory()->bowl()->create();
    $person = User::factory()->create();
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $person->id]);

    expect(BowlStatus::people()->find($person->id)->joined_at)->toBeNull();
});

it('narrows to the people each question is about', function (string $to, array $expected) {
    $people = [
        'never' => $this->admin,
        'stopped' => bowlScreenPlayer(),
        'picking' => statusPick(bowlScreenPlayer(), $this->slate, 0),
        'unconfirmed' => statusPick(bowlScreenPlayer(['email_verified_at' => null], '2026-12-12 12:00:00'), $this->slate, 0),
        // Unconfirmed and never joined: nothing of theirs is at stake here.
        'stranger' => User::factory()->unverified()->create(),
    ];

    Livewire::test(BowlPickem::class)
        ->filterTable('show', $to)
        ->assertCanSeeTableRecords(collect($people)->only($expected))
        ->assertCanNotSeeTableRecords(collect($people)->except($expected));
})->with([
    'not joined' => [BowlStatus::NOT_JOINED, ['never', 'stranger']],
    'joined, no picks' => [BowlStatus::NO_PICKS, ['stopped']],
    'picking' => [BowlStatus::PICKING, ['picking', 'unconfirmed']],
    'email not confirmed' => [BowlStatus::UNCONFIRMED, ['unconfirmed']],
]);

it('opens on the people a total counted', function () {
    $stopped = bowlScreenPlayer(['last_name' => 'Holdsclaw']);
    statusPick(bowlScreenPlayer(['last_name' => 'Catchings']), $this->slate, 0);

    Livewire::test(BowlTotals::class)->assertSeeHtml(e(BowlPickem::showing(BowlStatus::NO_PICKS)));

    $this->get(BowlPickem::showing(BowlStatus::NO_PICKS))
        ->assertOk()->assertSee($stopped->name)->assertDontSee('Catchings');
});

it('finds somebody by name or email', function () {
    $pat = bowlScreenPlayer(['first_name' => 'Pat', 'last_name' => 'Summitt', 'email' => 'lady@example.com']);

    Livewire::test(BowlPickem::class)
        ->searchTable('Summitt')->assertCanSeeTableRecords([$pat])->assertCanNotSeeTableRecords([$this->admin])
        ->searchTable('lady@')->assertCanSeeTableRecords([$pat])->assertCanNotSeeTableRecords([$this->admin]);
});

it('says when an unconfirmed entry comes off the standings, and when it already has', function () {
    $inside = bowlScreenPlayer(['email_verified_at' => null], '2026-12-13 12:00:00');
    $past = bowlScreenPlayer(['email_verified_at' => null], '2026-12-06 11:00:00');
    $confirmed = bowlScreenPlayer();

    Livewire::test(BowlPickem::class)
        ->assertTableColumnHasDescription('standing', 'Must confirm email by Dec 20', $inside)
        ->assertTableColumnHasDescription('standing', 'Email not confirmed, off the standings', $past)
        ->assertTableColumnHasDescription('standing', null, $confirmed)
        ->assertTableColumnHasDescription('standing', null, $this->admin);
});

it('says whether somebody who has not joined was invited', function () {
    $invited = User::factory()->create();
    $personally = User::factory()->create();
    foreach ([[$invited, MemberMessages::BOWL_INVITE], [$personally, MemberMessages::BOWL_GROUP_INVITE]] as [$user, $message]) {
        MemberMessage::factory()->create(['user_id' => $user->id, 'message' => MemberMessages::key($message), 'created_at' => '2026-12-13 04:00:00']);
    }

    // 04:00 UTC on the 13th is the evening of the 12th in the league's day.
    Livewire::test(BowlPickem::class)
        ->assertTableColumnHasDescription('name', 'Invited Dec 12', $invited)
        ->assertTableColumnHasDescription('name', 'Invited Dec 12', $personally)
        ->assertTableColumnHasDescription('name', 'Not invited', $this->admin);
});

it('adds the bowl up', function () {
    statusPick(bowlScreenPlayer(), $this->slate, 0, 1);
    bowlScreenPlayer();
    bowlScreenPlayer(['email_verified_at' => null], '2026-12-06 11:00:00');

    expect(BowlStatus::totals())->toBe([
        'accounts' => 4, 'joined' => 3, 'picked' => 1, 'regulars' => 0, 'idle' => 2, 'unconfirmed' => 1, 'lapsed' => 1,
    ]);

    Livewire::test(BowlTotals::class)->assertSee('of 4 accounts')->assertSee('1 off the standings');
});

it('counts people and picks on each game day', function () {
    statusPick(bowlScreenPlayer(), $this->slate, 0, 1);
    statusPick(bowlScreenPlayer(), $this->slate, 0);
    // A game whose teams are not known cannot be picked, so it has no row.
    $this->slate->games[3]->game->update(['home_team_id' => null]);

    expect(BowlStatus::picksByGameDay())->toBe([
        ['day' => 'Tue, Dec 15', 'games' => 1, 'people' => 2, 'picks' => 2],
        ['day' => 'Wed, Dec 16', 'games' => 1, 'people' => 1, 'picks' => 1],
        ['day' => 'Thu, Dec 17', 'games' => 1, 'people' => 0, 'picks' => 0],
    ])->and(BowlStatus::gameCount())->toBe(3);

    Livewire::test(BowlPicksByDay::class)->loadTable()->assertSee('Tue, Dec 15');
});

it('tells an account the bowl brought in from a member who joined', function () {
    $member = bowlScreenPlayer(['created_at' => '2026-09-01 12:00:00'], '2026-12-13 12:00:00');
    bowlScreenPlayer(['created_at' => '2026-12-13 12:00:00'], '2026-12-13 12:00:00');
    bowlScreenPlayer(['created_at' => '2026-12-13 12:00:00', 'email_verified_at' => null], '2026-12-13 12:00:01');
    // Late on the 12th in the league's day, though already the 13th in UTC.
    bowlScreenPlayer(['created_at' => '2026-09-01 12:00:00'], '2026-12-13 03:00:00');

    expect(BowlStatus::joinsByDay())->toBe([
        ['day' => 'Sun, Dec 13', 'joined' => 3, 'new' => 2, 'confirmed' => 1],
        ['day' => 'Sat, Dec 12', 'joined' => 1, 'new' => 0, 'confirmed' => 0],
    ]);

    Livewire::test(BowlJoins::class)->loadTable()->assertSee('Sat, Dec 12');
});

it('sizes each private group and leaves the house out', function () {
    $picking = statusPick(bowlScreenPlayer(), $this->slate, 0);
    $group = Group::factory()->bowl()->create(['name' => 'Griswold Bowl']);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $this->admin->id, 'role' => GroupMember::COMMISSIONER]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $picking->id]);

    expect(BowlStatus::groups())->toBe([
        ['name' => 'Griswold Bowl', 'owner' => $this->admin->name, 'members' => 2, 'picked' => 1],
    ]);

    Livewire::test(BowlGroups::class)->loadTable()->assertSee('Griswold Bowl');
});

it('opens with nothing built yet', function () {
    Slate::query()->delete();
    Group::query()->delete();

    $this->get(BowlPickem::getUrl())->assertOk();

    expect(BowlStatus::totals()['joined'])->toBe(0)
        ->and(BowlStatus::picksByGameDay())->toBe([])
        ->and(BowlStatus::joinsByDay())->toBe([]);
});
