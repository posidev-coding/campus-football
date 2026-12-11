<?php

use App\Actions\BuildBowlSlate;
use App\Actions\CreateBowlGroup;
use App\Actions\JoinBowl;
use App\Actions\SpawnPublicContest;
use App\Enums\ContestMode;
use App\Exceptions\BowlNotOpen;
use App\Models\Contest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Cadence;
use App\Support\PickemPulse;
use App\Support\Seats;
use Livewire\Livewire;

/*
 * BOWL GROUPS (bowl-pickem.md, slice 5). The house and a Bowl Group share
 * the kind `bowl`; the house is the one that OWNS the Bowl contest, and that
 * answer has one name — Group::scopeBowlHouse / Bowl::house(). A Bowl Group
 * has no contest; its board is the house slate filtered to its members.
 */

/** The bowl pick'em open: a published house slate, postseason in view, BOWL_OPEN on. */
function openBowl(): Slate
{
    $slate = bowlSlate([6]);

    test()->travelTo('2026-12-20 12:00:00');
    config(['cfb.bowl_open' => true]);

    expect(Bowl::isOpen())->toBeTrue();

    return $slate;
}

/** A user with a house seat, an entry and one graded pick worth `$points`. */
function bowlEntrant(Slate $slate, int $points, array $attributes = []): User
{
    [$house] = bowlHouse();
    $user = User::factory()->create($attributes);
    GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);
    SlateEntry::query()->create(['slate_id' => $slate->id, 'user_id' => $user->id]);

    $slateGame = $slate->games()->with('game')->first();
    Pick::query()->create([
        'slate_game_id' => $slateGame->id,
        'user_id' => $user->id,
        'picked_team_id' => $slateGame->game->home_team_id,
        'result' => $points > 0 ? Pick::WIN : Pick::LOSS,
        'points' => $points,
    ]);

    return $user;
}

describe('the house has one name', function () {
    it('finds the house, not a Bowl Group created before it was looked up', function () {
        bowlPostseason();

        // The Bowl Group is the OLDER bowl-kind row, so anything that finds
        // the house by kind and takes the first row takes the wrong one.
        $bowlGroup = Group::factory()->bowlGroup()->create();

        [$house, $contest] = bowlHouse();

        expect($house->id)->not->toBe($bowlGroup->id)
            ->and($contest->group_id)->toBe($house->id)
            ->and(Bowl::house()?->id)->toBe($house->id)
            ->and(Group::query()->bowlHouse(2026)->pluck('id')->all())->toBe([$house->id])
            ->and(Group::query()->bowlGroups()->pluck('id')->all())->toBe([$bowlGroup->id])
            ->and($house->isBowlHouse())->toBeTrue()
            ->and($bowlGroup->isBowlHouse())->toBeFalse()
            ->and($bowlGroup->isBowl())->toBeTrue();
    });

    it('lets the slate builder see the house past an older Bowl Group', function () {
        Group::factory()->bowlGroup()->create();
        $slate = bowlSlate([6]);

        expect(app(BuildBowlSlate::class)->slateExists())->toBeTrue()
            ->and(Bowl::houseSlate()?->id)->toBe($slate->id);
    });

    it('has no house before one owns a Bowl contest', function () {
        bowlPostseason();
        Group::factory()->bowlGroup()->create();
        Group::factory()->bowl()->create();

        expect(Bowl::house())->toBeNull();
    });
});

