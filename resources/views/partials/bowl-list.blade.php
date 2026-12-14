{{--
    THE LIST: the whole schedule, in the order it is played. Played, folded
    away; On now; then every game still to come, PICKED OR NOT. It had a "To
    pick" and a "Picked" for its first day open, and whoever picked in small
    batches came back to find their games gone to the bottom (the founder, Dec
    13). A pick never changes where a game is. The way to the next one without
    a pick is the bar's Next. The guest's read-only slate is this same list.

    "Lines move until kickoff" is said here, once, and not on each card, and not
    over the playoff alone, where an upset pays nothing extra.

    THE QUICK FILTERS narrow Coming up and nothing else. The tabs say plainly what
    they show; the line under them is where the joke goes.

    Expects $zones, $engine and $interactive from the including view.
--}}
@include('partials.bowl-played', ['interactive' => $interactive])

@if ($zones['onNow']->isNotEmpty())
    <section id="bowl-on-now" class="flex scroll-mt-[calc(var(--chrome-offset)+6rem)] flex-col gap-3" wire:key="bowl-zone-onnow" data-bowl-zone="on-now">
        {{-- A game that ended on this visit is still here, with its result.
             When they all have, nothing is on. --}}
        <h2 class="text-base font-bold">{{ $zones['playing'] > 0 ? 'On now' : 'Just finished' }}</h2>
        @include('partials.bowl-days', ['days' => $zones['onNow'], 'zone' => 'onnow', 'interactive' => $interactive, 'headings' => false])
    </section>
@endif

@if ($this->linesMove && $this->viewing !== 'playoff')
    <p class="text-xs text-zinc-500 dark:text-zinc-400" wire:key="bowl-lines-move" data-bowl-lines-move>
        {{ App\Support\Voice::line('bowl.lines.move', [
            'bonus' => '+'.App\Services\Contests\BowlMode::UPSET_BONUS,
            'line' => App\Services\Contests\BowlMode::UPSET_LINE,
        ]) }}
    </p>
@endif

@if ($zones['ahead']->isNotEmpty())
    <section class="flex flex-col gap-3" wire:key="bowl-zone-ahead" data-bowl-zone="ahead">
        <div class="flex flex-col gap-2">
            <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <h2 class="text-base font-bold">Coming up</h2>

                @if ($this->views !== [])
                    <x-gutter-tabs
                        :items="$this->views"
                        :selected="$this->viewing"
                        model="view"
                        label="Games to show"
                        key-prefix="bowl-view"
                        data-bowl-views
                    />
                @endif
            </div>

            @if ($this->viewing !== 'all')
                <p class="text-sm text-zinc-600 dark:text-zinc-300" wire:key="bowl-view-says" data-bowl-view-says>
                    {{ App\Support\Voice::line('bowl.view.'.$this->viewing) }}
                </p>
            @endif
        </div>

        @include('partials.bowl-days', ['days' => $zones['ahead'], 'zone' => 'ahead', 'interactive' => $interactive])
    </section>
@endif
