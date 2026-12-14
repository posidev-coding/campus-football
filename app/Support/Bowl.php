<?php

namespace App\Support;

use App\Enums\ContestMode;
use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\User;
use App\Services\CfbCalendar;
use App\Services\Contests\BowlMode;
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
    public const PATH = '/bowls';

    /**
     * The confirmation window: a bowl entry counts while its email is
     * unconfirmed for this many days after its holder joined the bowl
     * pick'em. One constant, never scattered (bowl-pickem.md, "The
     * confirmation rule") — the nudge on day 6, off the boards on day 7,
     * the account's own warning on day 11 and its deletion on day 14 all sit
     * around it.
     */
    public const CONFIRMATION_DAYS = 7;

    /**
     * What everybody who plays is in: the house contest, under the one name
     * every screen and mail says. Never "Everybody" or "Overall" beside it,
     * or the reader is left working out which of their standings pays.
     */
    public const CHALLENGE = 'Stocking Stuffer Bowl Challenge';

    /**
     * What first place in it wins (the founder's call, 2026-12-13), sent by
     * the founder to the winner's email address. A private group's standings
     * win nothing, and say so. It is also DRAWN, with CHALLENGE, into the
     * mail's public/brand/skin/gift-card.png.
     */
    public const PRIZE = '$25 Amazon eGift card';

    /**
     * The two of them as Voice replacements, so no line spells either out.
     *
     * @return array{challenge: string, prize: string}
     */
    public static function challenge(): array
    {
        return ['challenge' => self::CHALLENGE, 'prize' => self::PRIZE];
    }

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
     * Where an unasked confirmation link for this account lands: /bowls for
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
     * The national title game's place on the slate, with its game, or null on
     * a slate without one. It is there weeks before its teams are known.
     */
    public static function titleGame(?Slate $slate): ?SlateGame
    {
        if ($slate === null) {
            return null;
        }

        return $slate->relationLoaded('games')
            ? $slate->games->firstWhere('tier', BowlMode::TITLE_TIER)?->loadMissing('game')
            : $slate->games()->where('tier', BowlMode::TITLE_TIER)->with('game')->first();
    }

    /** Can the title game's total be guessed right now? Both teams known, not kicked off. */
    public static function takesTitleGuess(?Slate $slate): bool
    {
        $game = self::titleGame($slate)?->game;

        return $game !== null
            && $slate->isPublished()
            && $game->home_team_id !== null
            && $game->away_team_id !== null
            && ! $game->hasKickedOff();
    }

    /**
     * The total points both teams scored in the title game: what every guess
     * is measured against. Null until it is FINAL, so a live score never
     * breaks a tie.
     */
    public static function titleTotal(?Slate $slate): ?int
    {
        $game = self::titleGame($slate)?->game;

        return $game === null || ! $game->completed || $game->home_score === null || $game->away_score === null
            ? null
            : $game->home_score + $game->away_score;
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

    /**
     * "Sun, Dec 20 at 3:14pm ET": the deadline as every surface prints it,
     * read off the seat and shown in the league's own timezone. One format in
     * one place, so the bowl screen's band, the nudge on Home and Account and
     * the mail can never name two different moments. Null when no deadline
     * can be read: a caller then says it without a date, never with one it
     * made up.
     */
    public static function deadlineLabel(GroupMember $seat): ?string
    {
        $deadline = self::confirmationDeadline($seat);

        return $deadline === null
            ? null
            : $deadline->timezone(config('cfb.timezone'))->format('D, M j \a\t g:ia').' ET';
    }

    /**
     * THE STANDINGS LINE: what somebody seated in the bowl house is told
     * about an unconfirmed email, as the Voice key and what fills it. The
     * confirmation mail, the day-11 warning and the nudge on Home and Account
     * all ask this, and it is the same pair of lines the bowl screen's band
     * says, split by the same answer: entryCounts().
     *
     * Inside the window the line names the deadline. Past it, or when no
     * deadline can be read, the line carries no date at all: entryCounts()
     * already says such an entry does not count, and a date nobody can read
     * is never invented.
     *
     * Null for somebody with no seat, who gets the general line, and for a
     * confirmed reader, who has nothing left to be told.
     *
     * @return array{key: string, replace: array<string, string>}|null
     */
    public static function confirmationLine(User $user, ?GroupMember $seat = null): ?array
    {
        $seat ??= self::seatOf($user);

        if ($seat === null || $user->hasVerifiedEmail()) {
            return null;
        }

        $deadline = self::deadlineLabel($seat);

        return $deadline !== null && self::entryCounts($user, $seat)
            ? ['key' => 'bowl.confirm.window', 'replace' => ['deadline' => $deadline]]
            : ['key' => 'bowl.confirm.lapsed', 'replace' => []];
    }
}
