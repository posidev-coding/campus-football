<?php

namespace App\Support;

use App\Models\Game;
use App\Models\Group;
use App\Models\PickemSetting;
use App\Models\Season;
use App\Models\Week;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * The league's weekly clock: when a slate must be set, and when a week's
 * results turn official.
 *
 * Every moment resolves in the app's football timezone (Eastern) against a
 * WEEK's own Saturday — the cadence belongs to the week being played, so a
 * bye in the calendar never shifts it. Defaults are constants here; the one
 * pickem_settings row overrides them from the admin panel, null meaning
 * "the shipped value" (the brand pattern).
 *
 *   slate deadline   Tuesday end-of-day ET before the Saturday — the moment
 *                    an unpublished slate gets the standard card instead
 *                    of hanging the group out with a blank week
 *   official final   Sunday noon ET after the Saturday — the stat-settling
 *                    window: ESPN occasionally corrects a passing-yards
 *                    total hours after a game, and a tiebreaker must not
 *                    pay out before those land
 *   counts from      the first Saturday whose slates COUNT; everything
 *                    before it publishes as practice. Null means no
 *                    practice window at all, which is every season after
 *                    a launch one
 */
class Cadence
{
    /**
     * Carbon day-of-week: Tuesday — when a pick'em week turns over.
     *
     * The founders' cycle, adopted app-wide 2026-08-20: a pick'em week runs
     * Tuesday 00:00 ET through Monday 23:59 ET and holds exactly one
     * Saturday. Results land Sunday, Monday is for arguing about them, and
     * Tuesday starts the next card.
     */
    public const TURNOVER_DOW = 2;

    /**
     * Carbon day-of-week: Thursday — "games available by Thursday".
     *
     * Moved from Tuesday end-of-day 2026-08-20 with the rest of the
     * Woodshed cadence. The commissioner gets Tuesday and Wednesday to
     * build; players get roughly forty-eight hours with the card.
     */
    public const DEADLINE_DOW = 4;

    public const DEADLINE_TIME = '12:00:00';

    /** Carbon day-of-week: Sunday. */
    public const OFFICIAL_DOW = 0;

    public const OFFICIAL_TIME = '12:00:00';

    /**
     * How far ahead of the FIRST KICKOFF the pick reminder goes out.
     *
     * A player's clock is not the commissioner's: DEADLINE_DOW is when an
     * unpublished slate forfeits to the standard card, while picks themselves
     * lock game by game at kickoff. Twenty-four hours puts the nudge on
     * Friday for a Saturday card — late enough that the slate is certainly
     * published, early enough to still be actionable over a lunch break.
     */
    public const REMINDER_LEAD_HOURS = 24;

    /** The last call, in minutes before first kickoff. */
    public const LAST_CALL_MINUTES = 90;

    /**
     * How far off a public room's first kickoff must still be for the room
     * to open at all.
     *
     * A lobby room closes to new seats at its card's first kickoff, so a room
     * spawned inside this window sells for minutes. ACC Action opened 45
     * minutes before its card on 2026-09-19 and drew nobody (CFB-98). The
     * floor is the last call, because a room that cannot outlive its own last
     * call should never open. It is a principled floor, not a measured
     * optimum: raise it when a Saturday's rooms say where the real line is.
     */
    public const ROOM_RUNWAY_MINUTES = self::LAST_CALL_MINUTES;

    /**
     * How recently wave one must have fired to suppress the last call.
     *
     * A slate published late — Friday night, for a Saturday noon kick —
     * blows straight past the 24-hour window, so wave one correctly fires on
     * the next tick. Without this, wave two then lands ninety minutes later:
     * two messages inside twelve hours for a card they just heard about.
     */
    public const LAST_CALL_SUPPRESS_HOURS = 6;

    private static ?PickemSetting $memo = null;

    /** @var array<int, CarbonImmutable|null> split boundaries, keyed by week id */
    private static array $boundaries = [];

    /** @var array<int, Collection<int, Game>> slate-window games, keyed by week id */
    private static array $windowGames = [];

