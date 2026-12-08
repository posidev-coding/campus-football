<?php

namespace App\Support;

use App\Enums\ContestMode;
use App\Enums\LobbyFlavor;
use App\Models\Contest;
use App\Models\Game;
use App\Models\Group;
use App\Models\Slate;
use App\Models\Week;
use App\Services\CfbCalendar;
use App\Services\Contests\SuggestSlate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use JsonException;

/**
 * Is Pick'em ready to be shown to people who are not admins?
 *
 * The `pickem` Pennant flag is one line, and flipping it is the cheap part.
 * The expensive part is everything that has to already be TRUE underneath
 * it: a real week resolved from the calendar, public rooms with published
 * slates for that week, enough lined games to build next week's, and the
 * three scheduled sweeps actually registered. A flag flipped over any one of
 * those missing lands a new user on an empty room, which is the one first
 * impression that cannot be taken back.
 *
 * Shaped like {@see CoverageReport} on purpose — same row keys, so the same
 * terminal renderer prints both and a future admin page can show them side
 * by side.
 *
 * Nothing here writes, and nothing here flips the flag. It answers a
 * question; the decision stays a person's.
 */
class PickemPreflight
{
    public const OK = 'ok';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** Below this many lined games, a full slate cannot be built on the card. */
    public const LINED_GAMES_NEEDED = 15;

    public function __construct(private CfbCalendar $calendar) {}

    /**
     * @return list<array{key: string, label: string, status: string, detail: string, remedy: string|null}>
     */
    public function checks(): array
    {
        $year = $this->calendar->currentYear();
        $weekId = $this->calendar->defaultWeekId($year);
        $week = $weekId === null ? null : Week::find($weekId);

        /*
         * THE WEEKLY CADENCE IS DARK while the postseason is in view: the
         * deadline sweep, the stocking sweep and spawn-on-fill all stand down
         * on CfbCalendar::postseasonInView() (bowl-pickem.md, slice 2). Every
         * row that measures that cadence would read red or amber from
         * Army–Navy week to the title game — no rooms, no group slates, never
         * fifteen lined Saturday games — and the advisor would file it weekly
         * as a fault. It is the designed state, so those four rows say so,
         * on the same gate the sweeps read and never on phase() or a date.
         */
        if ($this->calendar->postseasonInView()) {
            return [
                $this->calendarCheck($year, $week),
                $this->dark('rooms', 'Open public rooms'),
                $this->dark('flavors', 'Specialty rooms'),
                $this->dark('groups', 'Group slates'),
                $this->dark('lines', 'Lined games'),
                $this->settingsCheck(),
                $this->scheduleCheck(),
                $this->flagCheck(),
                $this->storedValuesCheck(),
            ];
        }

        return [
            $this->calendarCheck($year, $week),
            $this->roomsCheck($week),
            $this->flavorsCheck($week),
            $this->groupsCheck($year, $week),
            $this->linedGamesCheck($week),
            $this->settingsCheck(),
            $this->scheduleCheck(),
            $this->flagCheck(),
            $this->storedValuesCheck(),
        ];
    }

    public function failing(): int
    {
        return collect($this->checks())->where('status', self::FAIL)->count();
    }

