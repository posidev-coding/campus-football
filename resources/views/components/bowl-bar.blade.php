{{--
    THE TOP OF A SEATED BOWL SCREEN (bowl-season-refresh.md, checkpoint 2):
    one row of night — the screen's name on the left, whatever the slot says
    on the right — ending in the low strip of the field. The door's states
    wear the taller `x-bowl-hero` instead; a screen has one or the other.

    Plain dark with no skin. Under the seasonal one skin.css bleeds it to the
    edges of the window, pads it for the scene, and turns the header above it
    into the same sky.

    The title is a paragraph and hidden from assistive tech: every bowl
    screen's `h1` is its screen-reader one, and this repeats it.
--}}
@props(['title'])

<div {{ $attributes->class(['relative isolate overflow-hidden rounded-2xl bg-zinc-900 px-5 py-4 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset']) }} data-bowl-bar>
    {{-- Low pines: a snow-capped one behind the title makes the title unreadable. --}}
    <x-skin.scene size="strip" :pines="0.6" />

    <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
        <p class="text-xl leading-tight font-bold tracking-tight" aria-hidden="true" data-bowl-bar-title>{{ $title }}</p>

        {{ $slot }}
    </div>
</div>
