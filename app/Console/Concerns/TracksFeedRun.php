<?php

namespace App\Console\Concerns;

use App\Models\FeedRun;
use App\Services\Espn\EspnClient;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Wraps a sync command's work in a feed_runs row, so "did it run, what did it
 * write, what did it spend" survives the process instead of scrolling off a
 * console nobody was watching.
 *
 * The exception is RETHROWN after being recorded: the scheduler's exit code
 * and the Cloud dashboard's failure signal both still mean what they meant.
 * Recording is bookkeeping, never a rescue.
 *
 * The same principle runs the other way: bookkeeping is never a gate. A ledger
 * row that cannot be written is logged and the work runs unrecorded, because
 * a sweep that died on its own insert left no row, ran nothing, and looked
 * exactly like a dead worker (CFB-169).
 */
trait TracksFeedRun
{
    /**
     * @param  Closure(): (int|array{records: int, batch_id: ?string})  $work
     *                                                                         Returns the records written, or ['records' => …, 'batch_id' => …]
     *                                                                         for a fan-out command whose real work drains through a batch.
     */
    protected function trackRun(string $command, ?int $year, Closure $work): int
    {
        // The singleton client carries the counter, so the requests recorded
        // here are exactly the ones the console line already prints.
        $espn = app(EspnClient::class);
        $espn->resetCallCount();

        $run = $this->openFeedRun($command, $year);
        $started = microtime(true);

        try {
            $result = $work();
        } catch (Throwable $e) {
            $run?->fail(
                $e->getMessage(),
                $espn->callCount(),
                (int) ((microtime(true) - $started) * 1000),
            );

            throw $e;
        }

        $records = is_array($result) ? (int) $result['records'] : (int) $result;

        $run?->complete(
            $records,
            $espn->callCount(),
            (int) ((microtime(true) - $started) * 1000),
            is_array($result) ? ($result['batch_id'] ?? null) : null,
        );

        return $records;
    }

    /**
     * Open this pass's ledger row, or null when it cannot be written.
     *
     * Null means NO row: nothing is fabricated afterwards and no duration or
     * record count is filled in for a pass the ledger never saw. The log line
     * is the only trace this failure leaves, so it is an error, not a warning.
     */
    private function openFeedRun(string $command, ?int $year): ?FeedRun
    {
        try {
            return FeedRun::begin($command, $year);
        } catch (Throwable $e) {
            Log::error('Could not open the feed_runs row; running the work unrecorded.', [
                'command' => $command,
                'season_year' => $year,
                'exception' => $e,
            ]);

            return null;
        }
    }
}