    /**
     * The season is never hardcoded — it is asked for, and a season exists in
     * the database months before it is played, so "no current week" is a real
     * state rather than an error.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function calendarCheck(int $year, ?Week $week): array
    {
        if ($week === null) {
            return $this->row(
                'calendar',
                'Calendar week',
                self::FAIL,
                "No default week resolves for {$year}.",
                "cfb:sync --year={$year}",
            );
        }

        $detail = "{$year} · {$week->name}.";

        // Inside a split opening week, ESPN's name ("Week 1") and the card
        // being played can disagree — say which card the clock is on.
        if (Cadence::splitBoundary($week) !== null) {
            $detail = "{$year} · {$week->name} · playing ".Cadence::displayWeekLabel($week, Cadence::currentSaturday()).'.';
        }

        return $this->row('calendar', 'Calendar week', self::OK, $detail);
    }

    /**
     * A flipped flag sends everybody who has no group to the lobby, so the
     * lobby has to be stocked BEFORE the flip, not by the sweep an hour
     * after it.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function roomsCheck(?Week $week): array
    {
        if ($week === null) {
            return $this->row('rooms', 'Open public rooms', self::FAIL, 'No week to stock rooms for.', 'pickem:open-lobbies');
        }

        $saturday = Cadence::activeSaturday($week);

        if ($saturday === null) {
            return $this->row('rooms', 'Open public rooms', self::FAIL, 'No Saturday to stock rooms for.', 'cfb:games --tier=current --year=current');
        }

        // Sunday and Monday still point at the Saturday just played, and a
        // played card can never be seated — the shelf is closed, not short.
        if (Cadence::played($week, $saturday)) {
            return $this->row('rooms', 'Open public rooms', self::OK, $this->closed($saturday));
        }

        // The red line is the three STANDARD rooms — a specialty room of
        // the same mode must never satisfy a shelf it does not stock.
        $open = Group::query()
            ->where('kind', Group::KIND_LOBBY)
            ->where('week_id', $week->id)
            ->whereNull('flavor')
            ->whereNull('filled_at')
            ->pluck('id');

        $stocked = Slate::query()
            ->whereIn('status', [Slate::PUBLISHED, Slate::PRELIM])
            ->where('saturday', $saturday->format('Y-m-d'))
            ->whereHas('contest', fn ($query) => $query->whereIn('group_id', $open))
            ->with('contest:id,group_id,mode')
            ->get()
            ->pluck('contest.mode')
            ->unique();

        /*
         * A mode the Saturday cannot seat is EXEMPT, not missing — the
         * opening card holds eight usable games, and failing the fifteen-
         * game shelves all week would teach the reader to ignore red.
         */
        $exempt = collect(ContestMode::offered())
            ->reject(fn (ContestMode $mode) => $stocked->contains($mode))
            ->filter(fn (ContestMode $mode) => LobbyCatalog::resolve($mode, null, $week, $saturday) === null);

        $missing = collect(ContestMode::offered())
            ->reject(fn (ContestMode $mode) => $stocked->contains($mode))
            ->reject(fn (ContestMode $mode) => $exempt->contains($mode))
            ->map(fn (ContestMode $mode) => $mode->label());

        $exemptNote = $exempt->isEmpty()
            ? ''
            : ' '.$exempt->map(fn (ContestMode $mode) => $mode->label())->implode(', ').': not enough games this Saturday.';

        /*
         * NOTHING SEATABLE IS NOT A PASS. When every mode is exempt the
         * count reads "0 of 0 stocked" and went green, beside a lines row
         * reading red for the same card, on exactly the Saturday somebody
         * needed to see it (CFB-99, Sat Sep 26 on four lined games). The
         * exemption stays; an empty shelf is what it says instead.
         */
        if ($exempt->count() === count(ContestMode::offered())) {
            return $this->row(
                'rooms',
                'Open public rooms',
                self::WARN,
                'No mode can be seated for '.$this->shortfall($week, $saturday),
                'cfb:games --tier=current --year=current',
            );
        }

        if ($missing->isNotEmpty()) {
            return $this->row(
                'rooms',
                'Open public rooms',
                self::FAIL,
                'No open room with a published slate for: '.$missing->implode(', ').'.'.$exemptNote,
                'pickem:open-lobbies',
            );
        }

