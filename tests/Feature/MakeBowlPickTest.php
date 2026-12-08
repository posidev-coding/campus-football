<?php

use App\Actions\MakeBowlPick;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\Game;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Models\Team;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\Contests\PickGrader;
use App\Support\Bowl;
use Illuminate\Auth\AuthenticationException;

/*
 * MakeBowlPick (bowl-pickem.md, slice 4): its own gates, MakePick untouched.
 * Signed in, seated in the house group, the entry counts under the
 * confirmation rule, slate published, both teams known, not kicked off, the
 * team is in the game. No handle, no XP, no wallet.
 */

/**
 * Somebody seated in the bowl house group, joined at `$joined`, confirmed or
 * not. No handle: a bowl player is never asked for one.
 */
function bowlPlayer(bool $confirmed = true, ?string $joined = null): User
{
    [$group] = bowlHouse();

    $user = User::factory()->create([
        'handle' => null,
        'email_verified_at' => $confirmed ? now() : null,
    ]);

    $seat = GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $user->id]);

    if ($joined !== null) {
        $seat->forceFill(['created_at' => $joined])->save();
    }

    return $user;
}

/** The first game on a fresh bowl slate. */
function bowlPickable(): SlateGame
{
    return bowlSlate([6])->games()->with('game')->first();
}

it('records a pick and seats an entry, with no handle and no wallet write', function () {
    $slateGame = bowlPickable();
    $user = bowlPlayer();

    $pick = app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->away_team_id);

    expect($pick->picked_team_id)->toBe($slateGame->game->away_team_id)
        ->and($pick->result)->toBeNull()
        ->and(SlateEntry::query()->where(['slate_id' => $slateGame->slate_id, 'user_id' => $user->id])->exists())->toBeTrue()
        ->and(WalletEntry::query()->where('user_id', $user->id)->exists())->toBeFalse();
});

it('changes a pick in place, never a second row', function () {
    $slateGame = bowlPickable();
    $user = bowlPlayer();

    app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->away_team_id);
    app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->home_team_id);

    expect(Pick::query()->where('user_id', $user->id)->sole()->picked_team_id)->toBe($slateGame->game->home_team_id)
        ->and(SlateEntry::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses a TBD game, and accepts the pick once both teams land', function () {
    $slateGame = bowlPickable();
    $slateGame->game->update(['away_team_id' => null]);
    $user = bowlPlayer();

    expect(fn () => app(MakeBowlPick::class)->handle($user, $slateGame->fresh(), $slateGame->game->home_team_id))
        ->toThrow(InvalidArgumentException::class, 'still waiting on a team');

    $arrived = Team::factory()->create()->id;
    $slateGame->game->update(['away_team_id' => $arrived]);

    expect(app(MakeBowlPick::class)->handle($user, $slateGame->fresh(), $arrived)->picked_team_id)->toBe($arrived);
});

it('locks at kickoff', function () {
    $slateGame = bowlPickable();
    $user = bowlPlayer();

    $this->travelTo($slateGame->game->kickoff_at);

    expect(fn () => app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->home_team_id))
        ->toThrow(PickLocked::class);
});

it('refuses nobody signed in, somebody not seated, and a team not in the game', function () {
    $slateGame = bowlPickable();

    expect(fn () => app(MakeBowlPick::class)->handle(null, $slateGame, $slateGame->game->home_team_id))
        ->toThrow(AuthenticationException::class)
        ->and(fn () => app(MakeBowlPick::class)->handle(User::factory()->create(), $slateGame, $slateGame->game->home_team_id))
        ->toThrow(NotGroupMember::class)
        ->and(fn () => app(MakeBowlPick::class)->handle(bowlPlayer(), $slateGame, Team::factory()->create()->id))
        ->toThrow(InvalidArgumentException::class, 'is not in game');
});