    public static function flush(): void
    {
        self::$memo = null;
        self::forgetWeeks();
    }

    /**
     * Drop only the WEEK-keyed memos, leaving the settings row alone.
     *
     * The games behind them are written by the sync, so `Game::booted()`
     * calls this on every save and delete: a queue worker runs many jobs in
     * one PHP process and a static outlives the job that filled it, so
     * without this a scoring sweep that adds Saturday's games would keep
     * answering off the rows it held before them.
     */
    public static function forgetWeeks(): void
    {
        self::$boundaries = [];
        self::$windowGames = [];
    }

    /**
     * The week's slate-window games, hydrated ONCE per request.
     *
     * This is the query the whole family is built on, and it was being run
     * per question: `activeSaturday()` asks `saturdaysIn()`, `splitBoundary()`
     * asks it again, `saturdayOf()` ran its own copy — so a screen asking
     * two of them hydrated Week 1's sixty-eight games twice to answer what
     * day a Saturday falls on.
     *
     * A REQUEST-scoped static, deliberately not the cache store: a game
     * synced a minute ago has to be visible to the next request, and
     * `App\Support\Remember` is a cache-store helper, not this shape. The
     * empty answer is memoized AS empty (`array_key_exists`, never a
     * truthiness check) — a week with games scheduled but none synced is a
     * real state, not a miss to retry forever.
     *
     * @return Collection<int, Game>
     */
    private static function windowGames(Week $week): Collection
    {
        if (array_key_exists($week->id, self::$windowGames)) {
            return self::$windowGames[$week->id];
        }

        return self::$windowGames[$week->id] = Game::query()
            ->where('week_id', $week->id)
            ->whereNotNull('kickoff_at')
            ->get(['id', 'kickoff_at', 'kickoff_day'])
            ->filter(fn (Game $game) => $game->inSlateWindow())
            ->values();
    }

