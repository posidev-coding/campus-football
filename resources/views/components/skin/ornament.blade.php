@props([
    /** One of App\Support\Skin::ORNAMENTS: snowcap, snowfall, lights, sprig. */
    'name',
])

{{--
    ONE ORNAMENT of the seasonal skin: an empty element the stylesheet draws
    on (resources/css/skin.css, under `[data-skin]`).

    It renders NOTHING unless the skin being worn carries this ornament, so
    an unskinned page holds no trace of it — and `winter` holds no lights.

    Decoration only, and the rules are the same for every one of them:
    `aria-hidden`, so no reader is told about snow; `pointer-events: none`
    and positioned out of flow by the stylesheet, so it takes no tap and no
    room; never over a control and never wider than the page.

    A `span` on purpose: it is valid inside a heading (the sprig) and inside
    a block (the rest), and the stylesheet positions every one of them
    absolutely, which makes the tag's own display irrelevant.
--}}
@if (App\Support\Skin::wears($name))
    <span aria-hidden="true" data-skin-ornament="{{ $name }}" {{ $attributes }}></span>
@endif
