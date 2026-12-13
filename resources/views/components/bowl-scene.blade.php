{{--
    HOME'S TOP while the bowl pick'em is open (bowl-season-refresh.md,
    checkpoint 3): the wordmark, the string of lights and whatever the slot
    says, over the snowy field. `hero` is the whole field, for a seated
    reader; `strip` is the low one, for a guest whose door has to fit under it
    on one phone screen.

    Its own component rather than x-bowl-hero, which is titled and has facts:
    this one has a brand row and bulbs. A dark band with no skin; skin.css
    bleeds it to the window's edges and gives the art its room.

    The wordmark is phone-only, like the bar it replaces: from `sm` the header
    carries the brand. Its row keeps the right end clear for the search button
    bowl-home lays over it.
--}}
@props([
    /** `hero` or `strip`, x-skin.scene's two. */
    'size' => 'hero',
    /** @var list<array{id: int, state: string, tbd: bool}> */
    'lights' => [],
])

<div {{ $attributes->class(['relative isolate overflow-hidden rounded-2xl bg-zinc-900 px-5 pt-3 pb-5 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset']) }} data-bowl-scene="{{ $size }}">
    {{-- Low pines in the strip, the bar's own: a tall one stands in the pitch. --}}
    <x-skin.scene :size="$size" :pines="$size === 'strip' ? 0.6 : 1" />

    {{-- `dark`: the wordmark dresses for the page, and this band is night in both modes. --}}
    <div class="dark flex min-h-11 items-center pe-14 pb-1 sm:hidden" data-bowl-brand>
        <x-brand.lockup size="md" />
    </div>

    <x-bowl-lights :lights="$lights" class="-mx-2.5 mb-2 sm:mx-0" />

    {{ $slot }}
</div>
