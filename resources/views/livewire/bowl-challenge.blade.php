<?php

use App\Livewire\Concerns\GuessesTitleTotal;
use App\Livewire\Concerns\PlaysBowl;
use App\Livewire\Concerns\ReadsBowlStandings;
use App\Support\Bowl;
use App\Support\PageMeta;
use App\Support\Voice;
use Livewire\Component;

/**
 * THE STOCKING STUFFER BOWL CHALLENGE'S OWN PAGE — /bowls/challenge
 * (bowl-season-refresh.md): the prize, how it is won, and everybody in it.
 * Founder, 2026-12-13. The Standings tab keeps a summary that opens this, and
 * a private group is never mentioned here: it is a different thing with no
 * prize, and the two are told apart by never sharing a card.
 *
 * The whole table, unlike the summary: this is the page somebody opens to see
 * it. Who counts is BowlBoard's answer (ReadsBowlStandings), and nobody's pick
 * is here, only how many.
 *
 * The title game's total-points guess, which breaks a tie, is here too, once
 * that game has its teams (partials/bowl-guess).
 */
new class extends Component
{
    use GuessesTitleTotal, PlaysBowl, ReadsBowlStandings;

    public function mount(): void
    {
        if ($this->available && auth()->check()) {
            $this->seat();
        }

        $this->describe();

        if ($this->available) {
            app(PageMeta::class)->set(title: Bowl::CHALLENGE);
        }
    }
}; ?>

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" @if ($this->polls) wire:poll.30s.visible @endif data-bowl-challenge-page>
    <h1 class="sr-only">{{ Bowl::CHALLENGE }}</h1>

    @if (! $this->available || $this->slate === null)
        {{-- The same plain line /bowls gives, and nothing behind it. --}}
        <x-bowl-hero title="Bowl Pick'em" data-bowl-closed>
            {{ Voice::line('bowl.closed') }}
        </x-bowl-hero>
    @else
        <x-bowl-bar :title="Bowl::CHALLENGE">
            @if (! $this->started && $this->kickoffFact !== null)
                <p class="tabular text-xs font-semibold whitespace-nowrap" data-bowl-kickoff>{{ $this->kickoffFact }}</p>
            @endif
        </x-bowl-bar>

        {{-- The installed app has no back button of its own. --}}
        <a href="{{ route('bowl.standings') }}" wire:navigate class="focus-ring relative flex items-center gap-1 self-start rounded text-sm font-semibold after:absolute after:-inset-3" data-bowl-back>
            <flux:icon name="chevron-left" variant="micro" />
            Standings
        </a>

        {{-- THE PRIZE, as the card it is. The winner's is digital; this is
             the picture of it. --}}
        <div class="flex min-h-48 items-center justify-between gap-4 rounded-2xl border border-amber-300 bg-amber-50 p-6 text-zinc-900 dark:border-amber-500/40 dark:bg-amber-950/40 dark:text-zinc-100" data-bowl-challenge data-bowl-gift>
            <div class="flex min-w-0 flex-col">
                <p class="text-xs font-bold tracking-[0.2em] uppercase">First place</p>
                <p class="tabular pt-1 text-6xl leading-none font-extrabold tracking-tighter">{{ Str::before(Bowl::PRIZE, ' ') }}</p>
                <p class="pt-1 text-xl leading-tight font-bold tracking-tight">{{ Str::after(Bowl::PRIZE, ' ') }}</p>
                <p class="pt-4 text-xs leading-snug font-semibold">{{ Bowl::CHALLENGE }}</p>
            </div>

            <span class="me-2 flex size-16 shrink-0 items-center justify-center rounded-full bg-amber-400 text-amber-950" aria-hidden="true" data-bowl-seal>
                <flux:icon name="gift" class="size-8" />
            </span>
        </div>

        <section class="flex flex-col gap-2.5 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900" data-bowl-challenge-rules>
            <h2 class="text-base leading-tight font-bold">How it works</h2>
            <ul class="flex list-disc flex-col gap-1.5 ps-4.5 text-sm leading-snug text-pretty text-zinc-600 marker:text-amber-600 dark:text-zinc-300 dark:marker:text-amber-400">
                @foreach (['who', 'win', 'tie', 'still', 'delivery'] as $rule)
                    <li>{{ Voice::line('bowl.challenge.'.$rule) }}</li>
                @endforeach
            </ul>
        </section>

        @auth
            @include('partials.bowl-confirm')
        @endauth

        @include('partials.bowl-guess')

        @if (auth()->guest() || ($this->counts && $this->myPicks->isEmpty()))
            <flux:button :href="route('bowl')" wire:navigate variant="primary" class="min-h-12 w-full text-base" data-bowl-join>
                Make your picks
            </flux:button>
        @endif

        <section class="flex flex-col gap-2" aria-labelledby="bowl-challenge-standings">
            <div class="flex flex-col gap-0.5">
                <h2 id="bowl-challenge-standings" class="text-base font-bold">Standings</h2>
                @unless ($this->started || $this->standings->isEmpty())
                    <p class="text-sm text-zinc-500 dark:text-zinc-400" data-bowl-standings-waiting>{{ Voice::line('bowl.standings.waiting') }}</p>
                @endunless
            </div>

            <div class="overflow-hidden rounded-xl border border-zinc-200 bg-white *:first:border-t-0 dark:border-zinc-800 dark:bg-zinc-900" data-bowl-board="overall">
                @include('partials.bowl-table', [
                    'key' => 'overall',
                    'rows' => $this->inOrder($this->standings),
                    'total' => $this->standings->count(),
                    'place' => $this->placeOn($this->standings),
                    'started' => $this->started,
                ])
            </div>
        </section>
    @endif
</div>
