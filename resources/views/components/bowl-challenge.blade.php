{{--
    THE STOCKING STUFFER BOWL CHALLENGE, said as one thing with a prize on it: what
    everybody who plays is in, and the only standings that win anything. A
    private Bowl Group is never drawn with this card, which is how the two
    stay apart.

    Facts only, and the same ones for every reader at every moment, so it can
    sit above the bowl cards: nothing on it comes, goes or changes height on a
    tap. The name and the prize are Bowl::CHALLENGE and Bowl::PRIZE.

    `href` makes the whole card the way to the Challenge's own page. `brief` is
    the Standings screen's, where the card is the top of the table it pays
    (partials/bowl-board): its name is a heading and the prize is one line.
--}}
@props([
    'href' => null,
    'brief' => false,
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
    data-bowl-challenge
>
    <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-amber-400 text-amber-950" aria-hidden="true" data-bowl-seal>
        <flux:icon name="gift" variant="mini" />
    </span>

    <span class="flex min-w-0 flex-1 flex-col gap-0.5">
        <span class="text-base leading-tight font-bold" @if ($id !== null) id="{{ $id }}" @endif @if ($brief) role="heading" aria-level="2" @endif>{{ App\Support\Bowl::CHALLENGE }}</span>
        <span class="text-sm leading-snug text-pretty">{{ $brief ? 'First place wins a '.App\Support\Bowl::PRIZE.'.' : App\Support\Voice::line('bowl.challenge.prize', App\Support\Bowl::challenge()) }}</span>
    </span>

    {{-- The board under a brief card says where it goes in words. --}}
    @if ($href !== null && ! $brief)
        <flux:icon name="chevron-right" variant="micro" class="mt-1 shrink-0 text-zinc-500 dark:text-zinc-400" />
    @endif
</{{ $tag }}>
