<?php

namespace App\Livewire\Concerns;

use App\Models\Group;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\BowlBoard;
use App\Support\Placing;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;

/**
 * The bowl standings as a screen prints them: the rows, whether anything has
 * been decided, what can be said before it has, and the reader's own line.
 * The Standings tab and Home's top three both stand on this, so the two can
 * never name a person or a place differently. `partials/bowl-row` draws a row.
 *
 * WHO COUNTS is BowlBoard's answer; nothing here decides it. Used beside
 * PlaysBowl, whose slate it reads.
 */
trait ReadsBowlStandings
{
    /** Whose standings: one Bowl Group's, or null for everybody. */
    #[Computed]
    public function standingsGroup(): ?Group
    {
        return null;
    }

    /**
     * The standings rows, straight from BowlBoard: it decides who is listed,
     * in what order and who is marked unconfirmed. This only shapes a row
     * for the page — "You", or a first name and last initial.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, confirmed: bool, mine: bool}>
     */
    #[Computed]
    public function standings(): Collection
    {
        if (! $this->available || $this->slate === null) {
            return collect();
        }

        $me = auth()->id();

        return BowlBoard::rows($this->slate, $this->standingsGroup)->map(fn (array $row) => [
            'id' => $row['user']->id,
            'name' => $row['user']->id === $me ? 'You' : $this->shortName($row['user']),
            'rank' => $row['rank'],
            'points' => $row['points'],
            'correct' => $row['correct'],
            'played' => $row['played'],
            'confirmed' => $row['confirmed'],
            'mine' => $row['user']->id === $me,
        ]);
    }

    /** Has anything been decided yet? A final on the slate, or a graded pick on the table. */
    #[Computed]
    public function started(): bool
    {
        return $this->standings->contains(fn (array $row) => $row['played'] > 0)
            || ($this->slate?->games ?? collect())->contains(fn (SlateGame $slateGame) => (bool) $slateGame->game->completed);
    }

    /**
     * What can be stated before the first final: how many are in, and when
     * the first game kicks off, in Eastern time. A slate with no kickoff at
     * all states no time rather than a made-up one.
     *
     * @return list<string>
     */
    #[Computed]
    public function waitingFacts(): array
    {
        $in = $this->standings->count();
        $games = ($this->slate?->games ?? collect())->map(fn (SlateGame $slateGame) => $slateGame->game);
        $first = $games->pluck('kickoff_at')->filter()->sortBy(fn ($kickoff) => $kickoff->getTimestamp())->first();

        return array_values(array_filter([
            $in.' '.Str::plural('player', $in).' in',
            match (true) {
                $games->contains(fn ($game) => $game->hasKickedOff()) => 'First game under way',
                $first !== null => 'First kickoff '.$first->timezone(config('cfb.timezone'))->format('D, M j \a\t g:ia').' ET',
                default => null,
            },
        ]));
    }

    /**
     * The reader's own row as the line in the bar: BowlBoard's rank said the
     * way the clubhouse says a place ("T-2nd of 9"), and the row's own
     * numbers. Nothing is worked out here; a shared rank is one another row
     * holds.
     *
     * Null when the reader is not listed, before anything is decided, and in
     * a field of one: "1st of 1" is a trophy for turning up.
     *
     * @return list<array{label: string, value: string}>|null
     */
    #[Computed]
    public function myStanding(): ?array
    {
        $rows = $this->standings;
        $mine = $rows->firstWhere('mine', true);

        if ($mine === null || $rows->count() < 2 || ! $this->started) {
            return null;
        }

        return [
            ['label' => 'Place', 'value' => Placing::label([
                'place' => $mine['rank'],
                'field' => $rows->count(),
                'tied' => $rows->where('rank', $mine['rank'])->count() > 1,
            ])],
            ['label' => 'Correct', 'value' => $mine['correct'].' of '.$mine['played']],
            ['label' => 'Points', 'value' => $mine['points'].' pts'],
        ];
    }

    /** "Pat S." — first name and last initial. A handle is never required here. */
    private function shortName(User $user): string
    {
        $initial = Str::upper(mb_substr(trim((string) $user->last_name), 0, 1));

        return trim($user->first_name.' '.($initial === '' ? '' : $initial.'.'));
    }
}
