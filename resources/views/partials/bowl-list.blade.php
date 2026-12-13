{{--
    THE LIST (bowl-season-refresh.md, checkpoint 4): On now, To pick, Picked,
    then Played, folded away. The seated reader's screen and the guest's
    read-only slate are this same list; a guest has no picks, so they have no
    Picked.

    "Lines move until kickoff" is said here, once, and not on each card.

    Expects $zones, $engine and $interactive from the including view.
--}}
@if ($zones['onNow']->isNotEmpty())
    <section id="bowl-on-now" class="flex scroll-mt-[calc(var(--chrome-offset)+6rem)] flex-col gap-3" wire:key="bowl-zone-onnow" data-bowl-zone="on-now">
        {{-- A game that ended on this visit is still here, with its result.
             When they all have, nothing is on. --}}
        <h2 class="text-base font-bold">{{ $zones['playing'] > 0 ? 'On now' : 'Just finished' }}</h2>
        @include('partials.bowl-days', ['days' => $zones['onNow'], 'zone' => 'onnow', 'interactive' => $interactive, 'headings' => false])
    </section>
@endif

@if ($this->linesMove)
    <p class="text-xs text-zinc-500 dark:text-zinc-400" wire:key="bowl-lines-move" data-bowl-lines-move>
        {{ App\Support\Voice::line('bowl.lines.move', ['bonus' => '+'.App\Services\Contests\BowlMode::UPSET_BONUS]) }}
    </p>
@endif

@if ($zones['toPick']->isNotEmpty())
    <section class="flex flex-col gap-3" wire:key="bowl-zone-topick" data-bowl-zone="to-pick">
        <h2 class="text-base font-bold">To pick</h2>
        @include('partials.bowl-days', ['days' => $zones['toPick'], 'zone' => 'topick', 'interactive' => $interactive])
    </section>
@endif

@if ($zones['picked']->isNotEmpty())
    <section class="flex flex-col gap-3" wire:key="bowl-zone-picked" data-bowl-zone="picked">
        <h2 class="text-base font-bold">Picked</h2>
        @include('partials.bowl-days', ['days' => $zones['picked'], 'zone' => 'picked', 'interactive' => $interactive])
    </section>
@endif

@include('partials.bowl-played', ['interactive' => $interactive])
