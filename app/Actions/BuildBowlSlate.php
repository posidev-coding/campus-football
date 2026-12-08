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
use App\Services\Contests\BowlMode;
use App\Services\Contests\ContestLine;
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
 * it ADDS games and freezes lines, it never removes a game, and it never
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
 * A line is frozen only BEFORE kickoff, the first time a slate game has a
 * usable current line, and never rewritten — it is information on the card
 * and the Undercard's upset test, so it must not move after somebody picks.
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
     *     rows: list<array{game: Game, action: string, tier: ?int, stored_tier: ?int, stored_line: ?array, reason: ?string, line: string, freeze: ?array, placeholder: bool}>,
     * }
     *
     * @throws BowlSlateRefused
     */
    public function plan(): array
    {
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

        $rows = $games->map(fn (Game $game) => $this->row($game, $week, $ranked, $onSlate->get($game->id)))->all();

        return [
            'year' => $year,
            'week' => $week,
            'contest' => $contest,
            'slate' => $slate,
            'cfp_release' => $release,
            'rows' => $rows,
        ];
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
                        ...($row['freeze'] ?? []),
                    ]);

                    $added++;
                    $lines += $row['freeze'] === null ? 0 : 1;

                    continue;
                }

                if ($row['action'] === self::RETIER || ($row['action'] === self::KEEP && $row['freeze'] !== null)) {
                    $slateGame = $slate->games()->where('game_id', $game->id)->sole();

                    if ($row['action'] === self::RETIER) {
                        $slateGame->tier = $row['tier'];
                        $retiered++;
                    }

                    if ($row['freeze'] !== null) {
                        $slateGame->fill($row['freeze']);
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
     * @return array{game: Game, action: string, tier: ?int, stored_tier: ?int, stored_line: ?array, reason: ?string, line: string, freeze: ?array, placeholder: bool}
     */
    private function row(Game $game, Week $week, array $ranked, ?SlateGame $existing): array
    {
        [$tier, $reason] = $this->tierFor($game, $ranked);

        $row = [
            'game' => $game,
            'action' => self::SKIP,
            'tier' => $tier,
            'stored_tier' => $existing?->tier,
            'stored_line' => $existing?->favorite_team_id === null ? null : [
                'favorite_team_id' => $existing->favorite_team_id,
                'spread' => (float) $existing->spread,
            ],
            'reason' => $reason,
            'line' => 'none',
            'freeze' => null,
            'placeholder' => self::isPlaceholderKickoff($game),
        ];

        if ($existing !== null) {
            $row['action'] = self::KEEP;
            $row['line'] = $existing->favorite_team_id === null ? 'none' : 'frozen';
            $row['freeze'] = $this->lineToFreeze($game, $existing);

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

            $row['line'] = $row['freeze'] !== null ? 'freeze' : $row['line'];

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
        $row['freeze'] = $this->lineToFreeze($game, null);
        $row['line'] = $row['freeze'] === null ? 'none' : 'freeze';

        return $row;
    }

    /**
     * The line to write, or null: only before kickoff, only where none is
     * frozen yet, only from a usable current line. The book's number is
     * seeded the way every slate game is (ContestLine::seedValues), then
     * never touched again.
     *
     * @return array{spread: float, market_spread: float, favorite_team_id: int, odds_provider: ?string, odds_captured_at: mixed}|null
     */
    private function lineToFreeze(Game $game, ?SlateGame $existing): ?array
    {
        if ($game->hasKickedOff() || ($existing !== null && $existing->favorite_team_id !== null)) {
            return null;
        }

        if ($game->home_team_id === null || $game->away_team_id === null) {
            return null;
        }

        return ContestLine::seedValues($game);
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

    /** The season's bowl contest — the one contest playing the Bowl mode. */
    private function houseContest(int $year): ?Contest
    {
        $contests = Contest::query()
            ->where('season_year', $year)
            ->where('mode', ContestMode::Bowl)
            ->whereHas('group', fn ($q) => $q->where('kind', Group::KIND_BOWL))
            ->get();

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
