{{--
    THE BOWL SCREEN'S TOP, on every state that has no tabs yet: the door a
    guest meets, a Bowl Group's door, and the two "nothing here yet" states
    (bowl-pickem.md, slice 10).

    Below `sm` the app has no top bar and /bowl has no section strip, so
    without this a first-time visitor's screen began with a form. The band
    says what the screen IS before it asks for a name: the title, one line
    of pitch, and what the slate itself can state about its size and dates.

    The title is a plain paragraph on purpose. The screen's `h1` stays
    screen-reader only like every other screen's (.ai/rules/copy-and-voice.md),
    so whichever line here repeats it is hidden from assistive tech rather
    than read twice: the title on the house's own door, the eyebrow on a
    Bowl Group's.

    A dark band with no skin. Under the seasonal one it is the whole top of
    the window: skin.css bleeds it to the edges and pads it for the scene,
    which sits at its bottom, under its words. The band is `isolate` so the
    art is over its background and behind everything said on it.

    `facts` are pre-rendered strings from the caller, and an empty list
    draws no row: this component never invents one.
--}}
@props([
    'title',
    /** The screen's own name above a Bowl Group's: "Bowl Pick'em". */
    'eyebrow' => null,
    /** @var list<string> */
    'facts' => [],
    /** Retired with the skin's ornaments; bowl.blade.php still passes it. */
    'sprig' => false,
])

<div {{ $attributes->class(['relative isolate overflow-hidden rounded-2xl bg-zinc-900 px-5 pt-9 pb-5 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset']) }} data-bowl-hero>
    <x-skin.scene size="hero" />

    @if ($eyebrow !== null)
        <p class="pb-1 text-micro font-semibold tracking-widest text-brand-lager uppercase" aria-hidden="true" data-bowl-hero-eyebrow>{{ $eyebrow }}</p>
    @endif

    <p class="text-2xl leading-tight font-bold tracking-tight break-words text-white" @if ($eyebrow === null) aria-hidden="true" @endif data-bowl-hero-title>{{ $title }}</p>

    <p class="pt-1.5 text-sm text-zinc-300" data-bowl-hero-pitch>{{ $slot }}</p>

    @if ($facts !== [])
        <ul class="flex flex-wrap gap-2 pt-4" data-bowl-facts>
            @foreach ($facts as $fact)
                <li class="tabular rounded-full bg-white/10 px-2.5 py-1 text-xs font-semibold text-zinc-100">{{ $fact }}</li>
            @endforeach
        </ul>
    @endif
</div>
