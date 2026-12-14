<?php

use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\User;
use App\Services\CfbCalendar;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

/*
 * THE WALL (bowl-pickem.md, slice 4): a published bowl slate — no Saturday,
 * games on weekdays, kicking inside every reminder window — run through
 * every pickem:* command, and not one of them touches it or throws.
 *
 * Grading is the one thing that SHOULD reach it, and does: the settle
 * sweep's rescue regrades a bowl that went final without its event, the
 * same as any Saturday game. Everything that acts on a slate as a weekly
 * card — remind, settle, announce, publish, the lobby, a merge — leaves it
 * alone.
 *
 * Run twice: with CfbCalendar::postseasonInView() on, which is how it will
 * run all bowl season, and with it OFF, so the proof is the wall itself and
 * not the gate that happens to stand in front of it (the weekly sweeps come
 * back to life the day after the title game, while the bowl slate is still
 * waiting to be settled).
 */

/**
 * A published bowl slate with two seated members — one has picked, one owes
 * picks — an earlier bowl already final, and the next one kicking in an
 * hour: inside the reminder's 24-hour wave and its 90-minute last call.
 *
 * @return array{0: Slate, 1: Group}
 */
function bowlWalled(string $now): array
{
    $slate = bowlSlate([6, 5, 1]);
    [$group] = bowlHouse();
    [$done, $next, $title] = $slate->games()->with('game')->orderBy('position')->get()->all();

    $picker = User::factory()->create();
    $owes = User::factory()->create();
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $picker->id]);
    GroupMember::factory()->create(['group_id' => $group->id, 'user_id' => $owes->id]);

    test()->travelTo($now);

    $done->game->update([
        'kickoff_at' => now()->subHours(5), 'status' => 'post', 'completed' => true,
        'home_score' => 10, 'away_score' => 27,
    ]);
    // Its line has closed (pickem:bowl-close runs every five minutes), so
    // the Undercard's upset bonus is there for whoever grades it next.
    bowlClosed($done);
    $next->game->update(['kickoff_at' => now()->addHour()]);
    $title->game->update(['kickoff_at' => now()->addDays(20), 'home_team_id' => null, 'away_team_id' => null]);

    // Picked BEFORE it was graded: the rescue pass is what grades it.
    Pick::factory()->create([
        'slate_game_id' => $done->id, 'user_id' => $picker->id, 'picked_team_id' => $done->game->away_team_id,
    ]);

    return [$slate->fresh(), $group];
}

/**
 * Every pickem:* command, each asked the way the schedule or an operator
 * asks it. Returns each one's exit code; an exception fails the test where
 * it is thrown.
 *
 * @return array<string, int>
 */
function runEveryPickemCommand(Slate $slate, Group $house): array
{
    $private = Group::factory()->create();

    $commands = [
        'pickem:publish-slates' => [],
        'pickem:open-lobbies' => [],
        'pickem:remind' => [],
        'pickem:remind --dry' => ['--dry' => true],
        'pickem:settle' => [],
        'pickem:preflight' => [],
        'pickem:announce' => ['--slate' => $slate->id],
        'pickem:merge-groups' => [
            'into' => $house->code, '--from' => [$private->code], '--mode' => 'keep', '--ledger' => 'keep', '--dry' => true,
        ],
        // The two member messages (slice 7), asked the way an operator asks
        // first. Neither reads a slate as a weekly card; the thank-you's
        // audience is picks on WEEKLY slates, so a bowl pick is not one.
        'pickem:season-wrap' => ['--dry' => true],
        'pickem:bowl-invite' => ['--dry' => true],
        'pickem:group-invite' => ['code' => 'NOSUCH99', '--dry' => true],
        // The bowl's own reminders (slice 8) read the slate and stamp nothing
        // on it: their once-only is the member_messages ledger.
        'pickem:bowl-remind' => ['--dry' => true],
        'pickem:bowl-nudge' => ['--dry' => true],
    ];

    $codes = [];

    foreach ($commands as $label => $arguments) {
        $codes[$label] = Artisan::call(strtok($label, ' '), $arguments);
    }

    return $codes;
}

/** Every pickem:* command the app registers — so a new one cannot slip past the list above. */
function registeredPickemCommands(): array
{
    return collect(Artisan::all())->keys()->filter(fn (string $name) => str_starts_with($name, 'pickem:'))->sort()->values()->all();
}

