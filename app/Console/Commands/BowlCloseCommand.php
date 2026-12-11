<?php

namespace App\Console\Commands;

use App\Actions\CloseBowlLine;
use App\Console\Concerns\TracksFeedRun;
use App\Enums\ContestMode;
use App\Models\SlateGame;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

/**
 * Close the line on every bowl game that has gone final (bowl-pickem.md,
 * "The line moves until kickoff").
 *
 * A bowl line moves with the book until kickoff and the Undercard's upset
 * bonus is paid against its CLOSE, which only ESPN's per-game odds resource
 * can give us. This sweep finds the bowl slate games whose game is final and
 * whose line is not closed yet, and hands each to CloseBowlLine.
 *
 * The first query is the guard: with nothing to close the run spends no ESPN
 * request, the same shape as the live tier and the summary sweep. Otherwise
 * it is one request per game (two on a `$ref` stub), once — a closed row is
 * never asked about again. A game ESPN has no close for is asked again on
 * the next pass until CloseBowlLine gives up on the clock and lets the last
 * line seen stand, so the worst case is bounded by that clock, not open.
 *
 * Inline, not fanned out: a bowl day finishes a handful of games, hours
 * apart. Each game is ISOLATED all the same — one that throws costs itself,
 * the rest still close, and then the run fails naming it, so a game that
 * will not close shows up in Sync Health instead of hiding behind a pass
 * marked complete.
 */
class BowlCloseCommand extends Command
{
    use TracksFeedRun;

    protected $signature = 'pickem:bowl-close';

    protected $description = 'Close the line on finished Bowl Pick\'em games from ESPN\'s closing line';

    public function handle(CloseBowlLine $close): int
    {
        $outcomes = [];

        $this->trackRun('bowl-close', null, function () use ($close, &$outcomes): int {
            $slateGames = SlateGame::query()
                ->whereNull('line_closed_at')
                ->whereHas('slate.contest', fn ($contest) => $contest->where('mode', ContestMode::Bowl))
                ->whereHas('game', fn ($game) => $game->where('completed', true))
                ->with('game.odds')
                ->get();

            $failures = [];

            foreach ($slateGames as $slateGame) {
                try {
                    $outcome = $close->handle($slateGame);
                    $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
                } catch (Throwable $e) {
                    report($e);
                    $failures[] = "game {$slateGame->game_id}: {$e->getMessage()}";
                }
            }

            if ($failures !== []) {
                throw new RuntimeException(sprintf(
                    '%d of %d bowl lines failed to close. %s',
                    count($failures),
                    $slateGames->count(),
                    implode('; ', $failures),
                ));
            }

            return array_sum($outcomes) - ($outcomes[CloseBowlLine::WAITING] ?? 0) - ($outcomes[CloseBowlLine::SKIPPED] ?? 0);
        });

        $this->info(sprintf(
            'Bowl lines: %d closed from ESPN, %d on the last line seen, %d with no line, %d still waiting on ESPN.',
            $outcomes[CloseBowlLine::CLOSED] ?? 0,
            $outcomes[CloseBowlLine::LAST_SEEN] ?? 0,
            $outcomes[CloseBowlLine::NO_LINE] ?? 0,
            $outcomes[CloseBowlLine::WAITING] ?? 0,
        ));

        return self::SUCCESS;
    }
}
