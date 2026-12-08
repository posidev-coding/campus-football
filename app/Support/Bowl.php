<?php

namespace App\Support;

use App\Models\GroupMember;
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
     * Where the bowl pick'em lives. A path rather than a named route while
     * the screen that answers it is still being built (bowl-pickem.md,
     * slice 5); nothing sends anybody here until BOWL_OPEN is set, and the
     * flag is not set until that screen exists.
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
