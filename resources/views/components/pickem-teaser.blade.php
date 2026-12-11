{{--
    A designed card that WAS deliberately inert — no link, no button — so the
    app read as a pick'em host from the first screen without promising a
    screen that was not there. The Picks screen exists now, so the card is the
    entry point it always planned to become: the whole card navigates, because
    a card with one destination and a separate "go" affordance is two taps
    drawn as one.
--}}
@props([
    /**
     * Whether the bowl pick'em is the Picks tab right now. A host that has
     * already asked App\Support\Bowl passes its answer; null asks here.
     */
    'bowl' => null,
])

@php
    // The commit-11 config mirror, never Feature::active() — this renders
    // on every Home, and the tour walks past it on launch day.
    $pickemOpen = config('cfb.pickem_open') === true || (bool) auth()->user()?->isAdmin();

    /*
     * WHILE THE BOWL PICK'EM IS OPEN this card is ITS door (bowl-pickem.md,
     * slice 9): it names the bowl game, goes to /bowl, and is live for
     * everybody — a guest included, because the bowl door is not behind the
     * pick'em flag. It drops the tour's room anchor on purpose: there is no
     * room to get into, so the walk steps over that stop. Closed, every
     * branch below is the one it always was.
     */
    $bowl ??= App\Support\Bowl::isOpen();
@endphp

<a
    href="{{ $bowl ? App\Support\Bowl::PATH : route('pickem.home') }}"
    wire:navigate
    {{-- The tour's room beat spotlights this card — the visible door into
         a contest. The anchor exists only while the flag is open, which is
         what makes pre-flip tours step over that stop entirely. --}}
    @if ($pickemOpen && ! $bowl) data-tour="room" @endif
    @if ($bowl) data-bowl-teaser @endif
    {{ $attributes->class(['block rounded-xl border border-dashed border-zinc-300 px-4 py-3 transition-colors hover:border-zinc-400 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:border-zinc-600 dark:hover:bg-zinc-900']) }}
>
    <div class="flex items-center gap-2">
        <flux:icon name="check-badge" variant="mini" class="text-zinc-400" />
        {{-- Two fixed strings, printed raw: an escaping echo would turn the
             apostrophe into an entity, and the closed card must be the
             bytes it always was. --}}
        <span class="font-semibold">{!! $bowl ? "Bowl Pick'em" : "Pick'em" !!}</span>
        @if ($pickemOpen || $bowl)
            <flux:badge size="sm" color="green">Live</flux:badge>
        @else
            <flux:badge size="sm" color="zinc">Coming soon</flux:badge>
        @endif
    </div>

    <p class="pt-1 text-sm text-zinc-500 dark:text-zinc-400">
        {{ App\Support\Voice::line(match (true) {
            $bowl => 'home.pickem.bowl',
            $pickemOpen => 'home.pickem.live',
            default => 'home.pickem',
        }) }}
    </p>
</a>
