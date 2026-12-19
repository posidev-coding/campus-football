{{--
    THE TOP OF A SEATED BOWL SCREEN (bowl-season-refresh.md, checkpoint 2):
    one row of night — the screen's name on the left, whatever the slot says
    on the right — ending in the low strip of the field. The door's states
    wear the taller `x-bowl-hero` instead; a screen has one or the other.

    WITH `lights` (checkpoint 4, the pick list) the row carries the reader's
    string and STICKS, so a bulb comes on in view wherever in the list the tap
    was. The strip of field is then its own box under it, and scrolls away.
    The slot has to say the string's count in words: the bulbs are hidden from
    assistive tech.

    Plain dark with no skin, and no strip. Under the seasonal one skin.css
    bleeds it to the edges of the window, pads it for the scene, and turns the
    header above it into the same sky.

    The title is a paragraph and hidden from assistive tech: every bowl
    screen's `h1` is its screen-reader one, and this repeats it.
--}}
@props([
    'title',
    /** @var list<array{id: int, state: string, tbd: bool, live: bool}>|null from BowlLights::for() */
    'lights' => null,
])

@if ($lights !== null)
    <div {{ $attributes->class(['sticky top-[var(--chrome-offset)] z-30 -mx-4 -mt-5 bg-zinc-900 px-4 pt-1.5 text-white']) }} data-bowl-lit data-bowl-bar>
        <x-bowl-lights :lights="$lights" :sag="10" class="-mx-2.5 sm:mx-0" />

        <div class="flex flex-wrap items-center justify-between gap-x-3">
            <p class="text-xl leading-tight font-bold tracking-tight" aria-hidden="true" data-bowl-bar-title>{{ $title }}</p>

            {{ $slot }}
        </div>
    </div>

    @if (App\Support\Skin::current() !== null)
        <div class="relative isolate -mt-4 overflow-hidden" data-bowl-strip>
            <x-skin.scene size="strip" :pines="0.75" />
        </div>
    @endif
@else
    <div {{ $attributes->class(['relative isolate overflow-hidden rounded-2xl bg-zinc-900 px-5 py-4 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset']) }} data-bowl-bar>
        {{-- Low pines: a snow-capped one behind the title makes the title unreadable. --}}
        <x-skin.scene size="strip" :pines="0.6" />

        <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
            <p class="text-xl leading-tight font-bold tracking-tight" aria-hidden="true" data-bowl-bar-title>{{ $title }}</p>

            {{ $slot }}
        </div>
    </div>
@endif