it('refuses an unpublished bowl slate and a weekly slate', function () {
    $slateGame = bowlPickable();
    $slateGame->slate->update(['status' => 'draft']);
    $user = bowlPlayer();

    expect(fn () => app(MakeBowlPick::class)->handle($user, $slateGame->fresh(), $slateGame->game->home_team_id))
        ->toThrow(InvalidArgumentException::class, 'not published');

    [$weekly] = pickemContestants();
    $weeklyGame = $weekly->games()->with('game')->first();

    expect(fn () => app(MakeBowlPick::class)->handle($user, $weeklyGame, $weeklyGame->game->home_team_id))
        ->toThrow(InvalidArgumentException::class, 'not the bowl slate');
});

it('keeps a pick private until kickoff', function () {
    $slateGame = bowlPickable();
    $mine = bowlPlayer();
    $theirs = bowlPlayer();

    app(MakeBowlPick::class)->handle($theirs, $slateGame, $slateGame->game->home_team_id);

    expect(Pick::query()->visibleTo($mine)->count())->toBe(0);

    $this->travelTo($slateGame->game->kickoff_at);

    expect(Pick::query()->visibleTo($mine)->count())->toBe(1);
});

describe('the confirmation rule', function () {
    /*
     * The four states, through the one predicate the pick action, the
     * boards and the reminders all ask (Bowl::entryCounts).
     */
    it('counts a confirmed entry', function () {
        $slateGame = bowlPickable();
        $user = bowlPlayer(confirmed: true, joined: now()->subDays(30)->toDateTimeString());

        expect(Bowl::entryCounts($user, GroupMember::query()->where('user_id', $user->id)->sole()))->toBeTrue()
            ->and(app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->home_team_id))->toBeInstanceOf(Pick::class);
    });

    it('counts an unconfirmed entry inside its seven days, picks and all', function () {
        $slateGame = bowlPickable();
        $user = bowlPlayer(confirmed: false, joined: now()->subDays(6)->toDateTimeString());

        expect(app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->home_team_id))->toBeInstanceOf(Pick::class);
    });

    it('stops counting an unconfirmed entry at the end of day seven, and refuses its picks', function () {
        $slateGame = bowlPickable();
        $user = bowlPlayer(confirmed: false, joined: now()->subDays(Bowl::CONFIRMATION_DAYS)->toDateTimeString());
        $seat = GroupMember::query()->where('user_id', $user->id)->sole();

        expect(Bowl::entryCounts($user, $seat))->toBeFalse()
            ->and(Bowl::entryCounts($user, $seat, now()->subSecond()))->toBeTrue()
            ->and(fn () => app(MakeBowlPick::class)->handle($user, $slateGame, $slateGame->game->home_team_id))
            ->toThrow(BowlEntryUnconfirmed::class);
    });

    it('restores the whole entry when the email is confirmed late', function () {
        $slate = bowlSlate([6, 6]);
        [$early, $later] = $slate->games()->with('game')->orderBy('position')->get()->all();
        $user = bowlPlayer(confirmed: false, joined: now()->toDateTimeString());

        // Picked inside the window...
        app(MakeBowlPick::class)->handle($user, $early, $early->game->home_team_id);

        // ...lapsed, and refused...
        $this->travelTo(now()->addDays(Bowl::CONFIRMATION_DAYS + 3));
        expect(fn () => app(MakeBowlPick::class)->handle($user, $later, $later->game->home_team_id))
            ->toThrow(BowlEntryUnconfirmed::class);

        // ...then confirmed: counts again, and the early pick is still there
        // and still grades. Nothing voided, nothing written for them.
        $user->forceFill(['email_verified_at' => now()])->save();

        expect(app(MakeBowlPick::class)->handle($user, $later, $later->game->home_team_id))->toBeInstanceOf(Pick::class);

        $early->game->update(['home_score' => 21, 'away_score' => 3, 'status' => 'post', 'completed' => true, 'kickoff_at' => now()->subHours(4)]);
        app(PickGrader::class)->gradeSlateGame($early->fresh(), $early->game->fresh());

        expect(Pick::query()->where(['user_id' => $user->id, 'slate_game_id' => $early->id])->sole()->points)->toBe(2)
            ->and(Pick::query()->where('user_id', $user->id)->count())->toBe(2);
    });

    it('counts no entry for somebody who was never seated', function () {
        expect(Bowl::entryCounts(User::factory()->create(), null))->toBeFalse();
    });
});
