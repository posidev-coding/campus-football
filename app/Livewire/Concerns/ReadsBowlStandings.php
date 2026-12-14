<?php

namespace App\Livewire\Concerns;

use App\Models\Group;
use App\Models\SlateGame;
use App\Support\BowlBoard;
use App\Support\Placing;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * The bowl standings as a screen prints them: the rows, whether anything has
 * been decided, what can be said before it has, and the reader's own place.
 * The Standings tab's boards and Home's top three all stand on this, so no two
 * can name a person or a place differently. `partials/bowl-row` draws a row.
 *
 * WHO COUNTS is BowlBoard's answer; nothing here decides it. Used beside
 * PlaysBowl, whose slate it reads.
 */
trait ReadsBowlStandings
{
    /**
     * Everybody's: the Stocking Stuffer Bowl Challenge.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, picks: int, confirmed: bool, mine: bool}>
     */
    #[Computed]
    public function standings(): Collection
    {
        return $this->standingsFor(null);
    }

    /**
     * One board's rows, as BowlBoard lists them: it decides who is on, in
     * what order and who is marked unconfirmed, and holds the answer for 30
     * seconds. This only says which row is the reader's, and counts that
     * row's picks live: somebody straight from the pick list knows how many
     * they made.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, picks: int, confirmed: bool, mine: bool}>
     */
    protected function standingsFor(?Group $bowlGroup): Collection
    {
        if (! $this->available || $this->slate === null) {
            return collect();
        }

        $me = auth()->id();

        return collect(BowlBoard::listed($this->slate, $bowlGroup))->map(fn (array $row) => [
            ...$row,
            'name' => $row['id'] === $me ? 'You' : $row['name'],
            'picks' => $row['id'] === $me ? $this->myPicks->count() : $row['picks'],
            'mine' => $row['id'] === $me,
        ]);
    }

    /**
     * Rows as a page lists them. Until something is decided nobody is in any
     * order, so the reader goes where they are easiest to find.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    protected function inOrder(Collection $rows): Collection
    {
        return $this->started ? $rows : $rows->sortByDesc('mine')->values();
    }

    /** Has anything been decided yet? A final on the slate, or a graded pick on the table. */
    #[Computed]
    public function started(): bool
    {
        return $this->standings->contains(fn (array $row) => $row['played'] > 0)
            || ($this->slate?->games ?? collect())->contains(fn (SlateGame $slateGame) => (bool) $slateGame->game->completed);
    }

    /**
     * When the first game kicks off, in Eastern time, or that it has. A slate
     * with no kickoff at all states nothing rather than a made-up time.
     */
    #[Computed]
    public function kickoffFact(): ?string
    {
        $games = ($this->slate?->games ?? collect())->map(fn (SlateGame $slateGame) => $slateGame->game);
        $first = $games->pluck('kickoff_at')->filter()->sortBy(fn ($kickoff) => $kickoff->getTimestamp())->first();

        return match (true) {
            $games->contains(fn ($game) => $game->hasKickedOff()) => 'First game under way',
            $first !== null => 'First kickoff '.$first->timezone(config('cfb.timezone'))->format('D, M j \a\t g:ia').' ET',
            default => null,
        };
    }

    /**
     * What can be stated before the first final: how many are in, and when
     * the first game kicks off.
     *
     * @return list<string>
     */
    #[Computed]
    public function waitingFacts(): array
    {
        $in = $this->standings->count();

        return array_values(array_filter([
            $in.' '.Str::plural('player', $in).' in',
            $this->kickoffFact,
        ]));
    }

    /**
     * The reader's place on one board, the way the clubhouse says one
     * ("T-2nd of 9"). Nothing is worked out here; a shared rank is one
     * another row holds.
     *
     * Null when the reader is not listed, before anything is decided, and in
     * a field of one: "1st of 1" is a trophy for turning up.
     *
     * @param  Collection<int, array{rank: int, mine: bool}>  $rows
     */
    protected function placeOn(Collection $rows): ?string
    {
        $mine = $rows->firstWhere('mine', true);

        if ($mine === null || $rows->count() < 2 || ! $this->started) {
            return null;
        }

        return Placing::label([
            'place' => $mine['rank'],
            'field' => $rows->count(),
            'tied' => $rows->where('rank', $mine['rank'])->count() > 1,
        ]);
    }
}
