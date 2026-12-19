{{--
    HOME'S TOP while the bowl pick'em is open (bowl-season-refresh.md,
    checkpoint 3): the wordmark, the string of lights and whatever the slot
    says, over the snowy field. `hero` is the whole field, for a seated
    reader; `strip` is the low one, for a guest whose door has to fit under it
    on one phone screen.

    Its own component rather than x-bowl-hero, which is titled and has facts:
    this one has a brand row and bulbs. A dark band with no skin; skin.css
    bleeds it to the window's edges and gives the art its room.

    WITH `sticky` (a seated reader's Home) the string STAYS while the page
    scrolls under it, as it does on the pick list, so a bulb comes on in view
    wherever the tapped card is. A stuck box cannot live inside a scene that
    clips, so the top is then three boxes of one sky: the wordmark, the string
    and the field. They are siblings in the host's column, which is what the
    string sticks within, and each pulls the next one up over the column's gap.

    The wordmark is phone-only, like the bar it replaces: from `sm` the header
    carries the brand. Its row keeps the right end clear for the search button
    bowl-home lays over it.
--}}
@props([
    /** `hero` or `strip`, x-skin.scene's two. */
    'size' => 'hero',
    /** @var list<array{id: int, state: string, tbd: bool, live: bool}> */
    'lights' => [],
    'sticky' => false,
])

@if ($sticky)
    <div class="dark -mx-4 -mb-5 rounded-t-2xl bg-zinc-900 px-5 pt-3 text-white sm:hidden" data-bowl-top>
        <div class="flex min-h-11 items-center pe-14" data-bowl-brand>
            <x-brand.lockup size="md" />
        </div>
    </div>

    <div class="sticky top-[var(--chrome-offset)] z-30 -mx-4 -mb-5 bg-zinc-900 px-4 pt-1.5 pb-1 sm:rounded-t-2xl sm:pt-3 sm:pb-2" data-bowl-string>
        <x-bowl-lights :lights="$lights" class="-mx-2.5 sm:mx-0" />
    </div>
@endif

<div {{ $attributes->class(['rounded-2xl pt-3 dark:ring-1 dark:ring-white/10 dark:ring-inset' => ! $sticky, '-mx-4 rounded-b-2xl' => $sticky, 'relative isolate overflow-hidden bg-zinc-900 px-5 pb-5 text-white']) }} data-bowl-scene="{{ $size }}" @if ($sticky) data-bowl-joined @endif>
    {{-- Low pines in the strip, the bar's own: a tall one stands in the pitch. --}}
    <x-skin.scene :size="$size" :pines="$size === 'strip' ? 0.6 : 1" />

    {{-- `dark`: the wordmark dresses for the page, and this band is night in both modes. --}}
    @unless ($sticky)
        <div class="dark flex min-h-11 items-center pe-14 pb-1 sm:hidden" data-bowl-brand>
            <x-brand.lockup size="md" />
        </div>

        <x-bowl-lights :lights="$lights" class="-mx-2.5 mb-2 sm:mx-0" />
    @endunless

    {{ $slot }}
</div>
