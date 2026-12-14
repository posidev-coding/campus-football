{{--
    THE TIEBREAKER: the title game's total points, guessed once both teams are
    known and locked at that game's kickoff (App\Livewire\Concerns\GuessesTitleTotal).
    Under the title game on Picks, and on the Challenge's own page.

    A number and a button, because a number has no moment it is finished: the
    picks save on a tap and this does not, so it says when it has. The saved
    line keeps its room before there is a guess, so saving moves nothing.

    After the final it says what the total was, to everybody. Nobody else's
    guess is here; the standings show the ones that settled a tie.
--}}
@php
    $total = App\Support\Bowl::titleTotal($this->slate);
    $kicked = $this->titleGame?->game->hasKickedOff() ?? false;
@endphp

@if ($this->canGuess || $total !== null || ($kicked && $this->myGuess !== null))
    <section id="bowl-guess" wire:key="bowl-guess" aria-labelledby="bowl-guess-title" class="flex scroll-mt-[calc(var(--chrome-offset)+6rem)] flex-col gap-2.5 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" data-bowl-guess>
        <div class="flex flex-col gap-0.5">
            <h3 id="bowl-guess-title" class="text-base leading-tight font-bold">Tiebreaker</h3>
            @if ($this->canGuess)
                <p id="bowl-guess-ask" class="text-sm leading-snug text-pretty text-zinc-600 dark:text-zinc-300">{{ App\Support\Voice::line('bowl.guess.ask') }}</p>
            @endif
        </div>

        @if ($this->canGuess)
            <form wire:submit="saveGuess" class="flex items-center gap-2">
                <flux:input
                    wire:model="guess"
                    type="text"
                    inputmode="numeric"
                    maxlength="3"
                    autocomplete="off"
                    aria-label="Total points in the title game"
                    aria-describedby="bowl-guess-ask"
                    placeholder="Total points"
                    class="max-w-40"
                    class:input="min-h-11 tabular"
                />
                <flux:button type="submit" variant="primary" class="min-h-11" wire:loading.attr="disabled" wire:target="saveGuess">Save</flux:button>
            </form>

            <flux:error name="guess" class="mt-0!" />

            <p class="tabular text-sm font-medium" role="status" data-bowl-guessed>
                {{ $this->myGuess === null ? 'No guess yet.' : "Your guess is {$this->myGuess}. Change it until kickoff." }}
            </p>
        @else
            <p class="tabular text-sm font-medium" data-bowl-guessed>
                @if ($total !== null) The title game finished with {{ $total }} points. @endif
                @if ($this->myGuess !== null) You guessed {{ $this->myGuess }}. @endif
            </p>
        @endif
    </section>
@endif
