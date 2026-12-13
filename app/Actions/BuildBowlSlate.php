<?php

namespace App\Actions;

use App\Enums\ContestMode;
use App\Exceptions\BowlSlateRefused;
use App\Models\Contest;
use App\Models\Game;
use App\Models\Group;
use App\Models\Ranking;
use App\Models\Season;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\Week;
use App\Services\CfbCalendar;
use App\Services\Contests\BowlLine;
use App\Services\Contests\BowlMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bowl Pick'em's one house slate: read every postseason game, decide each
 * one's tier ONCE where a person can read it, and add what is ready
 * (docs/plans/bowl-pickem.md, slice 4). Zero ESPN requests — everything it
 * reads, the postseason sync and the rankings sync have already written.
 *
 * Two halves on purpose. plan() reads and decides and writes nothing, so a
 * dry run prints exactly what a real run would do. apply() writes that plan:
 * it ADDS games and moves lines, it never removes a game, and it never
 * changes the tier of a game somebody has picked.
 *
 * The tiers:
 *
 *  - Playoff, from the note's round wording. A `College Football Playoff…`
 *    note in a form this does not know STOPS the run: a guessed round is a
 *    wrong price on the games that matter most.
 *  - `FCS…` notes are not bowls and are left out.
 *  - Main Card when either team is in the season's FINAL CFP release —
 *    the `cfp` poll filed under the regular season's last week, the
 *    selection-day rankings. If that release is not in `rankings` the run
 *    STOPS: tiering every bowl Undercard because the data was missing is
 *    the default-for-missing-data bug.
 *  - Undercard otherwise. A bowl with a TBD team cannot be tiered and is left
 *    off, named, on every run. The Celebration Bowl is the standing case: its
 *    teams are FCS and never arrive in the FBS feed, so it never gets teams
 *    and is never on the slate. That is correct, not a failure.
 *
 * A line is written only BEFORE kickoff, and until then it MOVES: every run
 * rewrites it to where the book has it now (decided 2026-12-11 — frozen
 * once, a line set on Dec 7 was a month stale by the January bowls, and a
 * favorite that flipped left the upset chip on the team the books favored).
 * After kickoff this never touches a line. CloseBowlLine settles it once, at
 * the close, and that closing line is the Undercard's upset test. When the
 * book shows nothing, the last line seen stands: a blank is never written
 * over a line.
 *
 * The slate may be given a FIRST DAY (config cfb.bowl_first_day, decided
 * 2026-12-11): a game not yet on the slate that kicks off before the start
 * of that day, Eastern, is left off and named, on the first build and on
 * every top-up. Unset means no first day and every game is offered. A value
 * that is not a real date STOPS the run — it is never read as "none". And it
 * only keeps games off: one already on the slate stays, as every row does.
 */
class BuildBowlSlate
{
    /** The poll whose final release decides the Main Card. */
    public const CFP_POLL = 'cfp';

    public const HOUSE_NAME = 'Bowl Pick\'em';

    public const ADD = 'add';

    public const KEEP = 'keep';

    public const RETIER = 'retier';

    public const SKIP = 'skip';

    /** What a run does to a game's line: nothing to state, a first line, a moved one, one that stands, one settled at the close. */
    public const LINE_NONE = 'none';

    public const LINE_SET = 'set';

    public const LINE_MOVE = 'move';

    public const LINE_HOLDS = 'holds';

    public const LINE_CLOSED = 'closed';

    public function __construct(private CfbCalendar $calendar, private PublishSlate $publish) {}

    /**
     * Whether this season's house slate exists — the scheduled run's first
     * question, asked before anything is read that could refuse: with no
     * slate there is nothing to top up, and a day before launch is not a
     * failure.
     */
    public function slateExists(): bool
    {
        $contest = $this->houseContest($this->calendar->currentYear());

        return $contest !== null && $this->houseSlate($contest) !== null;
    }

