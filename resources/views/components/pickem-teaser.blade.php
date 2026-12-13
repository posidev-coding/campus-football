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

@if ($bowl)
    {{-- THE BOWL PICK'EM'S DOOR, DRAWN AS ONE (slice 10). In bowl season it
         is the one thing happening, and a dashed row built to look inert
         said the opposite. It wears the bowl screen's own band (x-bowl-hero:
         dark with or without a skin, the night sky under one) so the door on
         Home and the screen behind it are visibly the same place.

         Still ONE link with one destination, so the arrow is a mark and not
         a second control. The pill is drawn here rather than with
         flux:badge, whose light-mode green is dark type for a light page
         and this surface is dark in both modes. --}}
    <a
        href="{{ App\Support\Bowl::PATH }}"
        wire:navigate
        data-bowl-teaser
        {{ $attributes->class(['group/door flex items-center gap-3 rounded-2xl bg-zinc-900 px-4 py-3.5 text-white transition hover:brightness-110 dark:ring-1 dark:ring-white/10 dark:ring-inset']) }}
    >
        <x-skin.scene size="strip" />

        <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2">
                <flux:icon name="check-badge" variant="mini" class="shrink-0 text-brand-lager" />
                <span class="font-semibold">Bowl Pick'em</span>
                <span class="rounded-md bg-emerald-400/20 px-1.5 py-0.5 text-xs font-medium text-emerald-300">Live</span>
            </div>

            <p class="pt-1 text-sm text-zinc-300">{{ App\Support\Voice::line('home.pickem.bowl') }}</p>
        </div>

        <flux:icon name="arrow-right" variant="mini" class="shrink-0 text-zinc-300 transition-transform group-hover/door:translate-x-0.5" />
    </a>
@else
{{-- Closed, the card it always was: the regular season's door to My Picks. --}}
<a
    href="{{ route('pickem.home') }}"
    wire:navigate
    {{-- The tour's room beat spotlights this card — the visible door into
         a contest. The anchor exists only while the flag is open, which is
         what makes pre-flip tours step over that stop entirely. --}}
    @if ($pickemOpen) data-tour="room" @endif
    {{ $attributes->class(['block rounded-xl border border-dashed border-zinc-300 px-4 py-3 transition-colors hover:border-zinc-400 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:border-zinc-600 dark:hover:bg-zinc-900']) }}
>
    <div class="flex items-center gap-2">
        <flux:icon name="check-badge" variant="mini" class="text-zinc-400" />
        <span class="font-semibold">Pick'em</span>
        @if ($pickemOpen)
            <flux:badge size="sm" color="green">Live</flux:badge>
        @else
            <flux:badge size="sm" color="zinc">Coming soon</flux:badge>
        @endif
    </div>

    <p class="pt-1 text-sm text-zinc-500 dark:text-zinc-400">
        {{ App\Support\Voice::line($pickemOpen ? 'home.pickem.live' : 'home.pickem') }}
    </p>
</a>
@endif
