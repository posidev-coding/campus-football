<?php

use App\Models\ActivityEvent;
use App\Models\ClientError;
use App\Models\FeedRun;
use App\Models\SignInLinkUse;
use App\Models\StoredNotification;
use App\Models\User;
use App\Services\CfbCalendar;
use Illuminate\Console\Scheduling\Schedule as ScheduleClass;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Sync schedule
|--------------------------------------------------------------------------
|
| Every cadence below is chosen against a measured request cost, because the
| previous version of this app got this badly wrong: it ran a full games feed
| every five minutes on Saturday afternoons, each run issuing 70-110 sequential
| requests with no throttle, on top of one live ESPN call per page view per
| viewer. That is roughly 20 requests a second in bursts.
|
| Here the entire Saturday live window costs ONE request per minute, total,
| regardless of how many games are in progress or how many people are watching.
|
| withoutOverlapping is on everything. v3's queue `retry_after` was shorter than
| every job timeout, so long syncs were released and re-run while still
| executing — duplicate concurrent runs hammering the same endpoints.
|
| Every mutex carries an EXPIRY sized as a small multiple of its cadence —
| 5 for the minute/five-minute tasks, 10 for the live summary sweep, 30 for
| hourlies, 60 for the daily-and-slower block. The 24-hour default survives
| only on `cfb:sync --only=teams` (~165s, the longest inline run): anywhere
| else, a worker OOM'd mid-run would leave an unexpired mutex that froze
| scoreboard, grading and alerts for the rest of the day.
|
*/

$tz = config('cfb.timezone');

/*
 * College football runs August through mid-January. Guarding on the month is
 * not cosmetic: the live tier checks the database for in-progress games, and
 * without this it would issue that query every minute of every day in the
 * offseason — which on a scale-to-zero database means never letting it sleep.
 * The check is pure PHP, so a guarded tick costs nothing at all.
 */
$inSeason = fn () => CfbCalendar::scheduledInSeason();

/*
 * Its complement, for the entries that keep a REDUCED cadence out of season
 * rather than stopping. Reference data still drifts in the spring —
 * realignment is announced, portal players move, next season's schedule
 * publishes — but hourly is a cadence for a Saturday, not for June.
 *
 * Every wake matters more than the request does: a scheduled task holds a
 * scale-to-zero app cluster up for the whole sleep timeout, so an hourly
 * job in the offseason is what stands between this app and months of
 * genuine sleep.
 */
$offSeason = fn () => ! CfbCalendar::scheduledInSeason();

/*
 * Tier 1 — in-progress games. One request, and the command returns without
 * calling ESPN at all when nothing is live.
 *
 * The window runs to 3am, NOT to midnight. A West Coast night game kicks at
 * 10:30pm Eastern and is still being played at 2am, so a window ending at
 * 23:59 freezes the score of exactly the games people are still awake for —
 * and leaves the final, the box score and every pick'em result waiting until
 * the next morning's tier. Laravel rolls the end time forward a day when it
 * is earlier than the start, so this reads as one continuous slate.
 */
Schedule::command('cfb:games --tier=live')
    ->everyMinute()
    ->timezone($tz)
    ->between('11:00', '03:00')
    ->when($inSeason)
    ->withoutOverlapping(5);

/*
 * Live box scores ride the same window as the live tier. The command's first
 * query is its own guard — no in-progress games means no dispatches and no
 * ESPN cost — and each dispatched job re-checks staleness before spending a
 * request, so viewers and this sweep can never stack fetches for one game.
 */
Schedule::command('cfb:summaries:live')
    ->everyTwoMinutes()
    ->timezone($tz)
    ->between('11:00', '03:00')
    ->when($inSeason)
    ->withoutOverlapping(10);

// Tier 2 — the current week on game days, catching finals and late corrections
// once the live window closes.
Schedule::command('cfb:games --tier=current --year=current')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->days([ScheduleClass::THURSDAY, ScheduleClass::FRIDAY, ScheduleClass::SATURDAY, ScheduleClass::SUNDAY])
    ->withoutOverlapping(30);