describe('a bowl seat is never a weekly group', function () {
    it('leaves bowl seats out of Seats, so the switcher and My Picks never file one as private', function () {
        [$house] = bowlHouse();
        $bowlGroup = Group::factory()->bowlGroup()->create();
        $private = Group::factory()->create();
        $user = User::factory()->create();

        foreach ([$house, $bowlGroup, $private] as $group) {
            GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);
        }

        $seats = Seats::for($user);

        expect($seats->groups->pluck('id')->all())->toBe([$private->id])
            ->and($seats->privateGroups()->pluck('id')->all())->toBe([$private->id]);
    });

    it('gives a bowl-only member no weekly seats and no My Picks card', function () {
        config(['cfb.pickem_open' => true]);
        $bowlGroup = Group::factory()->bowlGroup()->create();
        $user = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $bowlGroup->id, 'user_id' => $user->id]);

        expect(Seats::for($user)->hasSeats())->toBeFalse();

        $this->actingAs($user)->get(route('pickem.home'))
            ->assertOk()
            ->assertDontSeeHtml('wire:key="play-'.$bowlGroup->id.'"');
    });

    it('still shows a bowl-only member the way into a weekly room', function () {
        // Rung 8 of the ladder is for a reader with no WEEKLY seat. A bowl
        // seat is not one, so it must not silence the door to open rooms.
        config(['cfb.pickem_open' => true]);
        [$house] = bowlHouse();
        $member = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $member->id, 'role' => GroupMember::COMMISSIONER]);

        Cadence::flush();
        [$season, $week] = pickemSeasonWeek();

        foreach (range(1, 16) as $i) {
            $game = pickemGame($season, $week);
            pickemOdd($game);
            $game->predictor()->create(['matchup_quality' => 95 - $i]);
        }

        app(SpawnPublicContest::class)->handle(ContestMode::Classic, $week);
        PickemPulse::flush();

        expect(PickemPulse::nudge($member)['key'] ?? null)->toBe('picks.next.join')
            ->and(PickemPulse::cards($member))->toBeEmpty();
    });

    it('sends a Bowl Group member from the clubhouse to the bowl screen', function () {
        $bowlGroup = Group::factory()->bowlGroup()->create();
        $user = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $bowlGroup->id, 'user_id' => $user->id]);

        Livewire::actingAs($user)->test('group', ['group' => $bowlGroup])
            ->assertRedirect(route('bowl.group', ['code' => $bowlGroup->code]));
    });

    it('sends a house member from the clubhouse to /bowl', function () {
        [$house] = bowlHouse();
        $user = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

        Livewire::actingAs($user)->test('group', ['group' => $house])
            ->assertRedirect(route('bowl'));
    });

    it('never tells a stranger a Bowl Group\'s code: they get the 403 first', function () {
        $bowlGroup = Group::factory()->bowlGroup()->create();

        Livewire::actingAs(User::factory()->create())->test('group', ['group' => $bowlGroup])
            ->assertForbidden();
    });
});

describe('JoinBowl', function () {
    it('seats a person in the house and the Bowl Group, once', function () {
        openBowl();
        [$house] = bowlHouse();
        $bowlGroup = Group::factory()->bowlGroup()->create();
        $user = User::factory()->create();

        $seat = app(JoinBowl::class)->handle($user, $bowlGroup);
        $this->travel(2)->days();
        app(JoinBowl::class)->handle($user, $bowlGroup);

        expect($seat->group_id)->toBe($house->id)
            ->and(GroupMember::query()->where('user_id', $user->id)->pluck('group_id')->sort()->values()->all())
            ->toBe(collect([$house->id, $bowlGroup->id])->sort()->values()->all())
            // A re-join never restarts the confirmation clock.
            ->and($seat->fresh()->created_at->equalTo($seat->created_at))->toBeTrue();
    });

    it('seats a person in two Bowl Groups with one house seat', function () {
        openBowl();
        [$house] = bowlHouse();
        $user = User::factory()->create();

        app(JoinBowl::class)->handle($user, Group::factory()->bowlGroup('One')->create());
        app(JoinBowl::class)->handle($user, Group::factory()->bowlGroup('Two')->create());

        expect(GroupMember::query()->where(['group_id' => $house->id, 'user_id' => $user->id])->count())->toBe(1);
    });

    it('never seats anybody in a weekly group', function (string $kind) {
        openBowl();
        $weekly = Group::factory()->create(['kind' => $kind]);
        $user = User::factory()->create();

        expect(fn () => app(JoinBowl::class)->handle($user, $weekly))->toThrow(InvalidArgumentException::class);

        expect(GroupMember::query()->where('user_id', $user->id)->exists())->toBeFalse();
    })->with([Group::KIND_PRIVATE, Group::KIND_LOBBY]);

    it('seats nobody while the bowl pick\'em is not open, unless they are an admin', function () {
        bowlSlate([6]);
        $user = User::factory()->create();

        expect(fn () => app(JoinBowl::class)->handle($user))->toThrow(BowlNotOpen::class);
        expect(GroupMember::query()->where('user_id', $user->id)->exists())->toBeFalse();

        $admin = User::factory()->create(['admin' => true]);
        app(JoinBowl::class)->handle($admin);

        expect(Bowl::seatOf($admin))->not->toBeNull();
    });
});

