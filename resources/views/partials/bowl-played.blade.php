{{--
    PLAYED, folded away (bowl-pickem.md, slice 6): every game that was over
    when the screen opened. It is the first thing on the list, because they were
    played first, and closed, because the reader came to pick: its row says how
    many are inside.

    The fold is x-show, not removed, so the cards are in the DOM either way;
    `open` is device state and no morph resets it, the poll's included.

    The running count's link (slice 10) dispatches `bowl-show-played`: the
    fold opens on its LAST day, the games that just ended, under the sticky chrome. The scroll margin is the
    measured header plus the bar with the lights in it. The scroll waits a
    frame as well as a tick: x-show opens on the next frame, and before it the
    page is too short to bring it up.

    Expects $zones, $engine and $interactive from the including view.
--}}
@if ($zones['playedCount'] > 0)
    <section
        x-data="{ open: false }"
        x-on:bowl-show-played.window="open = true; $nextTick(() => requestAnimationFrame(() => [...$el.querySelectorAll('[data-bowl-day]')].at(-1).scrollIntoView({ block: 'start' })))"
        id="bowl-played"
        class="flex scroll-mt-[calc(var(--chrome-offset)+6rem)] flex-col gap-4"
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
