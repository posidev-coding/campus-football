{{--
    THE STOCKING STUFFER BOWL CHALLENGE, said as one thing with a prize on it: what
    everybody who plays is in, and the only standings that win anything. A
    private Bowl Group is never drawn with this card, which is how the two
    stay apart.

    Facts only, and the same ones for every reader at every moment, so it can
    sit above the bowl cards: nothing on it comes, goes or changes height on a
    tap. The name and the prize are Bowl::CHALLENGE and Bowl::PRIZE.

    `rules` is the Standings screen's, where the card is the top of the table
    it pays (partials/bowl-board): its name is a heading, the prize is one line,
    and who is in it, how it is won and where it goes are one tap away. `href` makes the whole card the way
    to those standings.
--}}
@props([
    'href' => null,
    'rules' => false,
    /** The name's own id, for whatever it labels. */
    'id' => null,
])

@php
    $tag = $href === null ? 'div' : 'a';
@endphp

<{{ $tag }}
    @if ($href !== null) href="{{ $href }}" wire:navigate @endif
    {{ $attributes->class([
        'flex items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-zinc-900 dark:border-amber-500/40 dark:bg-amber-950/40 dark:text-zinc-100',
        'focus-ring hover:border-amber-400 dark:hover:border-amber-500/70' => $href !== null,
    ]) }}
    x-data="{ rules: false }"
    data-bowl-challenge
>
    <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-amber-400 text-amber-950" aria-hidden="true">
        <flux:icon name="gift" variant="mini" />
    </span>

    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
        <span class="text-base leading-tight font-bold" @if ($id !== null) id="{{ $id }}" @endif @if ($rules) role="heading" aria-level="2" @endif>{{ App\Support\Bowl::CHALLENGE }}</span>
        <span class="text-sm leading-snug text-pretty">{{ $rules ? 'First place wins a '.App\Support\Bowl::PRIZE.'.' : App\Support\Voice::line('bowl.challenge.prize', App\Support\Bowl::challenge()) }}</span>

        @if ($rules)
            <button
                type="button"
                x-on:click="rules = ! rules"
                aria-expanded="false"
                x-bind:aria-expanded="rules"
                aria-controls="bowl-challenge-rules"
                class="focus-ring relative mt-1 flex items-center gap-1 self-start rounded text-sm font-semibold underline underline-offset-2 after:absolute after:-inset-3"
            >
                How it works
                <flux:icon name="chevron-down" variant="micro" class="transition-transform" x-bind:class="rules && 'rotate-180'" />
            </button>
            <span id="bowl-challenge-rules" x-show="rules" x-cloak class="block pt-1.5 text-sm leading-snug text-pretty" data-bowl-challenge-rules>{{ App\Support\Voice::line('bowl.challenge.rules') }}</span>
        @endif
    </span>

    @if ($href !== null)
        <flux:icon name="chevron-right" variant="micro" class="mt-1 shrink-0 text-zinc-500 dark:text-zinc-400" />
    @endif
</{{ $tag }}>
