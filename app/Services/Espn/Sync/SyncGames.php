<?php

namespace App\Services\Espn\Sync;

use App\Events\GameScoreChanged;
use App\Events\GameWentFinal;
use App\Jobs\FetchGameSummary;
use App\Models\Game;
use App\Models\GameOdd;
use App\Models\Network;
use App\Models\Season;
use App\Models\Venue;
use App\Models\Week;
use App\Services\Espn\EspnClient;
use App\Support\Networks;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Games, from the site scoreboard rather than the core event API.
 *
 * The core API is more normalised but requires roughly eight sub-requests per
 * game (status, both scores, both teams, venue, odds, predictor) — about 7,000
 * requests for one season. The site scoreboard returns many games denormalised
 * in a single call: a full 2025 FBS season is 958 games in 9 requests.
 *
 * ESPN's `groups=80` filter restricts this to FBS, which is what the pick'em
 * cares about; pass a different group to widen it.
 */
class SyncGames
{
    public function __construct(
        private EspnClient $espn,
        private SyncOdds $odds,
    ) {}

    /**
     * The `limit` every scoreboard request sends.
     *
     * NOT 1000. Measured in production on 2026-09-23: `limit=1000` on one
     * Saturday returned 25 events — ESPN's default page — while `limit=300`
     * and no limit at all both returned all 65. An oversized limit is now
     * silently ignored, so asking for "everything" gets the first 25.
     */
    private const LIMIT = 300;

    /**
     * ESPN's default page size: what an ignored `limit` quietly returns.
     * A payload of exactly this many events is logged, never trusted blind.
     */
    private const DEFAULT_PAGE = 25;

    /** Where a refused multi-day window is remembered across runs. */
    private const RANGES_REFUSED_KEY = 'espn:scoreboard:ranges-refused';

    /** How long before a refused range is asked about again. */
    private const RANGES_REFUSED_HOURS = 12;

    /**
     * Request shapes ESPN refused during this run — `range` (a multi-day
     * window at all) or `day:limit` — so a refused shape is learned once per
     * run, not once per window. Per instance, never static: the next run
     * asks afresh, and the app returns to one request a window by itself
     * once ESPN relents.
     *
     * @var array<string, true>
     */
    private array $refused = [];

    /** Days per request window. */
    private const WINDOW_DAYS = 30;

    /**
     * Windows overlap so a game on a boundary cannot fall between two requests.
     * Duplicates are free — everything upserts by ESPN event id.
     */
    private const WINDOW_OVERLAP_DAYS = 5;