    /**
     * What a run would do, decided and written nowhere.
     *
     * @return array{
     *     year: int,
     *     week: Week,
     *     contest: ?Contest,
     *     slate: ?Slate,
     *     cfp_release: string,
     *     first_day: ?CarbonImmutable,
     *     rows: list<array{game: Game, action: string, tier: ?int, stored_tier: ?int, stored_line: ?array, reason: ?string, line: string, write: ?array, placeholder: bool, before_first_day: bool}>,
     * }
     *
     * @throws BowlSlateRefused
     */
    public function plan(): array
    {
        // Read once, and first: an unreadable first day refuses the run
        // before anything else is decided.
        $firstDay = $this->firstDay();

        $year = $this->calendar->currentYear();

        $postseason = Season::query()->where(['year' => $year, 'type' => Season::POSTSEASON])->first()
            ?? throw new BowlSlateRefused("There is no {$year} postseason season row. Run the postseason sync first: cfb:games --tier=postseason --year=current.");

        $weeks = Week::query()->where('season_id', $postseason->id)->get();

        if ($weeks->count() !== 1) {
            throw new BowlSlateRefused("The {$year} postseason holds {$weeks->count()} week rows; the bowl slate expects ESPN's one \"Bowls\" week. Look before building.");
        }

        $week = $weeks->sole();
        [$ranked, $release] = $this->finalCfpRelease($year);

        $contest = $this->houseContest($year);
        $slate = $contest === null ? null : $this->houseSlate($contest);
        $onSlate = $slate === null
            ? collect()
            : $slate->games()->withCount('picks')->get()->keyBy('game_id');

        $games = Game::query()
            ->where('season_id', $postseason->id)
            ->with(['odds', 'homeTeam:id,display_name,short_display_name', 'awayTeam:id,display_name,short_display_name'])
            ->orderBy('kickoff_at')
            ->orderBy('id')
            ->get();

        $rows = $games->map(fn (Game $game) => $this->row($game, $week, $ranked, $onSlate->get($game->id), $firstDay))->all();

        return [
            'year' => $year,
            'week' => $week,
            'contest' => $contest,
            'slate' => $slate,
            'cfp_release' => $release,
            'first_day' => $firstDay,
            'rows' => $rows,
        ];
    }

    /**
     * The slate's first day — the START of that day in cfb.timezone — or
     * null when none is set, which offers every game.
     *
     * Only null is "none". Anything else has to be a real date written
     * YYYY-MM-DD, and one that is not STOPS the run: a game that reaches the
     * slate is never removed, so a typo read as "no first day" could not be
     * taken back.
     *
     * @throws BowlSlateRefused on a value that is not a strict Y-m-d date
     */
    public function firstDay(): ?CarbonImmutable
    {
        $value = config('cfb.bowl_first_day');

        if ($value === null) {
            return null;
        }

        if (is_string($value)
            && preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $date) === 1
            && checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            return CarbonImmutable::create((int) $date[1], (int) $date[2], (int) $date[3], 0, 0, 0, config('cfb.timezone'));
        }

        $read = is_scalar($value) ? var_export($value, true) : get_debug_type($value);

