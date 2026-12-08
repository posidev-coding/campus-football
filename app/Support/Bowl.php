<?php

namespace App\Support;

use App\Services\CfbCalendar;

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

    public static function isOpen(): bool
    {
        return config('cfb.bowl_open') === true
            && app(CfbCalendar::class)->postseasonInView();
    }
}