describe('CreateBowlGroup', function () {
    it('needs only a name, and seats its creator in it and the house', function () {
        openBowl();
        [$house] = bowlHouse();
        $user = User::factory()->create();

        $group = app(CreateBowlGroup::class)->handle($user, '  UT Work  ');

        expect($group->name)->toBe('UT Work')
            ->and($group->kind)->toBe(Group::KIND_BOWL)
            ->and($group->code)->toMatch('/^[A-Z0-9]{8}$/')
            ->and(Contest::query()->where('group_id', $group->id)->exists())->toBeFalse()
            ->and($group->isBowlHouse())->toBeFalse()
            ->and(GroupMember::query()->where(['group_id' => $group->id, 'user_id' => $user->id])->value('role'))->toBe(GroupMember::COMMISSIONER)
            ->and(Bowl::seatOf($user, $house))->not->toBeNull()
            // Creating a group never confuses the one name.
            ->and(Bowl::house()->id)->toBe($house->id);
    });

    it('refuses a player before opening and lets an admin start one', function () {
        bowlSlate([6]);

        expect(fn () => app(CreateBowlGroup::class)->handle(User::factory()->create(), 'Friends & Family'))
            ->toThrow(BowlNotOpen::class);
        expect(Group::query()->bowlGroups()->exists())->toBeFalse();

        $group = app(CreateBowlGroup::class)->handle(User::factory()->create(['admin' => true]), 'Friends & Family');

        expect(Group::query()->bowlGroups()->pluck('id')->all())->toBe([$group->id]);
    });

    it('refuses an empty or over-long name', function (string $name) {
        openBowl();

        expect(fn () => app(CreateBowlGroup::class)->handle(User::factory()->create(), $name))
            ->toThrow(InvalidArgumentException::class);
    })->with(['   ', str_repeat('x', CreateBowlGroup::MAX_NAME + 1)]);

    it('starts a group from the screen and lands on its link', function () {
        openBowl();
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)->test('bowl')
            ->set('groupName', 'Friends & Family')
            ->call('createGroup');

        $group = Group::query()->bowlGroups()->sole();

        // Slice 6: it lands on the Groups tab, where the new group's link is.
        $component->assertRedirect(route('bowl.group', ['code' => $group->code, 'view' => 'groups']));
    });
});

describe('a Bowl Group\'s board', function () {
    it('shows only its members; the overall shows everybody whose entry counts', function () {
        $slate = openBowl();
        $bowlGroup = Group::factory()->bowlGroup()->create();

        $alice = bowlEntrant($slate, 4);
        $bob = bowlEntrant($slate, 2);
        $carol = bowlEntrant($slate, 6);

        foreach ([$alice, $bob] as $member) {
            GroupMember::factory()->create(['group_id' => $bowlGroup->id, 'user_id' => $member->id]);
        }

        $group = BowlBoard::rows($slate, $bowlGroup);
        $overall = BowlBoard::rows($slate);

        expect($group->map(fn ($row) => $row['user']->id)->all())->toBe([$alice->id, $bob->id])
            ->and($group->pluck('points')->all())->toBe([4, 2])
            ->and($group->pluck('rank')->all())->toBe([1, 2])
            ->and($group->first()['correct'])->toBe(1)
            ->and($group->first()['played'])->toBe(1)
            ->and($overall->map(fn ($row) => $row['user']->id)->all())->toBe([$carol->id, $alice->id, $bob->id]);
    });

    it('keeps an unconfirmed entry inside its window, marked, and drops it past the window', function () {
        $slate = openBowl();

        $late = bowlEntrant($slate, 2, ['email_verified_at' => null]);

        $row = BowlBoard::rows($slate)->sole();

        expect($row['user']->id)->toBe($late->id)
            ->and($row['confirmed'])->toBeFalse();

        $this->travel(Bowl::CONFIRMATION_DAYS + 1)->days();

        expect(BowlBoard::rows($slate))->toBeEmpty();
    });

    it('is empty for a group whose members have not picked', function () {
        $slate = openBowl();
        $bowlGroup = Group::factory()->bowlGroup()->create();
        bowlEntrant($slate, 2);

        expect(BowlBoard::rows($slate, $bowlGroup))->toBeEmpty();
    });
});