it('names every pickem command the wall runs', function () {
    // pickem:bowl-slate and pickem:bowl-close are the bowl's own builder and
    // its closing-line sweep, not weekly readers; they are covered by
    // BowlSlateCommandTest and BowlClosingLineTest and deliberately not run
    // here.
    expect(registeredPickemCommands())->toBe([
        'pickem:announce',
        'pickem:bowl-close',
        'pickem:bowl-invite',
        'pickem:bowl-nudge',
        'pickem:bowl-remind',
        'pickem:bowl-slate',
        'pickem:group-invite',
        'pickem:merge-groups',
        'pickem:open-lobbies',
        'pickem:preflight',
        'pickem:publish-slates',
        'pickem:remind',
        'pickem:season-wrap',
        'pickem:settle',
    ]);
});

it('leaves a published bowl slate alone through every pickem command', function (string $now, bool $inView) {
    Notification::fake();

    [$slate, $house] = bowlWalled($now);
    expect(app(CfbCalendar::class)->postseasonInView())->toBe($inView);

    /*
     * A Saturday the weekly sweeps can really act on: sixteen lined games
     * on the week-1 card. In the regular-season case the deadline sweep and
     * the lobby run for real, so a bowl contest in their path would be
     * walked — and isolation would only log it, which is why the log is
     * watched below rather than trusting the slate count alone.
     */
    [$season, $week] = pickemSeasonWeek();
    foreach (range(1, 16) as $i) {
        pickemOdd(pickemGame($season, $week), ['spread' => -6.5]);
    }

    Log::spy();

    $codes = runEveryPickemCommand($slate, $house);

    $after = $slate->fresh();

    // Nothing created in the bowl contest, nothing stamped, nothing settled,
    // nothing sent. (In the regular-season case the lobby opens its weekly
    // rooms, as it should — that is the sweep working, not the wall failing.)
    expect(Slate::query()->where('contest_id', $slate->contest_id)->pluck('id')->all())->toBe([$slate->id])
        ->and(Slate::query()->whereNull('saturday')->pluck('id')->all())->toBe([$slate->id])
        ->and($house->contests()->count())->toBe(1)
        ->and($after->saturday)->toBeNull()
        ->and($after->status)->toBe(Slate::PUBLISHED)
        ->and($after->settled_at)->toBeNull()
        ->and($after->picks_reminded_at)->toBeNull()
        ->and($after->last_call_sent_at)->toBeNull()
        ->and($after->results_announced_at)->toBeNull()
        ->and($after->exhibition)->toBeFalse();

    Notification::assertNothingSent();

    // No sweep tried the bowl contest and swallowed the failure.
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');

    // The two operator commands refuse it by name rather than acting on it.
    expect($codes['pickem:announce'])->toBe(1)
        ->and($codes['pickem:merge-groups'])->toBe(1);

    // Grading is the one thing that reaches it: the rescue graded the final,
    // upset bonus and all. This is also the backstop CloseBowlLine leans on
    // when its own regrade is dropped by the job's unique lock.
    $graded = Pick::query()->whereHas('slateGame', fn ($q) => $q->where('slate_id', $slate->id))->sole();
    expect($graded->result)->toBe(Pick::WIN)
        ->and($graded->points)->toBe(3);
})->with([
    'the gate on — Tuesday of bowl week' => ['2026-12-15 21:30:00', true],
    'the gate off — after the title game' => ['2027-02-02 21:30:00', false],
    'the gate off — a regular-season Thursday past the deadline' => ['2026-09-03 17:00:00', false],
]);

it('says why announce refuses the bowl slate', function () {
    [$slate] = bowlWalled('2026-12-15 21:30:00');

    $this->artisan('pickem:announce', ['--slate' => $slate->id])
        ->expectsOutputToContain('is the bowl slate')
        ->assertFailed();
});

it('refuses to merge the bowl house group', function () {
    [, $house] = bowlWalled('2026-12-15 21:30:00');
    $private = Group::factory()->create();

    $this->artisan('pickem:merge-groups', [
        'into' => $private->code, '--from' => [$house->code], '--mode' => 'keep', '--ledger' => 'keep', '--dry' => true,
    ])->expectsOutputToContain('is a Bowl Pick\'em group')->assertFailed();
});

it('still settles a weekly slate on the same settle pass', function () {
    // The control for the skip: a Saturday card past its official final.
    [$slate] = pickemContestants();
    bowlWalled('2026-09-14 12:00:00');

    foreach (range(1, $slate->games()->count()) as $position) {
        pickemScore($slate, $position, 21, 10, final: true);
    }

    $this->artisan('pickem:settle')->assertSuccessful();

    expect($slate->fresh()->status)->toBe(Slate::SETTLED);
});
