<?php

namespace App\Console\Commands;

use App\Actions\BuildBowlSlate;
use App\Console\Concerns\TracksFeedRun;
use App\Exceptions\BowlSlateRefused;
use App\Models\SlateGame;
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
 *            matchups added, every line on a game still to kick moved to
 *            where the book has it now — and creates nothing.
 *
 * Re-runnable after every sync. It adds and never removes, and it never
 * changes the tier of a game that has picks. It stops — non-zero, recorded
 * on the ledger — rather than guess: no final CFP release, a playoff note
 * with no round it knows, or a first day it cannot read.
 *
 * Every run that plans, dry or real, prints the slate's first day
 * (config cfb.bowl_first_day) and how many games it left off, or that none
 * is set and every game is offered.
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
                    ."Added {$result['added']} game(s), wrote {$result['lines']} line(s), re-tiered {$result['retiered']}."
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

        $this->line($this->firstDayLine($plan));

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
                    $tier === null ? '—' : BowlMode::TIER_POINTS[$tier].$this->upsetLabel($row),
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

        foreach ($rows->where('before_first_day', true)->where('action', '!==', BuildBowlSlate::SKIP) as $row) {
            $this->warn("Still on: {$this->gameLabel($row['game'])} {$row['reason']}.");
        }

        foreach ($rows->where('placeholder', true) as $row) {
            $this->warn("Placeholder kickoff? {$this->gameLabel($row['game'])} reads exactly midnight ET; picks lock on that clock.");
        }
    }

    /**
     * The slate's first day, stated on every run that plans: the day and how
     * many games it left off, or that none is set. A game ahead of the day
     * that was already on the slate is counted apart — it stays.
     */
    private function firstDayLine(array $plan): string
    {
        if ($plan['first_day'] === null) {
            return 'No first day set, every game is offered.';
        }

        $early = collect($plan['rows'])->where('before_first_day', true);
        $off = $early->where('action', BuildBowlSlate::SKIP)->count();
        $kept = $early->count() - $off;

        return sprintf(
            'First day: %s. %d game(s) left off by it%s.',
            $plan['first_day']->format('D M j'),
            $off,
            $kept === 0 ? '' : ", {$kept} ahead of it kept (already on the slate)",
        );
    }

    private function gameLabel($game): string
    {
        $away = $this->teamName($game->awayTeam);
        $home = $this->teamName($game->homeTeam);

        return trim(($game->note ?? $game->name)." ({$away} at {$home})");
    }

    private function lineLabel(array $row): string
    {
        $game = $row['game'];

        return match ($row['line']) {
            BuildBowlSlate::LINE_SET => 'set '.$this->lineText($game, $row['write']),
            BuildBowlSlate::LINE_MOVE => 'move to '.$this->lineText($game, $row['write']).' (was '.$this->lineText($game, $row['stored_line']).')',
            BuildBowlSlate::LINE_HOLDS => $this->lineText($game, $row['stored_line']),
            BuildBowlSlate::LINE_CLOSED => 'closed '.($row['stored_line'] === null ? 'with no line' : $this->lineText($game, $row['stored_line'])),
            default => 'none',
        };
    }

    /**
     * The bonus a big upset adds on the line this run leaves on the game, as
     * the card will show it. Empty when an upset pays nothing extra.
     *
     * @param  array<string, mixed>  $row
     */
    private function upsetLabel(array $row): string
    {
        $line = $row['write'] ?? $row['stored_line'] ?? [];

        $bonus = app(BowlMode::class)->bonusOn((new SlateGame)->forceFill([
            'tier' => $row['tier'],
            'favorite_team_id' => $line['favorite_team_id'] ?? null,
            'market_spread' => $line['market_spread'] ?? null,
        ]));

        return $bonus === null ? '' : " (+{$bonus} upset)";
    }

    /**
     * A line as the bowl card states it: the favorite and the BOOK's number,
     * never the half-pointed contest burden stored beside it (book −7 is
     * stored −6.5, and a straight-up pick carries no burden). No favorite is
     * a pick'em. A favorite with no book number is named without one; the
     * burden never stands in.
     *
     * @param  array{favorite_team_id: ?int, market_spread: ?float}  $line
     */
    private function lineText($game, array $line): string
    {
        if ($line['favorite_team_id'] === null) {
            return 'pick\'em';
        }

        $team = $line['favorite_team_id'] === $game->home_team_id ? $game->homeTeam : $game->awayTeam;
        $name = $team === null ? "team {$line['favorite_team_id']}" : $this->teamName($team);

        return $line['market_spread'] === null ? "{$name}, no book number" : $name.' −'.abs($line['market_spread']);
    }

    private function teamName($team): string
    {
        return $team?->short_display_name ?: ($team?->display_name ?: 'TBD');
    }
}