    /**
     * Every Saturday in the week that actually holds slate-window games.
     *
     * ESPN's week is a container that USUALLY holds one Saturday. 2026's
     * Week 1 holds two — 8/29 and 9/5 — and opens on an 8/22 that holds
     * none. So "the week's Saturday" is a question with more than one
     * answer, and a caller that wants all of them must be able to ask.
     *
     * The games filter is the whole point: a calendar Saturday nobody plays
     * on is not a pick'em Saturday, and treating it as one is what put
     * Week 1's deadline in the past. The window check runs in PHP because
     * the ET time-of-day boundary shifts under DST and cannot be asked in
     * SQL.
     *
     * @return array<int, CarbonImmutable> ascending, ET midnights
     */
    public static function saturdaysIn(Week $week): array
    {
        return self::windowGames($week)
            ->map(fn (Game $game) => $game->kickoff_at->timezone(config('cfb.timezone'))->startOfDay())
            ->unique(fn (CarbonImmutable $day) => $day->toDateString())
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The week's PRIMARY Saturday — the one carrying the most games.
     *
     * For every ordinary week this is the only Saturday there is. For a
     * split week it is the main card (9/5's sixty-eight games, not 8/29's
     * seven), which is what a caller thinking in weeks means. Ties break
     * earliest. Falls back to the first calendar Saturday in the range only
     * when no game has been synced yet — a scheduled-but-unplayed week is a
     * real state, and refusing to date it would break the builder before a
     * season starts.
     */
    public static function saturdayOf(Week $week): ?CarbonImmutable
    {
        $busiest = self::windowGames($week)
            ->groupBy(fn (Game $game) => $game->kickoff_at->timezone(config('cfb.timezone'))->toDateString())
            ->sortByDesc(fn ($games, string $date) => sprintf('%04d-%s', $games->count(), $date))
            ->keys()
            ->first();

        if ($busiest !== null) {
            return CarbonImmutable::parse($busiest, config('cfb.timezone'))->startOfDay();
        }

        return self::firstCalendarSaturday($week);
    }

    /** The date-range walk, for a week with no synced games to speak for it. */
    private static function firstCalendarSaturday(Week $week): ?CarbonImmutable
    {
        if ($week->start_date === null || $week->end_date === null) {
            return null;
        }

        $day = $week->start_date->timezone(config('cfb.timezone'))->startOfDay();
        $end = $week->end_date->timezone(config('cfb.timezone'));

        while ($day->lessThanOrEqualTo($end)) {
            if ($day->dayOfWeek === CarbonImmutable::SATURDAY) {
                return $day;
            }

            $day = $day->addDay();
        }

        return null;
    }

    /**
     * The instant a SPLIT opening week turns over from its first card to
     * its main one — null for every ordinary week.
     *
     * Only the regular season's opening week can split: ESPN folds the
     * fans' "Week 0" into Week 1's range (2026 holds both 8/29 and 9/5),
     * while every later week matches fan numbering one-to-one. The
     * boundary is the Tuesday turnover before the SECOND Saturday at ET
     * midnight — the same clock currentSaturday() keeps — so the app
     * flips cards on Tuesday, never at a kickoff.
     *
     * Memoized per week because display labels resolve inside list loops
     * (History renders one per row) and the Saturday scan behind this is
     * a games query that must not run per row.
     */
    public static function splitBoundary(Week $week): ?CarbonImmutable
    {
        if (array_key_exists($week->id, self::$boundaries)) {
            return self::$boundaries[$week->id];
        }

        return self::$boundaries[$week->id] = self::resolveBoundary($week);
    }

    private static function resolveBoundary(Week $week): ?CarbonImmutable
    {
        if ((int) $week->number !== 1) {
            return null;
        }

        $week->loadMissing('season');

        if ((int) ($week->season?->type ?? 0) !== Season::REGULAR) {
            return null;
        }

        $saturdays = self::saturdaysIn($week);

        if (count($saturdays) < 2) {
            return null;
        }

        // Days BACK from Saturday (6) to the turnover weekday.
        $daysBefore = (6 - self::TURNOVER_DOW + 7) % 7 ?: 7;

        return $saturdays[1]->subDays($daysBefore);
    }

    /**
     * The week number a FAN would put on this card. Ordinary weeks answer
     * with ESPN's own number; a split opening week answers 0 for its first
     * Saturday and the ESPN number for its main one. The 8/22 the range
     * opens with is never anyone's answer.
     *
     * $saturday takes the forms callers actually hold: a `slates.saturday`
     * date cast or plain 'Y-m-d' string (re-pinned to ET midnight, never
     * converted through a timezone), or nothing — which means the week's
     * primary card.
     */
    public static function displayWeekNumber(Week $week, CarbonInterface|string|null $saturday = null): int
    {
        $boundary = self::splitBoundary($week);

        if ($boundary === null) {
            return (int) $week->number;
        }

        $day = match (true) {
            $saturday === null => self::saturdayOf($week),
            is_string($saturday) => CarbonImmutable::parse($saturday, config('cfb.timezone'))->startOfDay(),
            default => self::anchor($saturday),
        };

        return $day !== null && $day->lessThan($boundary) ? 0 : (int) $week->number;
    }

    public static function displayWeekLabel(Week $week, CarbonInterface|string|null $saturday = null): string
    {
        return 'Week '.self::displayWeekNumber($week, $saturday);
    }

    /**
     * The Saturday this pick'em week is ON: the current pick'em Saturday
     * when it belongs to the week, else the week's NEXT unplayed card,
     * else its primary. The next-card arm matters in the run-up to a
     * split opening week — the clock's "current Saturday" is the empty
     * 8/22, and falling straight to the busiest card would sell 9/5 rooms
     * for five days and then flip BACK to 8/29 at the Tuesday turnover.
     * Cards sell in order. The lobby, the stocking sweep, the preflight
     * and the builder all ask this one question — one answer, or the
     * screens drift apart.
     */
    public static function activeSaturday(Week $week): ?CarbonImmutable
    {
        $current = self::currentSaturday();
        $saturdays = collect(self::saturdaysIn($week));

        return $saturdays->first(fn (CarbonImmutable $day) => $day->toDateString() === $current->toDateString())
            ?? $saturdays->first(fn (CarbonImmutable $day) => $day->greaterThan($current))
            ?? self::saturdayOf($week);
    }

    /**
     * Has every game on this card already kicked off?
     *
     * Asked of the games, never of the weekday: Sunday and Monday stay on
     * the Saturday just played so results stay attached to it, which is
     * right for the lobby and wrong for anything that would BUILD on the
     * card — the preflight's stocking rows and the deadline sweep both ask
     * this, and must agree. A card with no games on it is not "played";
     * that is the shortfall story, told elsewhere.
     *
     * Deliberately NOT read off the memoized windowGames(): this answer
     * moves with the clock, and a long-lived process must see the kickoff
     * that just passed.
     */
    public static function played(Week $week, CarbonInterface $saturday): bool
    {
        $card = $saturday->toDateString();

        $kickoffs = Game::query()
            ->where('week_id', $week->id)
            ->whereNotNull('kickoff_at')
            ->get(['id', 'kickoff_at'])
            ->filter(fn (Game $game) => $game->inSlateWindow())
            ->filter(fn (Game $game) => $game->kickoff_at->timezone(config('cfb.timezone'))->toDateString() === $card)
            ->map(fn (Game $game) => $game->kickoff_at);

        return $kickoffs->isNotEmpty()
            && $kickoffs->every(fn (CarbonInterface $kickoff) => $kickoff->lessThanOrEqualTo(now()));
    }

    /**
     * The Saturday of the pick'em week we are currently inside.
     *
     * Tuesday through Monday, so Sunday's results and Monday's arguing
     * still belong to the Saturday just played, and Tuesday moves on.
     */
    public static function currentSaturday(?CarbonImmutable $at = null): CarbonImmutable
    {
        $now = ($at ?? CarbonImmutable::now())->timezone(config('cfb.timezone'))->startOfDay();

        // Carbon: Sun 0 … Sat 6. Sunday and Monday look BACK at the
        // Saturday just played; Tuesday onward looks forward to the next.
        $offset = match ($now->dayOfWeek) {
            CarbonImmutable::SUNDAY => -1,
            CarbonImmutable::MONDAY => -2,
            default => CarbonImmutable::SATURDAY - $now->dayOfWeek,
        };

        return $now->addDays($offset);
    }

    /**
     * Normalize either accepted anchor to a Saturday at ET midnight.
     *
     * A date is taken as a CALENDAR DATE and re-pinned to ET midnight, never
     * converted through a timezone. `slates.saturday` is a date column and
     * arrives as UTC midnight; shifting that into Eastern lands on 8pm the
     * PREVIOUS DAY, and the deadline then counts back from a Friday — one
     * day early, every week, silently.
     */
    private static function anchor(Week|CarbonInterface $for): ?CarbonImmutable
    {
        return $for instanceof Week
            ? self::saturdayOf($for)
            : CarbonImmutable::parse($for->format('Y-m-d'), config('cfb.timezone'))->startOfDay();
    }

    /**
     * When an unpublished slate forfeits to the standard card: the
     * configured day-of-week BEFORE the week's Saturday, at the configured
     * time, ET.
     */
    public static function slateDeadline(Week|CarbonInterface $for): ?CarbonImmutable
    {
        $saturday = self::anchor($for);

        if ($saturday === null) {
            return null;
        }

        $dow = self::settings()->slate_deadline_dow ?? self::DEADLINE_DOW;
        $time = self::settings()->slate_deadline_time ?? self::DEADLINE_TIME;

        // Days BACK from Saturday (6) to the configured weekday.
        $daysBefore = (6 - $dow + 7) % 7 ?: 7;

        return $saturday->subDays($daysBefore)->setTimeFromTimeString($time);
    }

    /**
     * When the week's results turn official: the configured day-of-week
     * AFTER the Saturday, at the configured time, ET. Settlement and
     * payouts wait for this moment — the stat-settling window.
     */
    public static function officialFinal(Week|CarbonInterface $for): ?CarbonImmutable
    {
        $saturday = self::anchor($for);

        if ($saturday === null) {
            return null;
        }

        $dow = self::settings()->official_final_dow ?? self::OFFICIAL_DOW;
        $time = self::settings()->official_final_time ?? self::OFFICIAL_TIME;

        $daysAfter = ($dow - 6 + 7) % 7 ?: 7;

        return $saturday->addDays($daysAfter)->setTimeFromTimeString($time);
    }

    /**
     * The configured slate deadline as a plain weekday-and-time label, for
     * anything reporting the league's clock rather than resolving a moment
     * on it (the preflight, the settings page's own summary line).
     */
    public static function deadlineLabel(): string
    {
        return self::label(
            self::settings()->slate_deadline_dow ?? self::DEADLINE_DOW,
            self::settings()->slate_deadline_time ?? self::DEADLINE_TIME,
        );
    }

    public static function officialLabel(): string
    {
        return self::label(
            self::settings()->official_final_dow ?? self::OFFICIAL_DOW,
            self::settings()->official_final_time ?? self::OFFICIAL_TIME,
        );
    }

    /**
     * THE PRACTICE WINDOW's boundary: the first Saturday whose slates
     * count, or null when there is no window and everything counts.
     *
     * A date rather than a week number — ESPN's Week 1 can hold two
     * Saturdays, and a week number means nothing across seasons.
     */
    public static function countsFrom(): ?CarbonImmutable
    {
        return self::settings()->counts_from;
    }

    /**
     * Whether the practice window reaches PUBLIC ROOMS as well as the
     * private groups it is built for.
     *
     * The window is one date for the whole league, so switching it on for
     * a rehearsal weekend also silenced the shop window: the rooms
     * strangers meet the app in stopped counting on the same Saturday.
     * False — the shipped answer, and the founder's call for the launch —
     * scopes the window to private groups and leaves every room counting
     * from the day it opens.
     */
    public static function practiceIncludesRooms(): bool
    {
        return (bool) self::settings()->practice_includes_rooms;
    }

    /**
     * Whether a slate for this Saturday, played by this group, publishes
     * as PRACTICE: real picks, real grading, real XP, no season credit.
     *
     * The group is REQUIRED because the answer depends on it — a public
     * room is out of the window's scope unless an admin says otherwise —
     * and a caller that could omit it would be answering for a kind it
     * never looked at.
     *
     * Compared as plain Y-m-d strings on purpose. `slates.saturday` is a
     * date column and arrives at UTC midnight; shifting either side
     * through Eastern lands on 8pm the day before and moves the boundary
     * by a day — the same trap SuggestSlate's candidate filter documents.
     *
     * A Saturday we cannot read is never quietly discounted: no date and
     * no window both answer "this counts", because the practice flag has
     * to be a decision somebody made, not a fallback.
     */
    public static function isPractice(Week|CarbonInterface|null $saturday, Group $for): bool
    {
        $from = self::countsFrom();

        if ($from === null || $saturday === null) {
            return false;
        }

        // Every public contest — the weekly rooms and the evergreen
        // tables alike — is out of scope by default. Kind, not week:
        // a table is no more the founder's rehearsal than a room is.
        if ($for->isLobby() && ! self::practiceIncludesRooms()) {
            return false;
        }

        $day = $saturday instanceof Week ? self::saturdayOf($saturday) : $saturday;

        return $day !== null && $day->format('Y-m-d') < $from->format('Y-m-d');
    }

    /**
     * The practice window as a plain label for anything REPORTING the
     * clock rather than resolving a moment on it — the preflight and the
     * settings page. Null when no window is configured.
     */
    public static function countsFromLabel(): ?string
    {
        return self::countsFrom()?->format('M j, Y');
    }

    private static function label(int $dow, string $time): string
    {
        $day = CarbonImmutable::now()->startOfWeek(CarbonInterface::SUNDAY)->addDays($dow);

        return $day->format('D').' '.CarbonImmutable::createFromTimeString($time)->format('g:ia').' ET';
    }

    private static function settings(): PickemSetting
    {
        return self::$memo ??= PickemSetting::current();
    }
}