    /**
     * Tier 4 — the whole season, in overlapping date windows. Nine requests
     * while ESPN serves ranges, one per ET day (~213) while it refuses them;
     * ~950 games either way. Reserved for a backfill or a preseason rebuild;
     * everything below is a cheaper way to stay current.
     *
     * Two things force the windowing. First, one request per week silently
     * truncates: week 5 of 2025 returns 25 events against a much larger truth,
     * and raising `limit` does not change it. Only a date range is complete.
     *
     * Second, a season-wide range works but decodes to a 92 MB array peaking
     * near 138 MB, over PHP's default 128 MB limit — it failed as a bare exit
     * 255 with an empty log, and would fail the same way on a queue worker.
     *
     * Games are matched to their week by kickoff date afterwards, which is what
     * the weeks table's date-range index exists for.
     */
    public function season(int $year, int $group = 80): int
    {
        $changed = 0;
        $failures = [];

        // Every window is attempted: one refused day in August must not cost
        // the rest of the season its pass. The run still fails at the end.
        foreach ($this->windows($year) as [$from, $to]) {
            try {
                $changed += $this->range($from, $to, $group);
            } catch (RuntimeException $e) {
                $failures[] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(implode('; ', $failures)." ({$changed} games changed in total)");
        }

        return $changed;
    }

    /**
     * Tier 3 — one week: one request, or one per ET day while ESPN refuses
     * ranges (see scoreboard()).
     *
     * The weekly cadence: last week's finals and this week's slate. Note this
     * uses the week's DATE RANGE, not ESPN's `week=` parameter, which silently
     * truncates (week 5 of 2025 returns 25 events against a much larger truth).
     */
    public function week(Week $week, int $group = 80): int
    {
        if ($week->start_date === null || $week->end_date === null) {
            return 0;
        }

        return $this->range(
            $week->start_date->format('Ymd'),
            $week->end_date->format('Ymd'),
            $group
        );
    }

    /**
     * The postseason — bowls and the playoff — one request per ET day that
     * still has a game to learn about.
     *
     * The weekly tiers all resolve the REGULAR season, so before this the
     * only fetch of a bowl date ahead of game day was Tuesday's season pass:
     * the matchups ESPN publishes on selection Sunday sat as TBD vs TBD for
     * up to nine days (production, 2026-12-07, all 47 games).
     *
     * `week()` over the postseason week would be one request per day of a
     * six-week window, most of it empty, every run. Instead only the ET
     * dates holding an UNFINISHED game are asked for — a day already played
     * cannot change — so a pass costs one request per bowl day left, falling
     * to one by the title game. The date is the game's own kickoff in ET,
     * the bucket ESPN files the event under.
     *
     * Nothing before yesterday (ET), unfinished or not: yesterday is there
     * for the late finals, and anything older is a game this FBS-filtered
     * feed will not finish. The Celebration Bowl is FCS against FCS, never
     * reaches `completed` here, and would otherwise cost a request every
     * pass until the title game (measured 2026-12-07).
     *
     * A postseason holding no games at all has nothing to read dates from,
     * so it is fetched whole through its weeks — the one way to find games
     * nobody has stored yet.
     *
     * Every day is attempted; one refused day fails the run after the rest
     * are stored, the way season() does.
     *
     * @return array{changed: int, days: int|null} `days` is null when the
     *                                             postseason was fetched whole
     */
    public function postseason(Season $season, int $group = 80): array
    {
        $kickoffs = Game::query()
            ->where('season_id', $season->id)
            ->where('completed', false)
            // Converted: the column is UTC, and a bound ET instant is not.
            ->where('kickoff_at', '>=', CarbonImmutable::now(config('cfb.timezone'))->subDay()->startOfDay()->utc())
            ->pluck('kickoff_at');

        if ($kickoffs->isEmpty() && ! Game::query()->where('season_id', $season->id)->exists()) {
            $changed = 0;

            foreach ($season->weeks()->get() as $week) {
                $changed += $this->week($week, $group);
            }

            return ['changed' => $changed, 'days' => null];
        }

        $days = $kickoffs
            ->map(fn (CarbonInterface $kickoff) => $kickoff->copy()->setTimezone(config('cfb.timezone'))->format('Ymd'))
            ->unique()
            ->sort()
            ->values();

        $changed = 0;
        $failures = [];

        foreach ($days as $day) {
            try {
                $changed += $this->range($day, null, $group);
            } catch (RuntimeException $e) {
                $failures[] = $e->getMessage();
            }
        }

        if ($failures !== []) {
            throw new RuntimeException(implode('; ', $failures)." ({$changed} games changed in total)");
        }

        return ['changed' => $changed, 'days' => $days->count()];
    }

    /**
     * Tier 2 — one day, one request.
     */
    public function day(?CarbonImmutable $date = null, int $group = 80): int
    {
        $date ??= CarbonImmutable::now(config('cfb.timezone'));

        return $this->range($date->format('Ymd'), null, $group);
    }

    /**
     * Tier 1 — refresh whatever is in progress right now. One request.
     *
     * There is deliberately no single-game sync. The obvious design — poll
     * `summary?event={id}` for the game a user is watching — is measurably
     * worse: that payload is 523 KB because it carries boxscore, drives,
     * scoring plays, news and win probability, while the entire day's
     * scoreboard is 440 KB for 25 games. Refreshing one game costs more than
     * refreshing all of them.
     *
     * So N concurrent viewers of N different live games cost exactly one ESPN
     * request between them. v3 cost one request per viewer per 15 seconds.
     */
    public function live(int $group = 80): int
    {
        $days = $this->liveScoreboardDays();

        if ($days === []) {
            return 0;
        }

        /*
         * ONE request a minute, and never a range: ESPN has answered 400 to
         * every multi-day `dates` since September 2026, and the step-down
         * that follows would walk every day in between — every minute. The
         * list is the two most recent live ET dates at most; on the rare
         * night they straddle midnight (a late Hawaii kickoff beside a
         * 22:30 ET game still in the fourth), the minutes alternate between
         * them, so each game refreshes every other minute and the tier stays
         * inside its one-request budget.
         */
        $days = array_slice($days, -2);

        return $this->range($days[CarbonImmutable::now()->minute % count($days)], null, $group);
    }

    public function hasLiveGames(): bool
    {
        return $this->liveScoreboardDays() !== [];
    }

    /**
     * The ET scoreboard days that hold a live game right now — the guard and
     * the request window, answered by one query so they can never disagree.
     *
     * ASKING FOR "TODAY" WAS WRONG AFTER MIDNIGHT. ESPN buckets an event by its
     * EASTERN date, so a 22:30 ET Saturday kickoff lives on `dates=20251129`
     * and `dates=20251130` returns zero events — verified against the feed. The
     * live window deliberately runs to 03:00 precisely to cover that West Coast
     * night game, but at 00:05 ET `day()` rolled to the new date, fetched an
     * empty payload and froze the score of exactly the game people were still
     * awake for. Deriving the date from the GAME instead of from the wall clock
     * is what makes the 03:00 window mean something.
     *
     * Two states qualify, and both are needed. `inProgress()` is what the feed
     * has confirmed; `expectedLive()` is what the clock says must be true and
     * is the only thing that can ever START live coverage.
     *
     * @return list<string> Ymd, ascending, at most a two-day span
     */
    private function liveScoreboardDays(): array
    {
        $timezone = config('cfb.timezone');

        $kickoffs = Game::query()
            ->where(fn (Builder $live) => $live
                ->inProgress()
                ->orWhere(fn (Builder $expected) => $expected->expectedLive()))
            ->pluck('kickoff_at');

        if ($kickoffs->isEmpty()) {
            return [];
        }

        $days = $kickoffs->filter()
            ->map(fn (CarbonInterface $kickoff): string => $kickoff->setTimezone($timezone)->format('Ymd'))
            ->unique()
            ->sort()
            ->values()
            ->all();

        /*
         * A live game with no kickoff time is not a reason to skip the pass —
         * it is a reason to ask about today. The null is not filled in
         * anywhere; it just cannot narrow the window.
         */
        return $days === []
            ? [CarbonImmutable::now($timezone)->format('Ymd')]
            : $days;
    }

    /**
     * One scoreboard request over a date or date range.
     *
     * Returns the number of games whose data actually CHANGED. Unchanged games
     * are not written at all — on a scale-to-zero database, a no-op write is
     * not free, and this also means a caller can broadcast only real updates.
     */
    public function range(string $from, ?string $to = null, int $group = 80): int
    {
        $body = $this->scoreboard($from, $to, $group);

        if ($body === null) {
            /*
             * Every shape of the request was refused. Loud on purpose: a null
             * here used to return 0 as if the week were simply quiet, and the
             * run was recorded "complete" for eight days in September 2026
             * while ESPN answered 400 to every multi-day window — no game or
             * line was written in that time, and nothing said so.
             */
            throw new RuntimeException("ESPN refused every scoreboard request for {$from}".($to === null ? '' : "-{$to}"));
        }

        $changed = $this->storeEvents($body['events'] ?? []);

        /*
         * Some days of the window answered and some were refused on every
         * shape. What arrived is stored above; the run still fails, naming
         * the holes — "complete" over a missing Saturday is the exact
         * silence this ladder was built to end.
         */
        if (($body['missing'] ?? []) !== []) {
            throw new RuntimeException('ESPN refused every scoreboard request for '.implode(', ', $body['missing'])." ({$changed} games changed from the days that answered)");
        }

        return $changed;
    }

    /**
     * Store one payload's events: the preloaded maps, then each event in
     * isolation. Returns the number of games that actually changed.
     *
     * @param  list<array<string, mixed>>  $events
     */
    private function storeEvents(array $events): int
    {
        if ($events === []) {
            return 0;
        }

        $body = ['events' => $events];

        $years = $this->yearsIn($body['events']);
        $seasons = Season::whereIn('year', $years)->get()->keyBy(fn (Season $s) => $s->year.':'.$s->type);
        $weeks = $this->weeksFor($seasons);

        /*
         * Preloaded ONCE per payload: the live tier re-reads the whole day
         * every minute, and a per-event firstOrNew/updateOrCreate was
         * hundreds of mostly-no-op queries a minute all Saturday. Keyed
         * maps here; store() falls back to a real query on any map miss,
         * so a keying mistake costs a query — never a dropped update.
         */
        $eventIds = collect($body['events'])
            ->map(fn (array $event) => (int) ($event['id'] ?? 0))
            ->filter(fn (int $id) => $id > 0)
            ->unique()
            ->values();

        $games = Game::query()->whereIn('id', $eventIds)->get()->keyBy('id');

        $venues = Venue::query()
            ->whereIn('id', collect($body['events'])
                ->map(fn (array $event) => $event['competitions'][0]['venue']['id'] ?? null)
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values())
            ->get()
            ->keyBy('id');

        $odds = GameOdd::query()
            ->whereIn('game_id', $eventIds)
            ->get()
            ->keyBy(fn (GameOdd $odd) => "{$odd->game_id}:{$odd->provider_id}:{$odd->phase}");

        $changed = 0;
        $seen = [];

        foreach ($body['events'] as $event) {
            $id = (int) ($event['id'] ?? 0);

            if ($id === 0 || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;

            /*
             * Per-event, so one unstorable game cannot take out the rest of the
             * window. It already did once: an unannounced fixture carries a
             * NEGATIVE team id, which threw against an unsigned foreign key and
             * aborted the whole request — silently truncating the 2026 season at
             * the first conference championship and losing every bowl behind it.
             *
             * The same isolation the job fan-out buys between teams, bought here
             * between events in one payload.
             */
            try {
                if ($this->store($event, $seasons, $weeks, $games, $venues, $odds)) {
                    $changed++;
                }
            } catch (Throwable $e) {
                Log::warning('Skipped an unstorable game', [
                    'game' => $id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // The networks' marks ride the same payload — after the games, so a
        // bad media entry can never cost a score.
        $this->storeNetworks($body['events']);

        return $changed;
    }

    /**
     * The scoreboard for a date or range, down a ladder of request shapes
     * until one is accepted.
     *
     * Measured in production on 2026-09-23, after the week and season tiers
     * had written nothing since Sep 15 while recording "complete":
     *
     *   dates=20260922-20260928 (any limit, or none)  400 "Failed to get events endpoint."
     *   dates=20260926 limit=1000                     200, 25 events (silently truncated)
     *   dates=20260926 limit=300                      200, 65 events
     *   dates=20260926 (no limit)                     200, 65 events
     *
     * So: the one-request window first, in case ESPN restores ranges; one
     * ET day at a time when it refuses them; and a day with no `limit` if
     * even that is refused. Refused shapes are remembered for the run.
     * Deliberately uncached: these payloads are large, and live data must
     * never be served stale.
     *
     * @return array{events: list<array<string, mixed>>}|null null only when every shape was refused
     */
    private function scoreboard(string $from, ?string $to, int $group): ?array
    {
        if ($to !== null) {
            if (! $this->rangesRefused()) {
                $body = $this->ask(['limit' => self::LIMIT, 'dates' => "{$from}-{$to}", 'groups' => $group]);

                if ($body !== null) {
                    return $body;
                }

                // Only a REFUSAL teaches anything. A timeout or a 5xx after
                // retries says nothing about the shape, so the next window
                // is free to ask again.
                if ($this->espn->lastStatus() === 400) {
                    $this->refused['range'] = true;
                    Cache::put(self::RANGES_REFUSED_KEY, true, now()->addHours(self::RANGES_REFUSED_HOURS));
                }
            }

            return $this->byDay($from, $to, $group);
        }

        if (! isset($this->refused['day:'.self::LIMIT])) {
            $body = $this->ask(['limit' => self::LIMIT, 'dates' => $from, 'groups' => $group]);

            if ($body !== null) {
                return $body;
            }

            if ($this->espn->lastStatus() === 400) {
                $this->refused['day:'.self::LIMIT] = true;
            }
        }

        // One day, no limit — ESPN's own default, which for a single
        // Saturday measured complete.
        return $this->ask(['dates' => $from, 'groups' => $group]);
    }

    /**
     * Whether multi-day windows are known refused — this run, or recently
     * by any run. Remembered in the cache so the hourly tiers do not each
     * pay a request that is certain to 400 and log two warnings about it;
     * the memory expires, so a range ESPN restores is found again within
     * hours.
     */
    private function rangesRefused(): bool
    {
        return isset($this->refused['range']) || Cache::get(self::RANGES_REFUSED_KEY) === true;
    }

    /**
     * One scoreboard request; a refusal is logged with the exact shape so
     * the next change on ESPN's side is a log search, not an investigation.
     *
     * A payload of exactly a page size is flagged HERE, per response: on a
     * merged week one truncated day would hide inside a total that is not a
     * page size at all.
     *
     * @param  array<string, int|string>  $query
     */
    private function ask(array $query): ?array
    {
        $body = $this->espn->site('scoreboard', $query, ttl: 0);

        if ($body === null) {
            Log::warning('ESPN refused a scoreboard shape; stepping down', [
                ...$query,
                'status' => $this->espn->lastStatus(),
            ]);

            return null;
        }

        $count = count($body['events'] ?? []);

        if (in_array($count, [self::LIMIT, self::DEFAULT_PAGE], true)) {
            Log::warning('Scoreboard returned exactly a page size; it may be truncated', [...$query, 'events' => $count]);
        }

        return $body;
    }

    /**
     * A range as one request per ET day, events merged. A week is eight
     * requests instead of one — still inside the throttle, and only ever
     * paid once the one-request shape has been refused.
     *
     * A day refused on every shape is not skipped quietly: it comes back in
     * `missing`, and range() stores what did arrive and then fails the run.
     *
     * @return array{events: list<array<string, mixed>>, missing: list<string>}|null null when no day answered
     */
    private function byDay(string $from, string $to, int $group): ?array
    {
        $day = CarbonImmutable::createFromFormat('Ymd', $from)->startOfDay();
        $last = CarbonImmutable::createFromFormat('Ymd', $to)->startOfDay();

        $events = [];
        $missing = [];
        $answered = false;

        while ($day->lessThanOrEqualTo($last)) {
            $date = $day->format('Ymd');
            $body = $this->scoreboard($date, null, $group);

            if ($body === null) {
                $missing[] = $date;
            } else {
                $answered = true;
                array_push($events, ...($body['events'] ?? []));
            }

            $day = $day->addDay();
        }

        return $answered ? ['events' => $events, 'missing' => $missing] : null;
    }

    /**
     * @return list<int>
     */
    private function yearsIn(array $events): array
    {
        $years = [];

        foreach ($events as $event) {
            if (isset($event['season']['year'])) {
                $years[(int) $event['season']['year']] = true;
            }
        }

        return array_keys($years) ?: [(int) date('Y')];
    }

    /**
     * Overlapping windows spanning a season, August through the CFP final.
     *
     * @return list<array{0:string,1:string}>
     */
    private function windows(int $year): array
    {
        $cursor = CarbonImmutable::create($year, 8, 1);
        $end = CarbonImmutable::create($year + 1, 3, 1);

        $windows = [];

        while ($cursor->lessThan($end)) {
            $stop = $cursor->addDays(self::WINDOW_DAYS)->min($end);

            $windows[] = [$cursor->format('Ymd'), $stop->format('Ymd')];

            // Stop once the window reaches the end. Without this the cursor
            // rewinds by the overlap and the next window clamps to `end` again,
            // looping forever — which fails as a bare exit 255 with no output
            // at all, since the fatal is memory exhaustion inside the loop.
            if ($stop->greaterThanOrEqualTo($end)) {
                break;
            }

            $cursor = $stop->subDays(self::WINDOW_OVERLAP_DAYS);
        }

        return $windows;
    }

    /**
     * @return array<int, Collection<int, Week>> keyed by season id
     */
    private function weeksFor($seasons): array
    {
        if ($seasons->isEmpty()) {
            return [];
        }

        return Week::whereIn('season_id', $seasons->pluck('id'))
            ->get()
            ->groupBy('season_id')
            ->all();
    }

    /**
     * Match a kickoff to its week by date range.
     *
     * v3 did this lookup with `->first()->id` and no null guard, so a game
     * whose kickoff fell in a calendar gap threw and killed the run.
     */
    private function resolveWeek(iterable $weeks, CarbonImmutable $kickoff): ?Week
    {
        foreach ($weeks as $week) {
            if ($week->start_date === null || $week->end_date === null) {
                continue;
            }

            if ($kickoff->betweenIncluded($week->start_date, $week->end_date)) {
                return $week;
            }
        }

        return null;
    }

    /**
     * @param  Collection<int, Game>  $games  existing rows for the payload, by id
     * @param  Collection<int, Venue>  $venues  existing venues for the payload, by id
     * @param  Collection<string, GameOdd>  $odds  keyed game:provider:phase
     */
    private function store(array $event, $seasons, array $weeks, Collection $games, Collection $venues, Collection $odds): bool
    {
        $competition = $event['competitions'][0] ?? null;

        if ($competition === null || ! isset($event['id'], $event['date'])) {
            return false;
        }

        $home = $this->competitor($competition, 'home');
        $away = $this->competitor($competition, 'away');

        if ($home === null || $away === null) {
            return false;
        }

        // Each event names its own season and type, so a range spanning the
        // regular season and the playoff files both correctly.
        $seasonYear = (int) ($event['season']['year'] ?? date('Y'));
        $seasonType = (int) ($event['season']['type'] ?? Season::REGULAR);

        $season = $seasons["{$seasonYear}:{$seasonType}"]
            ?? $seasons["{$seasonYear}:".Season::REGULAR]
            ?? null;

        if ($season === null) {
            return false;
        }

        $kickoff = CarbonImmutable::parse($event['date']);
        $week = $this->resolveWeek($weeks[$season->id] ?? [], $kickoff);
        $status = $event['status'] ?? [];
        $type = $status['type'] ?? [];

        // The preloaded row, or — on any map miss — the query the old code
        // ran per event. The fallback is the safety valve: broken keying
        // degrades to the old cost, it can never invent a duplicate row or
        // silently drop a score update.
        $game = $games->get((int) $event['id'])
            ?? Game::firstOrNew(['id' => (int) $event['id']]);

        $game->fill([
            'season_id' => $season->id,
            'week_id' => $week?->id,
            'venue_id' => $this->venue($competition['venue'] ?? null, $venues),
            'kickoff_at' => $kickoff,
            /*
                 * Day of week in Eastern, computed here rather than derived in
                 * SQL. Contests may only slate Saturday games, and a CFB season
                 * straddles EDT and EST — so this must go through a named zone,
                 * once, at write time.
                 */
            'kickoff_day' => $kickoff->setTimezone(config('cfb.timezone'))->format('D'),
            'name' => $event['name'] ?? 'Unknown matchup',
            'short_name' => $event['shortName'] ?? null,
            // "Rose Bowl Presented by Prudential", "College Football Playoff
            // National Championship". Absent on regular-season games, which is
            // itself the signal that a game is one.
            'note' => $this->note($competition),
            'neutral_site' => (bool) ($competition['neutralSite'] ?? false),
            'conference_game' => (bool) ($competition['conferenceCompetition'] ?? false),
            'attendance' => $competition['attendance'] ?? null,
            'broadcasts' => $this->broadcasts($competition),

            'home_team_id' => $this->teamId($home),
            'home_score' => (int) ($home['score'] ?? 0),
            'home_rank' => $this->rank($home),
            'home_record' => $this->record($home),
            'home_line_scores' => $this->lineScores($home),

            'away_team_id' => $this->teamId($away),
            'away_score' => (int) ($away['score'] ?? 0),
            'away_rank' => $this->rank($away),
            'away_record' => $this->record($away),
            'away_line_scores' => $this->lineScores($away),

            'status' => $type['state'] ?? null,
            'status_detail' => $type['shortDetail'] ?? null,
            'period' => (int) ($status['period'] ?? 0),
            'clock' => $status['displayClock'] ?? null,
            'completed' => (bool) ($type['completed'] ?? false),
            ...$this->situation($competition, $type['state'] ?? 'pre'),
        ]);

        /*
         * Write only when something actually moved.
         *
         * The live tier re-reads the whole day every minute, and on a typical
         * Saturday most of those games have not changed since the last pass. A
         * no-op UPDATE is not free against a scale-to-zero database, and
         * skipping it also means the caller can broadcast on real changes
         * rather than on every sync tick.
         */
        $changed = ! $game->exists || $game->isDirty();

        /*
         * Did this pass just finish the game?
         *
         * Read BEFORE save, while `completed` is still dirty — afterwards the
         * original and current values match and the transition is invisible.
         *
         * `$game->exists` is what separates a FINISH from a BACKFILL. A game
         * is always scheduled before it is played, so a row arriving already
         * completed is history being imported, not a whistle. Without this a
         * six-season seed queued 4,844 summary fetches onto the `live` queue —
         * defeating the whole point of splitting the queues, since a backfill
         * would then crowd the queue a Saturday depends on. Backfills go
         * through `cfb:summaries --missing`, which queues them on `default`.
         */
        $justFinished = $game->exists && $game->isDirty('completed') && $game->completed;

        /*
         * Did the score or status move on an EXISTING row? Also read before
         * save, for the same reason. `$game->exists` keeps a season backfill
         * from firing 950 "score changed" events for rows being created.
         */
        $scoreMoved = $game->exists
            && ($game->isDirty('home_score') || $game->isDirty('away_score') || $game->isDirty('status'));

        if ($changed) {
            $game->save();
        }

        /*
         * The pick'em subscription points, dispatched AFTER save so a future
         * listener reads the new database state. No listeners exist yet;
         * the completing pass fires both (status goes dirty on the flip),
         * so listeners must treat them as idempotent signals, not deltas.
         */
        if ($scoreMoved) {
            GameScoreChanged::dispatch(
                $game->id,
                $game->home_score,
                $game->away_score,
                (string) $game->status,
            );
        }

        if ($justFinished) {
            GameWentFinal::dispatch($game->id);
        }

        /*
         * Box scores land minutes after the whistle, not the next morning.
         *
         * A nightly sweep meant an 11pm Saturday final had no box score until
         * 05:00 Sunday — the window in which people most want to look at it.
         * The live tier already detects the transition, so this costs one
         * queued job per game per season rather than a scan.
         *
         * Unique per game, so a game flapping between states cannot queue the
         * same fetch twice.
         */
        if ($justFinished) {
            // Forced: what this fetches is the FINAL truth, and a live fetch
            // that landed seconds ago must not make it a no-op. `live` queue —
            // a Saturday's finals must not wait behind a draining backfill.
            FetchGameSummary::dispatch($game->id, force: true)->onQueue('live');
        }

        /*
         * Odds ride along on the payload we already have, so this costs no
         * extra request. Run it even when the game row itself is unchanged —
         * a line can move while the score does not, and that movement is the
         * signal the Game Quality Score depends on.
         */
        $this->odds->fromCompetition(
            (int) $event['id'],
            $competition,
            gameStarted: ($type['state'] ?? 'pre') !== 'pre',
            existing: $odds,
        );

        return $changed;
    }

    /**
     * A competitor's team id, or null when the slot is not filled yet.
     *
     * ESPN publishes an unassigned slot as a real competitor whose team id is
     * NEGATIVE — `-1` for home, `-2` for away — with the name "TBD". Every bowl
     * and playoff game is announced this way months ahead, and so is a
     * conference championship until its standings resolve.
     *
     * `games.home_team_id` is `mediumint unsigned` with a foreign key, so
     * writing -1 fails outright. It is nullable, though, and `x-team-link`
     * already renders a null team as "TBD" — so nulling the slot stores the
     * fixture with its date, venue and bowl name intact and the matchup blank,
     * which is exactly what the schedule is at that point.
     *
     * Same rule as the box-score pseudo-athletes: ESPN uses non-positive ids
     * for things that are not real entities. Never store one.
     */
    private function teamId(array $competitor): ?int
    {
        $id = (int) ($competitor['id'] ?? $competitor['team']['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    private function competitor(array $competition, string $side): ?array
    {
        foreach ($competition['competitors'] ?? [] as $competitor) {
            if (($competitor['homeAway'] ?? null) === $side) {
                return $competitor;
            }
        }

        return null;
    }

    /**
     * The live situation — possession, down and distance, red zone, timeouts,
     * the last play. Rides the scoreboard competition we already hold, so it
     * costs nothing; it is also unobservable after the fact, which is why it
     * is captured at all.
     *
     * Absence means two different things and they must not be conflated:
     * on a game that is NOT in progress there is no situation to have, so the
     * columns are cleared — a final must not carry a frozen "3rd & 7" forever.
     * On a LIVE game a missing block is a transient gap in the feed, and
     * writing nulls over real data is the "never write a default when a feed
     * returns nothing" mistake, so the columns are left untouched.
     *
     * @return array<string, mixed>
     */
    private function situation(array $competition, string $state): array
    {
        $situation = $competition['situation'] ?? null;

        if ($situation === null) {
            return $state === 'in' ? [] : [
                'possession_team_id' => null,
                'down' => null,
                'distance' => null,
                'yard_line' => null,
                'down_distance_text' => null,
                'is_red_zone' => false,
                'last_play_text' => null,
                'home_timeouts' => null,
                'away_timeouts' => null,
            ];
        }

        // Same rule as competitor ids: ESPN's non-positive ids are not real
        // entities, and `possession` is absent between plays anyway.
        $possession = (int) ($situation['possession'] ?? 0);

        return [
            'possession_team_id' => $possession > 0 ? $possession : null,
            'down' => $this->unsigned($situation['down'] ?? null, min: 1),
            'distance' => $this->unsigned($situation['distance'] ?? null),
            'yard_line' => $this->unsigned($situation['yardLine'] ?? null),
            'down_distance_text' => $situation['shortDownDistanceText']
                ?? $situation['downDistanceText'] ?? null,
            'is_red_zone' => (bool) ($situation['isRedZone'] ?? false),
            'last_play_text' => isset($situation['lastPlay']['text'])
                ? mb_substr($situation['lastPlay']['text'], 0, 255) : null,
            'home_timeouts' => $this->unsigned($situation['homeTimeouts'] ?? null),
            'away_timeouts' => $this->unsigned($situation['awayTimeouts'] ?? null),
        ];
    }

    /**
     * A situation number that has to survive an UNSIGNED TINYINT column.
     *
     * ESPN uses -1 as "this does not apply right now": on a kickoff or an extra
     * point there is no down and no distance, so it sends `distance: -1` rather
     * than omitting the key. The column is unsigned, MySQL refuses the write in
     * strict mode, and `store()`'s per-event try/catch then skips the ENTIRE
     * game — score, clock, period and status with it. Measured 2026-09-03:
     * Akron at Wake Forest sat frozen at `pre` from its preseason row while
     * ESPN had it 38-10 in the fourth, because every live pass for the whole
     * second half threw on `distance = -1` after a PAT.
     *
     * Out of range is out of data, never a zero — writing 0 would render a real
     * "1st & 0" on the gamecast. Same rule as the ranks and the negative
     * competitor ids: null, and the caller leaves it alone.
     *
     * `$min` is 1 for `down`, which has no meaningful zero; everything else
     * legitimately reaches 0 (goal line, no timeouts left).
     */
    private function unsigned(mixed $value, int $min = 0): ?int
    {
        if ($value === null || ! is_numeric($value)) {
            return null;
        }

        $value = (int) $value;

        return $value >= $min && $value <= 255 ? $value : null;
    }

    /**
     * ESPN uses 99 as its unranked sentinel. Storing that verbatim — as v3 did —
     * means every ordering and "is this team ranked" check has to know the magic
     * number. Null is the honest representation.
     */
    private function rank(array $competitor): ?int
    {
        $rank = $competitor['curatedRank']['current'] ?? null;

        return ($rank === null || (int) $rank >= 99) ? null : (int) $rank;
    }

    private function record(array $competitor): ?string
    {
        foreach ($competitor['records'] ?? [] as $record) {
            if (($record['type'] ?? null) === 'total') {
                return $record['summary'] ?? null;
            }
        }

        return null;
    }

    /**
     * @return list<int>|null
     */
    private function lineScores(array $competitor): ?array
    {
        $scores = $competitor['linescores'] ?? null;

        if (empty($scores)) {
            return null;
        }

        return array_map(fn (array $line) => (int) ($line['value'] ?? 0), $scores);
    }

    /**
     * The event's own name, where it has one.
     *
     * Only postseason games carry this, and that is exactly what makes it
     * useful: it is both the bowl's proper name for display and the only way to
     * tell a playoff game from any other bowl. Verified live for 2025 — 41 of
     * 41 postseason events have it, and the 11 playoff games all begin
     * "College Football Playoff".
     */
    private function note(array $competition): ?string
    {
        $headline = data_get($competition, 'notes.0.headline');

        return is_string($headline) && $headline !== '' ? $headline : null;
    }

    /**
     * The networks ESPN named, as the plain strings `x-network-logo` takes.
     *
     * Whatever else `names[]` holds — a null, a blank, a nested array — is
     * ESPN naming nothing, so it is skipped rather than written through to
     * take the game screen down. Nothing survives, nothing is stored: null,
     * never a stand-in label.
     *
     * @return list<string>|null
     */
    private function broadcasts(array $competition): ?array
    {
        $names = [];

        foreach ($competition['broadcasts'] ?? [] as $broadcast) {
            foreach ($broadcast['names'] ?? [] as $name) {
                if (is_string($name) && trim($name) !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names === [] ? null : array_values(array_unique($names));
    }

    /**
     * The marks of every network the payload names, written off the SAME
     * request the scores came on — nothing against the tiers.
     *
     * `geoBroadcasts[].media` carries `logo`/`darkLogo` for the Disney family
     * (ESPN, ESPN+, ESPNU, SEC Network, ACC Network, ABC, CW — measured
     * 2026-09-02) and only a `shortName` for FOX, CBS, NBC, FS1 and BTN. A
     * bare mention creates the row so the name is known and touches NOTHING
     * else: a payload that did not carry artwork never nulls a mark we hold,
     * which is "never write a default when a feed returns nothing" one
     * column at a time. A `darkLogo` of "" is ESPN saying the light mark
     * serves both surfaces, and is stored as null.
     *
     * Isolated like the events above it: a bad media entry costs the marks,
     * never the games already written.
     *
     * @param  list<array<string, mixed>>  $events
     */
    private function storeNetworks(array $events): void
    {
        try {
            $media = $this->networkMedia($events);

            if ($media === []) {
                return;
            }

            $existing = Network::query()->whereIn('name', array_keys($media))->get()->keyBy('name');
            $learned = false;

            foreach ($media as $name => $mark) {
                $network = $existing->get($name) ?? new Network(['name' => $name]);

                if ($mark['logo'] !== null) {
                    $network->fill(['logo' => $mark['logo'], 'logo_dark' => $mark['logo_dark']]);
                }

                if (! $network->exists || $network->isDirty()) {
                    $network->save();
                    $learned = $learned || $mark['logo'] !== null;
                }
            }

            // The day-long map would otherwise keep spelling the name until
            // tomorrow. Only a mark changes the map; a bare name is not in it.
            if ($learned) {
                Networks::forget();
            }
        } catch (Throwable $e) {
            Log::warning('Skipped the network marks', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Every network on the payload, by short name, with the first artwork
     * any mention of it carried.
     *
     * @param  list<array<string, mixed>>  $events
     * @return array<string, array{logo: ?string, logo_dark: ?string}>
     */
    private function networkMedia(array $events): array
    {
        $media = [];

        foreach ($events as $event) {
            foreach ($event['competitions'] ?? [] as $competition) {
                foreach ($competition['geoBroadcasts'] ?? [] as $broadcast) {
                    $entry = $broadcast['media'] ?? null;
                    $name = is_array($entry) && is_string($entry['shortName'] ?? null) ? trim($entry['shortName']) : '';

                    // The column is 40 wide; a name that does not fit is not
                    // a network anybody prints.
                    if ($name === '' || mb_strlen($name) > 40) {
                        continue;
                    }

                    $logo = $this->logoUrl($entry['logo'] ?? null);

                    // The first mention carrying artwork wins; a bare mention
                    // later in the payload must not erase it.
                    if (isset($media[$name]) && ($media[$name]['logo'] !== null || $logo === null)) {
                        continue;
                    }

                    $media[$name] = [
                        'logo' => $logo,
                        'logo_dark' => $logo === null ? null : $this->logoUrl($entry['darkLogo'] ?? null),
                    ];
                }
            }
        }

        return $media;
    }

    /** A URL or nothing — ESPN's "" for a missing dark variant is nothing. */
    private function logoUrl(mixed $value): ?string
    {
        return is_string($value) && str_starts_with($value, 'http') ? $value : null;
    }

    /**
     * @param  Collection<int, Venue>  $venues
     */
    private function venue(?array $venue, Collection $venues): ?int
    {
        if ($venue === null || ! isset($venue['id'])) {
            return null;
        }

        $id = (int) $venue['id'];

        // The preloaded row or the old per-event query — same fallback rule
        // as the game map.
        $model = $venues->get($id) ?? Venue::firstOrNew(['id' => $id]);

        $model->fill([
            'name' => $venue['fullName'] ?? "Venue {$id}",
            'city' => $venue['address']['city'] ?? null,
            'state' => $venue['address']['state'] ?? null,
            'capacity' => $venue['capacity'] ?? null,
            'indoor' => (bool) ($venue['indoor'] ?? false),
        ]);

        if (! $model->exists || $model->isDirty()) {
            $model->save();
        }

        $venues->put($id, $model);

        return $id;
    }
}