        return $this->row(
            'rooms',
            'Open public rooms',
            self::OK,
            $stocked->count().' of '.(count(ContestMode::offered()) - $exempt->count()).' possible modes stocked.'.$exemptNote,
        );
    }

    /**
     * The specialty shelf — NEVER a blocker: the three standard rooms are
     * the red line, and a Saturday that cannot seat Ranked Action is a
     * fact about the Saturday, not a launch problem. WARN when a feasible
     * flavor is unstocked, and always name what feasibility skipped so an
     * empty shelf reads as designed, not broken.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function flavorsCheck(?Week $week): array
    {
        $saturday = $week === null ? null : Cadence::activeSaturday($week);

        if ($week === null || $saturday === null) {
            return $this->row('flavors', 'Specialty rooms', self::WARN, 'No week to stock the shelf for.');
        }

        if (Cadence::played($week, $saturday)) {
            return $this->row('flavors', 'Specialty rooms', self::OK, $this->closed($saturday));
        }

        // This Saturday's shelf, not the whole catalog: a flavor resting for
        // lack of take-up is not missing, and must not WARN (CFB-100).
        $shelf = LobbyCatalog::shelf($saturday);
        $specialties = collect($shelf)->filter(fn (array $entry) => $entry['flavor'] !== null);
        $resting = count(LobbyCatalog::entries()) - count($shelf);

        $stocked = Group::query()
            ->where('kind', Group::KIND_LOBBY)
            ->where('week_id', $week->id)
            ->whereNotNull('flavor')
            ->whereNull('filled_at')
            ->whereHas('contests.slates', fn ($s) => $s
                ->where('saturday', $saturday->format('Y-m-d'))
                ->whereIn('status', [Slate::PUBLISHED, Slate::PRELIM]))
            ->pluck('flavor');

        $possible = $specialties->filter(fn (array $entry) => $stocked->contains($entry['flavor']->value)
            || LobbyCatalog::resolve($entry['mode'], $entry['flavor'], $week, $saturday) !== null);

        $skipped = $specialties->reject(fn (array $entry) => $possible->contains($entry))
            ->map(fn (array $entry) => $entry['flavor']->label());

        $missing = $possible->reject(fn (array $entry) => $stocked->contains($entry['flavor']->value));

        // An empty shelf the Saturday could not fill: the same story the
        // rooms row tells, and WARN at most, because this row never blocks.
        // The skipped list is dropped here — naming all ten says nothing
        // the one sentence does not.
        if ($possible->isEmpty()) {
            return $this->row(
                'flavors',
                'Specialty rooms',
                self::WARN,
                'No specialty room can be seated for '.$this->shortfall($week, $saturday),
                'cfb:games --tier=current --year=current',
            );
        }

        // Both halves of the fraction read off the shelf. A room opened before
        // its flavor went to rest is not one of this Saturday's possible
        // rooms, so it is named on its own instead (CFB-104) — it is the one
        // sign that the take-up gate has not reached this Saturday yet.
        $offered = $specialties->map(fn (array $entry) => $entry['flavor']->value);

        $openWhileResting = collect(LobbyFlavor::cases())
            ->filter(fn (LobbyFlavor $flavor) => $stocked->contains($flavor->value) && ! $offered->contains($flavor->value))
            ->map(fn (LobbyFlavor $flavor) => $flavor->label());

        $detail = $stocked->unique()->intersect($offered)->count().' of '.$possible->count().' possible specialty rooms stocked.'
            .($skipped->isEmpty() ? '' : ' Skipped: '.$skipped->implode(', ').' (not enough games).')
            .($resting === 0 ? '' : ' '.$resting.' resting (no take-up in '.LobbyCatalog::DEMAND_SATURDAYS.' Saturdays).')
            .($openWhileResting->isEmpty() ? '' : ' Resting but still open: '.$openWhileResting->implode(', ').'.');

        return $missing->isEmpty()
            ? $this->row('flavors', 'Specialty rooms', self::OK, $detail)
            : $this->row('flavors', 'Specialty rooms', self::WARN, $detail, 'pickem:open-lobbies');
    }

    /**
     * A game with no posted line can never publish (the half-point law), so
     * the real question is not "are there games" but "are there enough LINED
     * ones on the card being sold".
     *
     * ONE CARD, ONE SATURDAY — the week is not the card. A split opening
     * week satisfies the week-id check twice over, so counting the WEEK
     * answers with 9/5's board while 8/29 is the Saturday in front of
     * people: the trap `slateDeadline` already fell into, here on the row
     * that gates the flip. `activeSaturday()` is the one question the
     * lobby, the stocking sweep and the builder all ask.
     *
     * Severity defers to {@see LobbyCatalog}, which owns feasibility. An
     * opening card that cannot seat the fifteen-game modes is a fact about
     * the Saturday, not a launch failure — the rooms row EXEMPTS those
     * shelves rather than failing them, and a red line here for the whole
     * opening week would teach the reader to ignore red on the one week it
     * matters. FAIL is reserved for a Saturday that can seat nothing at all.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function linedGamesCheck(?Week $week): array
    {
        if ($week === null) {
            return $this->row('lines', 'Lined games', self::FAIL, 'No week to count games in.', 'cfb:games --tier=current --year=current');
        }

        $saturday = Cadence::activeSaturday($week);

        if ($saturday === null) {
            return $this->row('lines', 'Lined games', self::FAIL, 'No Saturday to count games on.', 'cfb:games --tier=current --year=current');
        }

        $lined = $this->linedOn($week, $saturday);

        $on = 'Sat '.$saturday->format('M j');

        if ($lined >= self::LINED_GAMES_NEEDED) {
            return $this->row('lines', 'Lined games', self::OK, "{$lined} lined on {$on}.");
        }

        // Can this Saturday seat any standard room at all? The catalog owns
        // that rule; asking it here is what keeps the two rows agreeing.
        $seatable = collect(ContestMode::offered())
            ->contains(fn (ContestMode $mode) => LobbyCatalog::resolve($mode, null, $week, $saturday) !== null);

        if ($seatable) {
            return $this->row(
                'lines',
                'Lined games',
                self::WARN,
                "{$lined} lined on {$on} — a room can be seated, but the "
                    .self::LINED_GAMES_NEEDED.'-game modes are exempt on this card.',
            );
        }

        return $this->row(
            'lines',
            'Lined games',
            self::FAIL,
            "{$lined} lined on {$on}; not enough for any room to publish.",
            'cfb:games --tier=current --year=current',
        );
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function settingsCheck(): array
    {
        if (! Schema::hasTable('pickem_settings')) {
            return $this->row('settings', 'League clock', self::FAIL, 'pickem_settings is missing.', 'migrate');
        }

        /*
         * The practice window rides this row rather than earning its own:
         * it is a clock setting, and an unset one is a legitimate state.
         * It is said OUT LOUD either way, because a launch that meant to
         * rehearse and forgot to set it looks identical to one that did —
         * and WHO it covers is said with it, because a window scoped to
         * the private groups and one covering the rooms as well are two
         * different Saturdays wearing the same date.
         */
        $practice = Cadence::countsFromLabel();

        return $this->row(
            'settings',
            'League clock',
            self::OK,
            'Deadline '.Cadence::deadlineLabel().', official '.Cadence::officialLabel().'.'
                .($practice === null
                    ? ' No practice window: every slate counts.'
                    : ' Counting starts '.$practice.'; earlier Saturdays publish as practice for '
                        .(Cadence::practiceIncludesRooms()
                            ? 'private groups and public rooms alike.'
                            : 'private groups, while public rooms count.')),
        );
    }

    /**
     * The three sweeps that keep a live league honest between deploys. A flag
     * flipped without them looks fine for a day and then quietly stops
     * publishing slates on the Tuesday nobody was watching.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function scheduleCheck(): array
    {
        /*
         * pickem:remind joined this list 2026-08-22. It is not optional
         * scenery: unscheduled, nobody is ever told their picks are due,
         * and the failure is invisible — every other check stays green
         * while the weekly loop silently does not happen.
         */
        $wanted = ['pickem:publish-slates', 'pickem:settle', 'pickem:open-lobbies', 'pickem:remind'];

        /*
         * Through SyncSchedule, never by resolving the Schedule out of the
         * container here: the raw Schedule is empty in an HTTP request, and
         * this check runs on every admin page load. See SyncSchedule::events()
         * — and ScheduleReadersTest, which is what keeps it the only reader.
         */
        $scheduled = collect(app(SyncSchedule::class)->events())
            ->map(fn ($event) => $event->command ?? '')
            ->implode(' ');

        $missing = collect($wanted)->reject(fn (string $command) => str_contains($scheduled, $command));

        if ($missing->isNotEmpty()) {
            return $this->row(
                'schedule',
                'Scheduled sweeps',
                self::FAIL,
                'Not scheduled: '.$missing->implode(', ').'.',
                'schedule:list',
            );
        }

        return $this->row('schedule', 'Scheduled sweeps', self::OK, count($wanted).' registered.');
    }

    /**
     * Reported, never changed. WARN rather than FAIL when the flag is still
     * admin-only, because that is the correct state right up until the moment
     * somebody decides otherwise — and this command is not that somebody.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function flagCheck(): array
    {
        /*
         * Read from CONFIG, never resolved through Pennant. Resolving would
         * persist a `features` row as a side effect of a read-only report,
         * and resolving against a throwaway store does not work at all —
         * definitions are registered per store, so the closure this cares
         * about simply is not there. The config IS the switch; asking it is
         * both honest and free.
         *
         * WARN rather than FAIL while it is closed, because closed is the
         * correct state right up until somebody decides otherwise, and this
         * command is not that somebody.
         */
        return config('cfb.pickem_open') === true
            ? $this->row('flag', 'The pickem flag', self::OK, 'OPEN — every signed-in user is inside it.')
            : $this->row('flag', 'The pickem flag', self::WARN, 'Admin-only. Set PICKEM_OPEN=true when these checks are green.');
    }

    /**
     * The landmine under the whole flip.
     *
     * Pennant's database driver PERSISTS every resolved value, so the closure
     * runs once per user and the answer is then read from a row. Flipping
     * `PICKEM_OPEN` therefore reaches nobody who has already loaded a page —
     * they keep the false that was stored for them, forever, and the launch
     * silently does nothing for exactly the people who were already here.
     *
     * `pennant:purge pickem` drops those rows so the closure runs again. This
     * row exists to say so BEFORE the flip rather than during the confused
     * hour after it.
     *
     * WHAT IT MEASURES IS DISAGREEMENT, NOT PRESENCE. It used to warn on any
     * row at all, which was right for about an hour: after the flip the rows
     * are SUPPOSED to exist and are supposed to be true, so the row warned
     * permanently at a moment when nothing was wrong — and the one state it
     * was built to catch, a stored `false` sitting under an OPEN flag, read
     * exactly the same as the all-clear. A check that cannot tell the
     * landmine from the healthy case is not a check.
     *
     * So every stored value is decoded and compared against the config the
     * flag itself is read from, and only a contradiction warns.
     *
     * A VALUE THAT CANNOT BE DECODED IS NO DATA, never a false. It is counted
     * and named separately rather than being read as agreement, because
     * "we could not tell" and "it agrees" are the two answers this row exists
     * to keep apart.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function storedValuesCheck(): array
    {
        $table = config('pennant.stores.database.table', 'features');

        if (! Schema::hasTable($table)) {
            return $this->row('stored', 'Stored flag values', self::OK, 'Nothing persisted.');
        }

        $values = DB::table($table)->where('name', 'pickem')->pluck('value');

        if ($values->isEmpty()) {
            return $this->row('stored', 'Stored flag values', self::OK, 'None — a flip takes effect immediately.');
        }

        $open = config('cfb.pickem_open') === true;
        $total = $values->count();
        $against = 0;
        $unreadable = 0;

        foreach ($values as $value) {
            /*
             * Pennant's database driver stores `json_encode($value)`, so a
             * boolean is the literal string `true` or `false`. Decoded with
             * JSON_THROW_ON_ERROR deliberately: a bare `json_decode` answers
             * `false` for BOTH a stored false and a value it could not read,
             * which is exactly the substitution this check exists to refuse.
             */
            try {
                $decoded = json_decode((string) $value, flags: JSON_OBJECT_AS_ARRAY | JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $unreadable++;

                continue;
            }

            // The flag answers true or false and nothing else, so anything
            // else stored under it is a value this row cannot judge either.
            if (! is_bool($decoded)) {
                $unreadable++;

                continue;
            }

            if ($decoded !== $open) {
                $against++;
            }
        }

        $state = $open ? 'OPEN' : 'closed';

        if ($against > 0) {
            return $this->row(
                'stored',
                'Stored flag values',
                self::WARN,
                "{$against} of {$total} disagree with the flag ({$state}); they keep their old answer until purged."
                    .($unreadable > 0 ? " {$unreadable} could not be read." : ''),
                'pennant:purge pickem',
            );
        }

        if ($unreadable > 0) {
            return $this->row(
                'stored',
                'Stored flag values',
                self::WARN,
                "{$unreadable} of {$total} could not be read, so this cannot say whether they agree with the flag ({$state}).",
                'pennant:purge pickem',
            );
        }

        return $this->row(
            'stored',
            'Stored flag values',
            self::OK,
            "{$total} persisted, all agreeing with the flag ({$state}).",
        );
    }

    /**
     * Lined games on the card being sold: the one number all three shelf
     * rows are about, counted once so they cannot disagree on it.
     *
     * Both halves are PHP checks. The ET time-of-day boundary shifts under
     * DST and cannot be asked in SQL, and the DATE is read off `kickoff_at`
     * converted to ET — never off `kickoff_day`, which is a weekday name, and
     * never off the UTC date, which drops a 20:00 ET kickoff into Sunday.
     */
    private function linedOn(Week $week, CarbonInterface $saturday): int
    {
        $card = $saturday->toDateString();

        return Game::query()
            ->where('week_id', $week->id)
            ->whereHas('odds')
            ->get()
            ->filter(fn (Game $game) => $game->inSlateWindow())
            ->filter(fn (Game $game) => $game->kickoff_at->timezone(config('cfb.timezone'))->toDateString() === $card)
            ->count();
    }

    /**
     * The private groups that have no slate on this Saturday and cannot
     * have one.
     *
     * A group never downsizes, so a thin card takes its build door away and
     * the deadline sweep publishes nothing for it — correctly. What must not
     * happen is that state being visible only to the members staring at an
     * empty clubhouse: Dec 5 cost the one group that plays 11 of its 13
     * players with nothing but a log line to show for it (CFB-170). This row
     * names each stranded group and both numbers, and reaches the telemetry
     * snapshot with the rest of the preflight.
     *
     * The count is drawn ONCE for every group — private groups carry no
     * themed filter, so one candidate pass answers them all (fromCount()).
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function groupsCheck(int $year, ?Week $week): array
    {
        $saturday = $week === null ? null : Cadence::activeSaturday($week);

        if ($week === null || $saturday === null) {
            return $this->row('groups', 'Group slates', self::WARN, 'No Saturday to check the groups against.');
        }

        if (Cadence::played($week, $saturday)) {
            return $this->row('groups', 'Group slates', self::OK, $this->closed($saturday));
        }

        $on = 'Sat '.$saturday->format('M j');

        $waiting = Contest::query()
            ->where('season_year', $year)
            // The groups the deadline sweep publishes for — never a room,
            // never the bowl house group (PublishSlatesCommand's own filter).
            ->whereHas('group', fn ($g) => $g->whereNotIn('kind', [Group::KIND_LOBBY, Group::KIND_BOWL]))
            ->whereDoesntHave('slates', fn ($s) => $s
                ->where('saturday', $saturday->toDateString())
                ->whereNot('status', Slate::DRAFT))
            ->with('group:id,name')
            ->get();

        if ($waiting->isEmpty()) {
            return $this->row('groups', 'Group slates', self::OK, "Every group has a slate for {$on}.");
        }

        $counts = app(SuggestSlate::class)->counts($waiting->first(), $week, $saturday);

        $stranded = $waiting
            ->map(fn (Contest $contest) => [
                'name' => $contest->group?->name ?? "Contest {$contest->id}",
                'window' => SlateFeasibility::fromCount($counts['viable'], $contest, $saturday, $counts['scheduled']),
            ])
            ->reject(fn (array $row) => $row['window']['ok'])
            ->values();

        if ($stranded->isEmpty()) {
            $building = $waiting->count();

            return $this->row('groups', 'Group slates', self::OK,
                "{$building} ".Str::plural('group', $building)." still building {$on}; every one can.");
        }

        $detail = $stranded
            ->map(fn (array $row) => "{$row['name']} cannot field {$on} — {$row['window']['viable']} of {$row['window']['needed']} games"
                .($row['window']['awaitingLines'] ? ', waiting on lines' : ''))
            ->implode('; ').'.';

        // Missing lines are a wait the current tier can end; a short card
        // is a fact about the Saturday with nothing to run.
        $remedy = $stranded->contains(fn (array $row) => $row['window']['awaitingLines'])
            ? 'cfb:games --tier=current --year=current'
            : null;

        return $this->row('groups', 'Group slates', self::WARN, $detail, $remedy);
    }

    /**
     * A weekly-cadence row while the postseason is in view: passing, because
     * nothing is meant to be stocked or published, and saying why so the
     * green is not mistaken for a measurement.
     *
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function dark(string $key, string $label): array
    {
        return $this->row($key, $label, self::OK, 'Dark for the postseason; the weekly cadence returns next season.');
    }

    /**
     * "Sat Nov 14 is played; the shelf turns over Tue Nov 17." The turnover
     * is read off Cadence (the first day its current Saturday moves past this
     * card), never a weekday written here. Once the clock has already moved
     * on, there is no turnover left to name.
     */
    private function closed(CarbonInterface $saturday): string
    {
        $on = 'Sat '.$saturday->format('M j').' is played';
        $today = CarbonImmutable::now(config('cfb.timezone'))->startOfDay();

        if (Cadence::currentSaturday($today)->greaterThan($saturday)) {
            return "{$on}.";
        }

        $turnover = collect(range(1, 7))
            ->map(fn (int $days) => $today->addDays($days))
            ->first(fn (CarbonImmutable $day) => Cadence::currentSaturday($day)->greaterThan($saturday));

        return $turnover === null
            ? "{$on}."
            : "{$on}; the shelf turns over {$turnover->format('D M j')}.";
    }

    /**
     * "Sat Sep 26 — only 4 lined games." when the lines are why nothing can
     * be seated, which is what makes the rooms, flavors and lines rows read
     * as one story. A card with enough lines that still seats nothing is not
     * given a reason it does not have.
     */
    private function shortfall(Week $week, CarbonInterface $saturday): string
    {
        $on = 'Sat '.$saturday->format('M j');
        $lined = $this->linedOn($week, $saturday);

        return $lined < self::LINED_GAMES_NEEDED
            ? "{$on} — only {$lined} lined ".Str::plural('game', $lined).'.'
            : "{$on}.";
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, remedy: string|null}
     */
    private function row(string $key, string $label, string $status, string $detail, ?string $remedy = null): array
    {
        return compact('key', 'label', 'status', 'detail', 'remedy');
    }
}
