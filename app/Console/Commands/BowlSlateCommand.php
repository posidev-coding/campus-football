<?php

namespace App\Console\Commands;

use App\Actions\BuildBowlSlate;
use App\Console\Concerns\TracksFeedRun;
use App\Exceptions\BowlSlateRefused;
use App\Services\Contests\BowlMode;
use Illuminate\Console\Command;

/**
 * Bowl Pick'em's house slate, built and topped up (docs/plans/bowl-pickem.md,
 * slice 4). Zero ESPN requests: it reads what the postseason sync and the
 * rankings sync already wrote.
 *
 *   --dry    print every postseason game — its tier, what it pays, its line,
 *            any placeholder kickoff — and write nothing. Read it before
 *            --force.
 *   --force  allowed to CREATE the house group, its contest and its slate.
 *            A person runs this once.
 *   (none)   the scheduled run: tops up a slate that already exists — new
 *            matchups added, lines frozen before kickoff — and creates
 *            nothing.
 *
 * Re-runnable after every sync. It adds and never removes, and it never
 * changes the tier of a game that has picks. It stops — non-zero, recorded
 * on the ledger — rather than guess: no final CFP release, or a playoff note
 * with no round it knows.
 */
class BowlSlateCommand extends Command
{
    use TracksFeedRun;

    protected $signature = 'pickem:bowl-slate
                            {--dry : Print what would be built and write nothing}
                            {--force : Create the house group, contest and slate if they are missing}';

    protected $description = 'Build or top up the Bowl Pick\'em house slate from the postseason games';

    public function handle(BuildBowlSlate $builder): int
    {
        if ($this->option('dry')) {
            try {
                $this->report($builder->plan(), dry: true);
            } catch (BowlSlateRefused $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        try {
            $this->trackRun('bowl-slate', null, function () use ($builder): int {
                // The scheduled run's normal answer before launch day, given
                // before anything is read that could refuse.
                if (! $this->option('force') && ! $builder->slateExists()) {
                    $this->info('No bowl slate yet; nothing to top up. A person creates it with --force.');

                    return 0;
                }

                $plan = $builder->plan();

                $this->report($plan, dry: false);
                $result = $builder->apply($plan, create: (bool) $this->option('force'));

                $this->info(($result['created'] ? 'Created the house group, contest and slate. ' : '')
                    ."Added {$result['added']} game(s), froze {$result['lines']} line(s), re-tiered {$result['retiered']}."
                    .($result['published'] === [] ? ' Published.' : ''));

                return $result['added'] + $result['lines'] + $result['retiered'];
            });
        } catch (BowlSlateRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function report(array $plan, bool $dry): void
    {
        $zone = config('cfb.timezone');
        $slate = $plan['slate'];

        $this->line(sprintf(
            '%s %d bowl slate — %s. Main Card from the final CFP release (%s).',
            $dry ? 'DRY RUN:' : 'Building the',
            $plan['year'],
            $slate === null ? 'not created yet' : "slate {$slate->id}, {$slate->status}",
            $plan['cfp_release'],
        ));

        $headings = [1 => 'Playoff — Title', 2 => 'Playoff — Semi', 3 => 'Playoff — Quarter', 4 => 'Playoff — First Rd', 5 => 'Main Card', 6 => 'Undercard'];

        $this->table(
            ['Kickoff (ET)', 'Game', 'Tier', 'Pays', 'Line', 'Action'],
            collect($plan['rows'])->map(function (array $row) use ($zone, $headings) {
                $game = $row['game'];
                $tier = $row['tier'];

                return [
                    $game->kickoff_at?->timezone($zone)->format('D M j g:ia').($row['placeholder'] ? ' ⚠ placeholder?' : ''),
                    $this->gameLabel($game),
                    $tier === null ? '—' : "{$tier} {$headings[$tier]}",
                    $tier === null ? '—' : BowlMode::TIER_POINTS[$tier].($tier === BowlMode::UNDERCARD_TIER ? ' (+'.BowlMode::UPSET_BONUS.' upset)' : ''),
                    $this->lineLabel($row),
                    $row['action'].($row['reason'] !== null ? ": {$row['reason']}" : ''),
                ];
            })->all(),
        );

        $rows = collect($plan['rows']);
        $onSlate = $rows->whereIn('action', [BuildBowlSlate::ADD, BuildBowlSlate::KEEP, BuildBowlSlate::RETIER]);
        $points = $onSlate->sum(fn (array $row) => BowlMode::TIER_POINTS[$row['tier']]);

        $this->line(sprintf(
            '%d postseason game(s): %d on the slate after this run (%d to add), %d left off. %d points before upset bonuses.',
            $rows->count(),
            $onSlate->count(),
            $rows->where('action', BuildBowlSlate::ADD)->count(),
            $rows->where('action', BuildBowlSlate::SKIP)->count(),
            $points,
        ));

        foreach ($rows->where('action', BuildBowlSlate::SKIP) as $row) {
            $this->warn("Left off: {$this->gameLabel($row['game'])} {$row['reason']}.");
        }

        foreach ($rows->where('placeholder', true) as $row) {
            $this->warn("Placeholder kickoff? {$this->gameLabel($row['game'])} reads exactly midnight ET; picks lock on that clock.");
        }
    }

    private function gameLabel($game): string
    {
        $away = $this->teamName($game->awayTeam);
        $home = $this->teamName($game->homeTeam);

        return trim(($game->note ?? $game->name)." ({$away} at {$home})");
    }

    private function lineLabel(array $row): string
    {
        $line = $row['freeze'] ?? null;

        return match ($row['line']) {
            'freeze' => 'freeze '.$this->favoriteLabel($row['game'], $line['favorite_team_id'], $line['market_spread']),
            'frozen' => 'frozen '.$this->favoriteLabel($row['game'], $row['stored_line']['favorite_team_id'], $row['stored_line']['market_spread']),
            default => 'none',
        };
    }

    /**
     * The favorite and the BOOK's number — what the bowl card states — never
     * the half-pointed contest burden frozen beside it (book −7 is stored
     * −6.5, and a straight-up pick carries no burden). A frozen favorite
     * with no book number is named without one; the burden never stands in.
     */
    private function favoriteLabel($game, int $favoriteId, ?float $bookSpread): string
    {
        $team = $favoriteId === $game->home_team_id ? $game->homeTeam : $game->awayTeam;
        $name = $team === null ? "team {$favoriteId}" : $this->teamName($team);

        return $bookSpread === null ? "{$name}, no book number" : $name.' −'.abs($bookSpread);
    }

    private function teamName($team): string
    {
        return $team?->short_display_name ?: ($team?->display_name ?: 'TBD');
    }
}
