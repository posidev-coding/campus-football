{{--
    PLAYED, folded away (bowl-pickem.md, slice 6): every game that has kicked
    off, live or final, newest day first. Closed by default — the reader came
    to pick — and its row says how many are inside and whether one is live.

    The fold is x-show, not removed, so the cards are in the DOM either way;
    `open` is device state and no morph resets it. Home's "Follow along"
    arrives with `#bowl-played`, so the live games are open on landing.

    The running count's link (slice 10) dispatches `bowl-show-played`: the
    fold opens and comes up under the sticky chrome, which is how a reader
    reaches a live game without scrolling past every unpicked card. The
    scroll margin is the measured header plus that 44px count row.

    Expects $zones, $engine and $interactive from the including view.
--}}
@if ($zones['playedCount'] > 0)
    <section
        x-data="{ open: window.location.hash === '#bowl-played' }"
        x-on:bowl-show-played.window="open = true; $nextTick(() => $el.scrollIntoView({ block: 'start' }))"
        id="bowl-played"
        class="flex scroll-mt-[calc(var(--chrome-offset)+3.5rem)] flex-col gap-4"
        wire:key="bowl-zone-played"
        data-bowl-zone="played"
    >
        <button
            type="button"
            x-on:click="open = ! open"
            x-bind:aria-expanded="open ? 'true' : 'false'"
            aria-expanded="false"
            class="focus-ring flex min-h-12 w-full items-center justify-between gap-3 rounded-lg border border-zinc-200 px-3 py-2.5 text-start dark:border-zinc-700"
        >
            <span class="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5">
                <span class="text-sm font-bold">Played</span>
                <span class="text-sm text-zinc-500">{{ $zones['playedCount'] }} {{ Str::plural('game', $zones['playedCount']) }}</span>

                @if ($zones['live'] > 0)
                    <span class="flex items-center gap-1 text-micro font-semibold text-red-600 dark:text-red-400">
                        <x-live-dot />
                        {{ $zones['live'] }} live
                    </span>
                @endif
            </span>

            <span class="shrink-0 text-zinc-400 transition-transform" x-bind:class="open && 'rotate-180'">
                <flux:icon name="chevron-down" variant="micro" />
            </span>
        </button>

        <div x-show="open" x-cloak class="flex flex-col gap-4">
            @include('partials.bowl-days', ['days' => $zones['played'], 'zone' => 'played', 'interactive' => $interactive])
        </div>
    </section>
@endif