        throw new BowlSlateRefused("BOWL_FIRST_DAY reads {$read}, which is not a real date written YYYY-MM-DD. Refusing to guess the slate's first day. Fix the value, or remove the variable for no first day.");
    }

    /**
     * Why the slate's first day keeps a game off, or null when it does not:
     * no first day is set, or the game kicks off on or after it. The first
     * minute of the day is on the slate.
     *
     * Compared as instants, so the day is the EASTERN day: 10pm ET on the
     * 17th is 03:00 UTC on the 18th and is still before the 18th. A game
     * with no kickoff time cannot be placed on either side, so with a first
     * day set it is left off rather than guessed onto the slate.
     */
    public function firstDayReason(Game $game, ?CarbonImmutable $firstDay): ?string
    {
        if ($firstDay === null) {
            return null;
        }

        $day = $firstDay->format('D M j');

        if ($game->kickoff_at === null) {
            return "has no kickoff time, so it cannot be placed against the slate's first day, {$day}";
        }

        return $game->kickoff_at->lt($firstDay) ? "kicks off before the slate's first day, {$day}" : null;
    }

    /**
     * Write the plan. Creating the house group, its contest and its slate is
     * allowed only when `$create` is true — a person running --force. The
     * scheduled run tops up a slate that exists and creates nothing.
     *
     * @return array{created: bool, added: int, lines: int, retiered: int, published: list<string>|null}
     */
    public function apply(array $plan, bool $create): array
    {
        return DB::transaction(function () use ($plan, $create) {
            $slate = $plan['slate'];
            $created = false;

            if ($slate === null) {
                if (! $create) {
                    throw new BowlSlateRefused("There is no {$plan['year']} bowl slate yet. A person creates it: pickem:bowl-slate --force.");
                }

                $slate = $this->createHouse($plan['year'], $plan['week']);
                $created = true;
            }

            $position = (int) $slate->games()->max('position');
            $added = $lines = $retiered = 0;

            foreach ($plan['rows'] as $row) {
                $game = $row['game'];

                if ($row['action'] === self::ADD) {
                    SlateGame::query()->create([
                        'slate_id' => $slate->id,
                        'game_id' => $game->id,
                        'tier' => $row['tier'],
                        'position' => ++$position,
                        ...($row['write'] ?? []),
                    ]);

                    $added++;
                    $lines += $row['write'] === null ? 0 : 1;

                    continue;
                }

                if ($row['action'] === self::RETIER || ($row['action'] === self::KEEP && $row['write'] !== null)) {
                    $slateGame = $slate->games()->where('game_id', $game->id)->sole();

                    if ($row['action'] === self::RETIER) {
                        $slateGame->tier = $row['tier'];
                        $retiered++;
                    }

                    // Read off the row as it is NOW: a line closed since the
                    // plan was drawn is never moved again.
                    if ($row['write'] !== null && $slateGame->line_closed_at === null) {
                        $slateGame->fill($row['write']);
                        $lines++;
                    }

                    $slateGame->save();
                }
            }

            // A slate that has never been published goes out through the one
            // publish door, which validates it with BowlMode's own rules.
            $published = null;

            if ($slate->status === Slate::DRAFT) {
                $published = $this->publish->force($slate->fresh());

                if ($published !== []) {
                    throw new BowlSlateRefused('The bowl slate would not publish: '.implode(', ', $published).'.');
                }
            }

            return [
                'created' => $created,
                'added' => $added,
                'lines' => $lines,
                'retiered' => $retiered,
                'published' => $published,
            ];
        });
    }

    /**
     * The tier a postseason game belongs in, from its note and the final CFP
     * release, or null with the reason it cannot be tiered.
     *
     * @param  list<int>  $ranked
     * @return array{0: ?int, 1: ?string}
     *
     * @throws BowlSlateRefused on a playoff note this does not recognize
     */
    public function tierFor(Game $game, array $ranked): array
    {
        $note = trim((string) $game->note);

        if ($note === '') {
            return [null, 'carries no note, so it is not a bowl or playoff game'];
        }

        if (Str::startsWith($note, 'FCS')) {
            return [null, 'is an FCS game, not a bowl'];
        }

        if (Str::startsWith($note, 'College Football Playoff')) {
            return [match (true) {
                Str::contains($note, 'National Championship') => 1,
                Str::contains($note, 'Semifinal') => 2,
                Str::contains($note, 'Quarterfinal') => 3,
                Str::contains($note, 'First Round') => 4,
                default => throw new BowlSlateRefused("Game {$game->id} reads \"{$note}\", a playoff note with no round this knows. Refusing to guess its tier."),
            }, null];
        }

        if ($game->home_team_id === null || $game->away_team_id === null) {
            return [null, $game->home_team_id === null && $game->away_team_id === null
                ? 'has no teams in the feed — an FCS bowl never gets any'
                : 'is still waiting on a team; added on the run after it lands'];
        }

        $mainCard = in_array($game->home_team_id, $ranked, true) || in_array($game->away_team_id, $ranked, true);

        return [$mainCard ? BowlMode::MAIN_CARD_TIER : BowlMode::UNDERCARD_TIER, null];
    }

    /**
     * Whether a kickoff reads exactly midnight Eastern — a placeholder time
     * more often than a real one. Picks lock on the clock, so a placeholder
     * locks a game hours early; the dry run names every one for a person.
     */
    public static function isPlaceholderKickoff(Game $game): bool
    {
        return $game->kickoff_at !== null
            && $game->kickoff_at->timezone(config('cfb.timezone'))->format('H:i') === '00:00';
    }

    /**
     * @return array{game: Game, action: string, tier: ?int, stored_tier: ?int, stored_line: ?array, reason: ?string, line: string, write: ?array, placeholder: bool, before_first_day: bool}
     */
    private function row(Game $game, Week $week, array $ranked, ?SlateGame $existing, ?CarbonImmutable $firstDay): array
    {
        // Asked of every game, the early ones included: a playoff note with
        // no round this knows stops the run wherever the game falls.
        [$tier, $reason] = $this->tierFor($game, $ranked);
        $early = $this->firstDayReason($game, $firstDay);

        $row = [
            'game' => $game,
            'action' => self::SKIP,
            'tier' => $tier,
            'stored_tier' => $existing?->tier,
            'stored_line' => $this->storedLine($existing),
            'reason' => $reason,
            'line' => self::LINE_NONE,
            'write' => null,
            'placeholder' => self::isPlaceholderKickoff($game),
            'before_first_day' => $early !== null,
        ];

        if ($existing === null && $early !== null) {
            // Whatever else is true of it, it is not offered. The day is the
            // reason that holds on every later run.
            $row['reason'] = $early;

            return $row;
        }

        if ($existing !== null) {
            $row['action'] = self::KEEP;
            $row['write'] = $this->lineToWrite($game, $existing);
            $row['line'] = $this->lineState($existing, $row['stored_line'], $row['write']);

            if ($tier !== null && $tier !== $existing->tier) {
                if ($existing->picks_count > 0) {
                    $row['reason'] = "now reads tier {$tier}, keeps tier {$existing->tier}: it has picks";
                    $row['tier'] = $existing->tier;
                } else {
                    $row['action'] = self::RETIER;
                }
            } elseif ($tier === null) {
                // On the slate already and no longer tierable (a team went
                // back to TBD): it stays as it was. Never removed.
                $row['tier'] = $existing->tier;
            }

            if ($early !== null) {
                // The first day only keeps games OFF. This one reached the
                // slate before the day was set, so it stays — and the plan
                // says why a game ahead of the first day is still here.
                $row['reason'] = implode('; ', array_filter([$row['reason'], "{$early}, and stays: it was already on the slate"]));
            }

            return $row;
        }

        if ($tier === null) {
            return $row;
        }

        if ($game->week_id !== $week->id) {
            $row['reason'] = 'is not filed in the postseason week';

            return $row;
        }

        if ($game->hasKickedOff()) {
            $row['reason'] = 'kicked off before it reached the slate';

            return $row;
        }

        $row['action'] = self::ADD;
        $row['write'] = $this->lineToWrite($game, null);
        $row['line'] = $row['write'] === null ? self::LINE_NONE : self::LINE_SET;

        return $row;
    }

    /**
     * The line to write, or null: only before kickoff, never on a row whose
     * line has closed, and only when it differs from what the row holds. The
     * book's own current number (BowlLine::current), rewritten on every run
     * until the game kicks, so the card moves with the market. Null when the
     * book shows nothing — what is stored stands.
     *
     * @return array{spread: ?float, market_spread: float, favorite_team_id: ?int, odds_provider: ?string, odds_captured_at: mixed}|null
     */
    private function lineToWrite(Game $game, ?SlateGame $existing): ?array
    {
        if ($game->hasKickedOff() || $existing?->line_closed_at !== null) {
            return null;
        }

        if ($game->home_team_id === null || $game->away_team_id === null) {
            return null;
        }

        $line = BowlLine::current($game);

        if ($line === null || $existing === null) {
            return $line;
        }

        // Compared through the model's own casts, on a copy: plan() writes
        // nothing, the row in hand included.
        return (clone $existing)->fill($line)->isDirty(array_keys($line)) ? $line : null;
    }

    /**
     * The line a row holds, as the plan prints it, or null when it holds
     * none. A pick'em is a line: the book's number is zero and nobody is the
     * favorite.
     *
     * @return array{favorite_team_id: ?int, market_spread: ?float}|null
     */
    private function storedLine(?SlateGame $existing): ?array
    {
        if ($existing === null || ($existing->favorite_team_id === null && $existing->market_spread === null)) {
            return null;
        }

        return [
            'favorite_team_id' => $existing->favorite_team_id,
            'market_spread' => $existing->market_spread,
        ];
    }

    /**
     * What this run does to a row's line. A rewrite that only carries a
     * newer capture time is the same line still standing, not a move.
     *
     * @param  array{favorite_team_id: ?int, market_spread: ?float}|null  $stored
     */
    private function lineState(SlateGame $existing, ?array $stored, ?array $write): string
    {
        if ($existing->line_closed_at !== null) {
            return self::LINE_CLOSED;
        }

        if ($write === null) {
            return $stored === null ? self::LINE_NONE : self::LINE_HOLDS;
        }

        if ($stored === null) {
            return self::LINE_SET;
        }

        $same = $stored['favorite_team_id'] === $write['favorite_team_id']
            && $stored['market_spread'] !== null
            && abs($stored['market_spread']) === abs($write['market_spread']);

        return $same ? self::LINE_HOLDS : self::LINE_MOVE;
    }

    /**
     * The team ids in the season's final CFP release, and a label for it.
     *
     * @return array{0: list<int>, 1: string}
     *
     * @throws BowlSlateRefused when the release is not there
     */
    private function finalCfpRelease(int $year): array
    {
        $regular = Season::query()->where(['year' => $year, 'type' => Season::REGULAR])->first();
        $finalWeek = $regular === null
            ? null
            : Week::query()->where('season_id', $regular->id)->orderByDesc('number')->first();

        $teams = $finalWeek === null
            ? []
            : Ranking::query()
                ->where('season_id', $regular->id)
                ->where('week_id', $finalWeek->id)
                ->where('poll', self::CFP_POLL)
                ->pluck('team_id')
                ->map(fn ($id) => (int) $id)
                ->all();

        if ($teams === []) {
            $where = $finalWeek === null ? "the {$year} regular season's final week" : "{$year} regular-season week {$finalWeek->number}";

            throw new BowlSlateRefused("The final CFP rankings are not in `rankings` (poll cfp, {$where}). Without them no bowl can be called Main Card, and tiering every bowl Undercard would be wrong. Sync rankings, then run again.");
        }

        return [$teams, count($teams)." teams, {$year} week {$finalWeek->number}"];
    }

    /** The bowl house's contest (Contest::scopeBowlHouse) — the season's one Bowl contest. */
    private function houseContest(int $year): ?Contest
    {
        $contests = Contest::query()->bowlHouse($year)->get();

        if ($contests->count() > 1) {
            throw new BowlSlateRefused("There are {$contests->count()} {$year} bowl contests; there should be one. Look before building.");
        }

        return $contests->first();
    }

    private function houseSlate(Contest $contest): ?Slate
    {
        $slates = Slate::query()->where('contest_id', $contest->id)->get();

        if ($slates->count() > 1) {
            throw new BowlSlateRefused("The bowl contest holds {$slates->count()} slates; it should hold one. Look before building.");
        }

        return $slates->first();
    }

    private function createHouse(int $year, Week $week): Slate
    {
        // Retried against the unique index, CreateGroup's way.
        do {
            $code = Str::upper(Str::random(8));
        } while (Group::query()->where('code', $code)->exists());

        $group = Group::query()->create([
            'name' => self::HOUSE_NAME,
            'code' => $code,
            'kind' => Group::KIND_BOWL,
        ]);

        $contest = Contest::query()->create([
            'group_id' => $group->id,
            'season_year' => $year,
            'mode' => ContestMode::Bowl,
        ]);

        return Slate::query()->create([
            'contest_id' => $contest->id,
            'week_id' => $week->id,
            'saturday' => null,
            'status' => Slate::DRAFT,
        ]);
    }
}
