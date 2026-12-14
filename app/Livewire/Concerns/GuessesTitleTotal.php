<?php

namespace App\Livewire\Concerns;

use App\Actions\GuessTitleTotal;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\NoBowlEntry;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\SlateEntry;
use App\Models\SlateGame;
use App\Support\Bowl;
use App\Support\Voice;
use Illuminate\Auth\AuthenticationException;
use InvalidArgumentException;
use Livewire\Attributes\Computed;

/**
 * The tiebreaker, as a screen asks for it: the title game's total points.
 * Under that game on Picks, on the Challenge's own page, and the last thing
 * Home sends somebody to. `partials/bowl-guess` draws it.
 *
 * ONLY THE READER'S OWN GUESS IS EVER READ HERE. Used beside PlaysBowl.
 */
trait GuessesTitleTotal
{
    /** What is typed in the box. The stored guess is `myGuess`. */
    public string $guess = '';

    public function mountGuessesTitleTotal(): void
    {
        $this->guess = (string) $this->myGuess;
    }

    #[Computed]
    public function titleGame(): ?SlateGame
    {
        return Bowl::titleGame($this->slate);
    }

    /** Not looked up until there is a game to guess, which is most of the season. */
    #[Computed]
    public function myGuess(): ?int
    {
        $game = $this->titleGame?->game;

        return auth()->guest() || $game?->home_team_id === null || $game->away_team_id === null ? null : SlateEntry::query()
            ->where(['slate_id' => $this->slate->id, 'user_id' => auth()->id()])
            ->first()
            ?->tiebreaker_total;
    }

    /** May this reader guess right now? */
    #[Computed]
    public function canGuess(): bool
    {
        return $this->available && $this->counts && Bowl::takesTitleGuess($this->slate);
    }

    /** The one thing left for somebody who is picking and has not guessed. */
    #[Computed]
    public function owesGuess(): bool
    {
        return $this->canGuess && $this->myGuess === null && $this->myPicks->isNotEmpty();
    }

    public function saveGuess(GuessTitleTotal $action): void
    {
        if (! $this->available || $this->slate === null) {
            return;
        }

        $this->resetErrorBag('guess');

        $typed = trim($this->guess);

        if (! ctype_digit($typed) || (int) $typed < GuessTitleTotal::MIN || (int) $typed > GuessTitleTotal::max()) {
            $this->refuseGuess('bowl.guess.invalid');

            return;
        }

        try {
            $this->guess = (string) $action->handle(auth()->user(), $this->slate, (int) $typed)->tiebreaker_total;
        } catch (PickLocked) {
            $this->refuseGuess('bowl.guess.locked');
        } catch (BowlEntryUnconfirmed) {
            $this->refuseGuess('bowl.guess.unconfirmed');
        } catch (NoBowlEntry) {
            $this->refuseGuess('bowl.guess.no_entry');
        } catch (NotGroupMember|AuthenticationException|InvalidArgumentException) {
            $this->refuseGuess('bowl.guess.changed');
        }

        unset($this->myGuess, $this->canGuess, $this->owesGuess);
    }

    private function refuseGuess(string $key): void
    {
        $this->addError('guess', Voice::line($key, ['min' => GuessTitleTotal::MIN, 'max' => GuessTitleTotal::max()]));
    }
}
