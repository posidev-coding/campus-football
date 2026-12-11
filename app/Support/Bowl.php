<?php

namespace App\Support;

use App\Enums\ContestMode;
use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Slate;
use App\Models\User;
use App\Services\CfbCalendar;
use Carbon\CarbonInterface;

/**
 * Whether the bowl pick'em is the Picks tab right now: the one answer the
 * pick'em doors (/picks, /lobby) and the clubhouse's bowl card all ask, so
 * they can never disagree about which game is being played.
 *
 * TWO halves, and both are required. `cfb.bowl_open` (BOWL_OPEN) is the
 * launch switch — a plain config value read directly, never Pennant, so a
 * guest and a member always get the same answer (.ai/rules/partials.md is
 * what goes wrong when a guest's answer rides a persisted flag). The
 * calendar half is CfbCalendar::postseasonInView(), the SAME gate that
 * takes the weekly sweeps dark — never phase() alone and never a date,
 * because phase() reads Regular through Army–Navy week and two gates would
 * disagree until the Sunday the bowl pick'em opens.
 *
 * The config is asked first on purpose: with the switch off — every day of
 * the regular season — the doors spend no query on the calendar.
 */
class Bowl
{
    /**
     * Where the bowl pick'em lives: the `bowl` route. Kept as a path for the
     * pick'em doors' redirects, which nothing sends anybody through until
     * BOWL_OPEN is set; BowlDoorTest pins it equal to route('bowl').
     */
    public const PATH = '/bowl';

    /**
     * The confirmation window: a bowl entry counts while its email is
     * unconfirmed for this many days after its holder joined the bowl
     * pick'em. One constant, never scattered (bowl-pickem.md, "The
     * confirmation rule") — the nudge on day 6, off the boards on day 7,
     * the account's own warning on day 11 and its deletion on day 14 all sit
     * around it.
     */
    public const CONFIRMATION_DAYS = 7;

    public static function isOpen(): bool
    {
        return config('cfb.bowl_open') === true
            && app(CfbCalendar::class)->postseasonInView();
    }

    /**
     * Whether this reader gets the real bowl pick'em: everybody once it is
     * open, and a signed-in ADMIN before that, so the founder can start his
     * Bowl Groups and rehearse with BOWL_OPEN off. A guest and every other
     * member get the "not open yet" page, and nothing behind it writes.
     */
    public static function availableTo(?User $user): bool
    {
        return self::isOpen() || ($user?->isAdmin() ?? false);
    }

    /**
     * THE BOWL HOUSE: the group that owns this season's Bowl contest
     * (Contest::scopeBowlHouse), or null before pickem:bowl-slate --force
     * has made it. The one name for the one answer — never find it by kind
     * alone, because a Bowl Group shares the kind.
     */
    public static function house(): ?Group
    {
        return Group::query()
            ->bowlHouse(app(CfbCalendar::class)->currentYear())
            ->orderBy('id')
            ->first();
    }

    /**
     * The person's seat in the bowl house — the membership whose created_at
     * starts their confirmation window — or null when there is no house or
     * they hold no seat in it.
     */
    public static function seatOf(User $user, ?Group $house = null): ?GroupMember
    {
        $house ??= self::house();

        return $house === null ? null : GroupMember::query()
            ->where('group_id', $house->id)
            ->where('user_id', $user->id)
            ->first();
    }

    /**
     * Where an unasked confirmation link for this account lands: /bowl for
     * somebody seated in the bowl house — the bowl door's own accounts —
     * and Home for everybody else. Home opens onboarding and the team
     * picker, which are on no bowl path (bowl-pickem.md, "Not building").
     *
     * Every landing after a confirmation asks this, so no two tabs can
     * disagree: the mailed sign-in link (VerifyEmailNotification,
     * VerificationReminderNotification), VerifyEmailController::landing()
     * for an account with a password, the /verified off-ramp's two exits,
     * and the notice screen for the tab that WAITED (auth/verify-email).
     * An intended URL still wins wherever it won before.
     */
    public static function confirmationLanding(User $user): SignInDestination
    {
        return self::seatOf($user) === null ? SignInDestination::Home : SignInDestination::Bowl;
    }

    /** The house's one slate, or null while there is no house or no slate. */
    public static function houseSlate(?Group $house = null): ?Slate
    {
        $house ??= self::house();

        return $house === null ? null : Slate::query()
            ->whereHas('contest', fn ($contest) => $contest->where('group_id', $house->id)->where('mode', ContestMode::Bowl))
            ->orderBy('id')
            ->first();
    }

    /**
     * Does this person's bowl entry count right now? THE one question, asked
     * by the pick action, every board and the reminder audience alike, so
     * the three can never disagree.
     *
     * Four states. Confirmed — counts, whenever it happened, and a late
     * confirmation restores the whole entry (the founder's call, 2026-12-08:
     * nothing voided, nothing written on their behalf). Unconfirmed inside
     * the window — counts. Unconfirmed past it — does not: off the boards,
     * new picks refused, no reminders. Never seated — there is no entry to
     * count.
     *
     * `$seat` is the house-group membership; its created_at is when they
     * joined. The window is about the EMAIL and nothing else: it never
     * closes the contest or locks a game.
     */
    public static function entryCounts(User $user, ?GroupMember $seat, ?CarbonInterface $at = null): bool
    {
        if ($seat === null) {
            return false;
        }

        if ($user->hasVerifiedEmail()) {
            return true;
        }

        $deadline = self::confirmationDeadline($seat);

        return $deadline !== null && ($at ?? now())->lessThan($deadline);
    }

    /**
     * When an unconfirmed entry stops counting: the moment of joining plus
     * the window. Null when the seat carries no join time — no deadline can
     * be read, and entryCounts() then says the entry does not count rather
     * than inventing one.
     */
    public static function confirmationDeadline(GroupMember $seat): ?CarbonInterface
    {
        return $seat->created_at?->copy()->addDays(self::CONFIRMATION_DAYS);
    }
}