/*
 * Tier 2b — the upcoming card while commissioners build it. Tuesday and
 * Wednesday are the build window (the slate is due Thursday noon), and a
 * group's build door only counts games carrying a line. With only the 04:00
 * `recent` pass on those days, a line ESPN posted at 9am sat unseen until
 * the next morning — measured 2026-09-22: 4 lined games on Sat Sep 26 after
 * the morning pass, and every group's build door shut on them. One request
 * per run, and 08:00-23:00 sits inside hours the live tier already keeps
 * the cluster awake for, so this buys freshness without new wakes at night.
 * A cron hour-range rather than between(): the overdue check reads the cron
 * alone, and a between() gap would read as a missed run every morning.
 */
Schedule::command('cfb:games --tier=current --year=current')
    ->cron('0 8-23 * * '.ScheduleClass::TUESDAY.','.ScheduleClass::WEDNESDAY)
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

// Tier 3 — last week plus this week. Two requests nightly (sixteen while ESPN
// refuses ranges — see SyncGames::scoreboard()). Picks up stat
// corrections and rescheduled games without touching the rest of the season.
Schedule::command('cfb:games --tier=recent --year=current')
    ->dailyAt('04:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Rankings. Polls drop Sunday afternoon and Tuesday evening.
 *
 * The CURRENT week only — 6 requests. The full-season variant re-reads all 18
 * weeks, which was ~126 requests twice a week to learn one new week of polls.
 * Published rankings never change retroactively, so re-syncing week 3 in
 * November is pure waste and a pointless write pass against a scale-to-zero
 * database. `cfb:sync --only=rankings` still exists for a backfill.
 */
Schedule::command('cfb:sync --only=rankings-current --year=current')
    ->days([ScheduleClass::SUNDAY, ScheduleClass::TUESDAY])
    ->at('19:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Predictors cost one request per game, so they are scoped to upcoming
 * fixtures — 80-100 a week per pass. Wednesday puts fresh matchup quality in
 * front of commissioners before the Wednesday-midnight slate deadline and
 * ahead of Thursday's autopilot; Thursday and Saturday morning keep the game
 * page's matchup predictor current through the week ESPN actually re-models.
 * The feed serves UPCOMING games only, so a projection not captured before
 * kickoff is unrecoverable — the cadence is the capture.
 */
foreach ([[ScheduleClass::WEDNESDAY, '06:00'], [ScheduleClass::THURSDAY, '06:00'], [ScheduleClass::SATURDAY, '08:00']] as [$day, $at]) {
    Schedule::command('cfb:sync --only=predictors')
        ->weeklyOn($day, $at)
        ->timezone($tz)
        ->when($inSeason)
        ->withoutOverlapping(60);
}

// Standings follow the games, so they run after the nightly game pass. The
// reconciler runs last and flags any disagreement for the admin panel.
Schedule::command('cfb:sync --only=standings --year=results')
    ->dailyAt('04:30')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:sync --only=compute --year=results')
    ->dailyAt('04:40')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:sync --only=reconcile --year=results')
    ->dailyAt('04:45')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

// Reference data barely moves. Conference membership can still change mid-year
// when ESPN corrects its tree, so this is weekly rather than annual — but never
// on a game day.
Schedule::command('cfb:sync --only=conferences --year=current')
    ->weeklyOn(ScheduleClass::TUESDAY, '03:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:sync --only=conferences --year=current')
    ->monthlyOn(1, '03:00')
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(60);

/*
 * Teams is the longest inline command in the schedule — 800 requests and
 * ~165 seconds, measured. It holds the app cluster awake for all of it, so
 * it runs at 03:20 on a Tuesday and monthly once the season ends.
 */
Schedule::command('cfb:sync --only=teams --year=current')
    ->weeklyOn(ScheduleClass::TUESDAY, '03:20')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping();

Schedule::command('cfb:sync --only=teams --year=current')
    ->monthlyOn(1, '03:20')
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping();

// A full-season reconcile, deliberately rare. Nine requests (~213 while ESPN
// refuses ranges — one per ET day, weekly). Next season's
// schedule publishes in the spring, so this keeps a monthly beat out of season.
Schedule::command('cfb:games --tier=season --year=current')
    ->weeklyOn(ScheduleClass::TUESDAY, '05:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:games --tier=season --year=current')
    ->monthlyOn(1, '05:00')
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(60);

/*
 * Bowls and the playoff, daily from the regular season's final week through
 * the title game — CfbCalendar::postseasonInView(). Every tier above
 * resolves the REGULAR season, so before this a bowl date was fetched only
 * by Tuesday's season pass, and selection Sunday's matchups sat as TBD vs
 * TBD in production for days (2026-12-07, all 47 games). The final regular
 * week is Army–Navy week, after selections, while phase() still reads
 * Regular — a phase gate alone kept this dark the week the matchups were
 * published. It is also what makes a bowl line daily instead of weekly:
 * the odds ride the same payload.
 *
 * Cost: one request per ET day from yesterday on that still holds an
 * unfinished postseason game — 18 measured on 2026-12-07 (47 games),
 * falling as the days are played, to 1 for the title game: ~36 a day at
 * the start, against ~213 for one weekly season pass. 04:10 rides the
 * `recent` tier's 04:00 wake, and 23:45 sits inside the live window, so a
 * playoff round decided that evening shows its next matchup the same night
 * without a wake of its own.
 *
 * The month guard goes first so the calendar question — a database read —
 * is only asked in the months it can be true.
 */
$postseasonInView = fn () => app(CfbCalendar::class)->postseasonInView();

Schedule::command('cfb:games --tier=postseason --year=current')
    ->dailyAt('04:10')
    ->timezone($tz)
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(60);

Schedule::command('cfb:games --tier=postseason --year=current')
    ->dailyAt('23:45')
    ->timezone($tz)
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(60);

/*
 * Bowl Pick'em's house slate, topped up after the morning postseason sync:
 * a matchup decided overnight joins the slate, and every line on a game
 * still to kick is moved to where the book has it now. A line is only ever
 * written BEFORE kickoff here — after it, `pickem:bowl-close` below settles
 * it once. Fifteen minutes behind the 04:10 sync, on the same gate.
 *
 * Without --force it only tops up a slate that exists; creating the house
 * group is a person running --force. Zero ESPN requests — DB only.
 */
Schedule::command('pickem:bowl-slate')
    ->dailyAt('04:25')
    ->timezone($tz)
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(30);

/*
 * The closing line. A bowl line moves until kickoff and the Undercard's
 * upset bonus is paid against where it CLOSED, which only ESPN's per-game
 * odds resource can say — the scoreboard drops its odds block at kickoff.
 * So this closes the line on every bowl game that has gone final and
 * regrades it; BowlMode pays no bonus until it has.
 *
 * Every five minutes inside the live window, which is when bowls finish, so
 * the bonus lands within minutes of the final. The command's first query is
 * its own guard: with no finished, unclosed bowl game it spends nothing.
 * Otherwise one request per game (two on a `$ref` stub), once — about one
 * per bowl across the whole postseason, and a game ESPN has no close for is
 * given up on six hours past kickoff rather than asked about forever.
 */
Schedule::command('pickem:bowl-close')
    ->everyFiveMinutes()
    ->timezone($tz)
    ->between('11:00', '03:00')
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(10);

/*
 * Bowl Pick'em's two reminders (bowl-pickem.md, slice 8), both DB only and
 * both inside the 08:00 wake the game-day window already pays for.
 *
 * bowl-remind: one message per person per GAME DAY, to whoever still owes a
 * pick on today's games. It runs every morning and answers for itself: a day
 * with no game still to kick sends nothing and is recorded as a zero, so the
 * schedule panel never reads a quiet day as a missed one.
 *
 * bowl-nudge: one mail, ever, to an unconfirmed player the day before their
 * seven days are up. A window can close on a day with no games, which is why
 * it is not part of the other command.
 */
Schedule::command('pickem:bowl-remind')
    ->dailyAt('08:00')
    ->timezone($tz)
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(30);

Schedule::command('pickem:bowl-nudge')
    ->dailyAt('08:00')
    ->timezone($tz)
    ->when($inSeason)
    ->when($postseasonInView)
    ->withoutOverlapping(30);

/*
 * The player layer. Rosters change slowly and cost one request per team, so
 * weekly is ample; nothing here is ever on a live path. Recruiting is capped
 * (see SyncRecruiting) and matters most through the signing periods.
 */
Schedule::command('cfb:players --only=rosters --year=current')
    ->weeklyOn(ScheduleClass::TUESDAY, '06:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

// The portal and signing classes still move rosters in the spring, just not
// weekly. This command only QUEUES a job per team, so it is cheap either way.
Schedule::command('cfb:players --only=rosters --year=current')
    ->monthlyOn(1, '06:00')
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:players --only=stats --year=results')
    ->weeklyOn(ScheduleClass::TUESDAY, '06:40')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Coach records. `--current` touches only each coach's LATEST season — career
 * history never changes retroactively, the same reasoning that stopped the
 * rankings sync re-reading eighteen weeks to learn one. Weekly during the
 * season keeps tenure records one game behind at worst; the full backfill is
 * `cfb:coaches --missing`, run once. Queued job per coach, so the scheduler
 * process stays free and one bad coach cannot abort the rest.
 */
Schedule::command('cfb:coaches --current')
    ->weeklyOn(ScheduleClass::TUESDAY, '07:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:sync --only=injuries --year=current')
    ->days([ScheduleClass::THURSDAY, ScheduleClass::FRIDAY])
    ->at('12:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Recruiting. A whole class is SIX requests now — the collection serves 1,000
 * a page and each item already carries its full document, so nothing is
 * fetched per prospect. That is why this syncs two classes rather than one.
 *
 * The classes worth refreshing are the one that just signed and the one being
 * recruited — `current` and `next`, resolved by the COMMAND at run time. It
 * used to sync `config('cfb.season')`, a fixed value that drifts a year
 * behind the class anybody is actually following; then it resolved
 * `currentYear()` HERE, which queried `seasons` while this file loaded —
 * and this file loads during every artisan command, including
 * package:discover on a deploy build whose database has no tables yet, so
 * the deploy died before migrations ran. Nothing in this file may touch the
 * database at load time; anything data-dependent belongs in a closure or in
 * the command itself.
 */
foreach (['current', 'next'] as $class) {
    Schedule::command("cfb:sync --only=recruiting --year={$class}")
        ->weeklyOn(ScheduleClass::WEDNESDAY, '03:00')
        ->timezone($tz)
        ->withoutOverlapping(60);
}

/*
 * News. The general feed is a rolling window of roughly six days and clamps
 * `limit` to 50 whatever you ask for, so history is ACCUMULATED here — a
 * missed run in season loses those articles from the national feed.
 *
 * Hourly in season, four times a day out of it. The request costs nothing;
 * the WAKE does. This was the only entry in the whole schedule running hourly
 * year-round, which meant that in June — with every other job guarded — it
 * alone woke a scale-to-zero app cluster 24 times a day to read a feed that
 * barely moves. Six-day window, six-hourly checks: nothing ages out unseen.
 *
 * (A team's own feed reaches back years, so `SyncTeamNews` can rebuild depth
 * later regardless; only the undifferentiated national feed is a true window.)
 */
Schedule::command('cfb:sync --only=news')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

Schedule::command('cfb:sync --only=news')
    ->everySixHours()
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(30);

/*
 * Per-team news, but only for teams somebody actually follows. 136 teams is too
 * many to refresh blindly for content nobody has asked to see; everyone else's
 * team page fetches on demand and caches. Cost tracks interest.
 */
Schedule::command('cfb:news:followed')
    ->twiceDaily(7, 19)
    ->timezone($tz)
    ->name('cfb:news:followed')
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:news:followed')
    ->dailyAt('07:00')
    ->timezone($tz)
    ->name('cfb:news:followed:offseason')
    ->when($offSeason)
    ->withoutOverlapping(60);

/*
 * The weekly email.
 *
 * TUESDAY morning, moved off Sunday 2026-08-22 when the pick'em results
 * announcement claimed Sunday noon. Both are BULK mail and both spend the
 * same `mail_daily_budget`, so sharing a day meant the second one released
 * its tail into Monday — and results that arrive after the group has
 * finished arguing are results nobody reads.
 *
 * Tuesday is not merely "not Sunday": it is the pick'em week's own turnover
 * (Cadence::TURNOVER_DOW), so the digest now lands as the new week opens
 * rather than competing with the old week's payoff. Still after the
 * 04:00-05:40 nightly block, which is the constraint that put it at 08:00 —
 * sending before it would report Saturday from Friday's data.
 *
 * Deliberately NOT `->when($inSeason)`. Almost everything else in this file is
 * gated, because there is nothing upstream to fetch in June; this is the
 * opposite case. The offseason is precisely when a football app has to keep
 * turning up, and the digest degrades on its own — no games means the empty
 * line, not an empty email.
 */
Schedule::command('cfb:newsletter')
    ->weeklyOn(ScheduleClass::TUESDAY, '08:00')
    ->timezone($tz)
    ->withoutOverlapping(60);

/*
 * Box scores for games that have finished.
 *
 * One request per game at 544 KB, so this is capped and runs after the nightly
 * game pass rather than during the day. A final game's summary can never
 * change, so `--missing` means each game is fetched exactly once, ever, and a
 * normal in-season night is only the ~60 games just played.
 *
 * This QUEUES one job per game rather than fetching inline — the scheduler
 * process stays free, and memory is bounded by the worker rather than growing
 * across a run. The shared rate limiter keeps the fan-out from raising upstream
 * load.
 *
 * A SAFETY NET, not the main path. SyncGames dispatches a summary the moment a
 * game flips to completed, so a Saturday 11pm final has its box score within
 * about a minute rather than at 05:00 the next morning. This catches anything
 * that job dropped — a failed fetch, a game finished while the live tier was
 * outside its window.
 */
Schedule::command('cfb:summaries --missing --limit=150')
    ->dailyAt('05:00')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * National leaders: one request for 1,300 leaderboard rows, the cheapest feed
 * in the app. The athlete resolve pass that follows is capped, so a leaderboard
 * naming players we have never seen cannot turn this into a slow job.
 */
Schedule::command('cfb:sync --only=leaders --year=results')
    ->dailyAt('05:30')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:sync --only=athletes')
    ->dailyAt('05:40')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Season totals, derived from box scores we already hold.
 *
 * Costs ZERO ESPN requests — it is arithmetic, not a feed — so it can run
 * often. Placed after the summary sweep so a Saturday's box scores are folded
 * in before anyone reads a leaderboard on Sunday morning.
 *
 * It exists because ESPN's national leaders feed spans every division and only
 * about half its top 100 is FBS, so a scoped leaderboard read from it collapses:
 * the MAC had FOUR players in the national top 100 for passing yards. Ranking
 * our own aggregates gives that conference 43.
 */
/*
 * The CURRENT season only. A finished season's totals cannot change, and
 * recomputing all six nightly is ~18 season/type rounds over 305,000
 * box-score lines — half an hour of compute to learn what one season did
 * yesterday. Same reasoning as the rankings tier, which stopped re-reading
 * eighteen weeks of published polls to pick up one new week.
 *
 * Scoping matters for more than cost: a scheduled command holds the app
 * cluster awake, and one that outruns the sleep timeout can be cut off
 * mid-pass. `cfb:aggregate` with no --year is still the backfill path.
 */
Schedule::command('cfb:aggregate --year=results')
    ->dailyAt('05:15')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

/*
 * Five prunables ride the same wake. Read inbox rows retire at ninety
 * days (StoredNotification — unread ones never age out). Reported JavaScript
 * errors keep a month, which is four passes of the weekly advisor that reads
 * them. The raw clickstream keeps the same month, deliberately the same one:
 * ActivityEvent::KEEP_DAYS is the ceiling on the only table in the app that
 * pairs a person with the screens they read, and matching ClientError means
 * an error can be read against the traffic that produced it for exactly as
 * long as the error row survives. Its rollups — page_views_daily and
 * user_days — are counts, are not prunable, and are what live on.
 * The feed-run ledger keeps a fortnight —
 * the live tier writes a row a minute all Saturday, so in season this trims
 * daily; off season the writers are monthly and the trim rides an hour the
 * news sync is already keeping the cluster awake for.
 *
 * Users joins the pass for the verification self-destruct: never-verified
 * accounts older than User::VERIFICATION_GRACE_DAYS go, and only ever AFTER
 * the reminder below has warned them — prunable() refuses anyone without a
 * three-day-old `verification_reminded_at`, so the weekly off-season cadence
 * can only ever delay past the promise, never beat it.
 *
 * Spent sign-in links go once the link they burned is past its own expiry —
 * by then its signature refuses it with or without the row.
 */
Schedule::command('model:prune', ['--model' => [ActivityEvent::class, ClientError::class, FeedRun::class, User::class, StoredNotification::class, SignInLinkUse::class]])
    ->dailyAt('04:50')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('model:prune', ['--model' => [ActivityEvent::class, ClientError::class, FeedRun::class, User::class, StoredNotification::class, SignInLinkUse::class]])
    ->weeklyOn(ScheduleClass::SUNDAY, '07:10')
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(60);

/*
 * The funnel counters, out of Redis and into `ux_events`.
 *
 * Rides the same 04:00-07:00 wake as the prunes above rather than earning one
 * of its own — it spends no ESPN requests and writes at most eight rows, and a
 * scheduled task holds a scale-to-zero cluster up for the whole sleep timeout.
 * UNGATED by season: onboarding, invites and the tour happen year-round, and a
 * counter that only persists in-season loses exactly the quiet months where a
 * funnel problem is cheapest to find.
 */
/*
 * Where College GameDay is broadcasting from this Saturday.
 *
 * SUNDAY THROUGH THURSDAY, and the days are the whole design. ESPN announces
 * the site about a week ahead, usually Sunday or Monday, so the window opens
 * on Sunday; Friday and Saturday are pointless because by then the answer is
 * either known or it is not coming. The command stops for the week the moment
 * a Saturday resolves, so a normal week is one or two runs of the five.
 *
 * ONE request, not through EspnClient, so it spends nothing from the ESPN
 * budget. 09:07 rather than 09:00 keeps it off the hour everything else
 * reaches for, and it rides a wake the morning block already needs.
 */
Schedule::command('cfb:gameday')
    ->days([ScheduleClass::SUNDAY, ScheduleClass::MONDAY, ScheduleClass::TUESDAY, ScheduleClass::WEDNESDAY, ScheduleClass::THURSDAY])
    ->at('09:07')
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(60);

Schedule::command('cfb:ux-rollup')
    ->dailyAt('04:55')
    ->timezone($tz)
    ->withoutOverlapping(60);

/*
 * The clickstream, out of Redis and into `activity_events`.
 *
 * In season the cluster is ALREADY awake 08:00-03:00 for the live tier, the
 * kickoff alerts and the pick reminders, so five minutes adds no wake of its
 * own — and five minutes is the staleness a Saturday widget tolerates, since
 * the number people look at during a slate is the one moving. The window ends
 * at 03:00 for the same reason the live tier's does: a West Coast night game
 * is still being read at 2am.
 *
 * Off season it rides the six-hourly news wake EXACTLY, so June stays asleep.
 * A drain is not worth a wake: RecordActivity::MAXLEN is 200,000 entries, which
 * covers six offseason hours many times over, and nothing reads the rollups
 * hourly in June anyway.
 */
Schedule::command('cfb:activity-drain')
    ->everyFiveMinutes()
    ->timezone($tz)
    ->between('08:00', '03:00')
    ->when($inSeason)
    ->withoutOverlapping(5);

Schedule::command('cfb:activity-drain')
    ->everySixHours()
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(30);

/*
 * Yesterday, folded into the two tables that live on. 04:56 puts it one
 * minute behind `cfb:ux-rollup` on the wake the prunes already pay for, and
 * UNGATED by season for the same reason that one is: people read screens
 * year-round, and a rollup that only ran in season would leave exactly the
 * quiet months unmeasured — the months where a drop in attention is cheapest
 * to notice.
 *
 * It drains before it rolls, so a day is complete before it is stated.
 */
Schedule::command('cfb:activity-rollup')
    ->dailyAt('04:56')
    ->timezone($tz)
    ->withoutOverlapping(60);

/*
 * And today so far, hourly, inside the in-season window the drain already
 * keeps. This is what stops a Saturday dashboard reading yesterday's league:
 * `--today` is the same code path over a partial day, upserting the cells it
 * already wrote, and the dashboards label it "so far" rather than pretending
 * the last point is a finished day. Off season the daily pass is enough.
 */
Schedule::command('cfb:activity-rollup --today')
    ->hourly()
    ->timezone($tz)
    ->between('08:00', '03:00')
    ->when($inSeason)
    ->withoutOverlapping(30);

/*
 * The self-destruct warning, three days ahead of the prune above. Ungated
 * like the newsletter — signups are year-round, so the countdown has to be —
 * and at 07:00 it rides a wake the followed-news sync already pays for in
 * both halves of the year. Sending is what ARMS the purge: an account the
 * mail never reached is never deleted.
 */
Schedule::command('cfb:verification-reminders')
    ->dailyAt('07:00')
    ->timezone($tz)
    ->withoutOverlapping(60);

/*
 * Kickoff alerts, swept every five minutes across a fifteen-minute
 * lookahead — an alert lands ten to fifteen minutes before kick. Confined
 * to the live window the every-minute score tier already keeps awake, and
 * season-gated with it, so this adds no scale-to-zero wakes of its own.
 * The per-game stamp inside the command is what makes the overlap of
 * window and cadence send once.
 */
Schedule::command('cfb:kickoff-alerts')
    ->everyFiveMinutes()
    ->timezone($tz)
    ->between('11:00', '03:00')
    ->when($inSeason)
    ->withoutOverlapping(5);

/*
 * The pick'em deadline sweep: past the week's slate deadline, any contest
 * still without a published slate gets the standard card, so a group is
 * never hung out to dry by a commissioner who lost track of Tuesday.
 * Hourly and DB-only — before the deadline each run exits in one query,
 * and the deadline itself is admin-configurable (Cadence), so the hour
 * grain is what makes "end of day" mean end of day whatever it is set to.
 */
Schedule::command('pickem:publish-slates')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

/*
 * "Your picks are due" — a day out from first kickoff, then ninety minutes
 * out. Anchored on the first KICKOFF, never the commissioner's deadline:
 * that is when an unpublished slate forfeits to the standard card, while
 * players lock game by game at kickoff.
 *
 * This is the one NEW wake pattern the notification phase adds, and the
 * window is why. The live tier already holds 11:00-03:00 awake, but a
 * Friday-lunchtime wave one and a Saturday-morning last call both fall
 * outside it, so the window has to open at 08:00. The cost is small and
 * bounded: the sweep is DB-only, and its first query is its own guard —
 * `status = published AND stamp IS NULL` over a table bounded by contests
 * times Saturdays, so a tick with nothing due is one indexed read.
 */
Schedule::command('pickem:remind')
    ->everyFifteenMinutes()
    ->timezone($tz)
    ->between('08:00', '23:45')
    ->when($inSeason)
    ->withoutOverlapping(30);

/*
 * The settle sweep: rescue grading for games that went final without their
 * event, and turn slates official once the week passes the stat-settling
 * window (Cadence::officialFinal — Sunday noon ET by default). Payouts
 * happen only here, keyed, so an hourly cadence risks nothing twice.
 */
Schedule::command('pickem:settle')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

/*
 * The lobby's shelf: at least one open public room per available mode for
 * the current week. The join hook restocks on fill in real time; this is
 * the belt that opens the week's first rooms and repairs any gap.
 */
Schedule::command('pickem:open-lobbies')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

/*
 * The net under the merge webhook: GitHub never retries a failed delivery,
 * so a merge whose webhook landed mid-deploy is closed here instead. DB plus
 * one GitHub read per In review card, and a no-op until GITHUB_READ_TOKEN is
 * set. Six-hourly off-season, like the news sync, so June still sleeps.
 */
Schedule::command('cfb:workbook:reconcile')
    ->hourly()
    ->timezone($tz)
    ->when($inSeason)
    ->withoutOverlapping(30);

Schedule::command('cfb:workbook:reconcile')
    ->everySixHours()
    ->timezone($tz)
    ->when($offSeason)
    ->withoutOverlapping(30);
