@props([
    /** The one card this launch deals, as the deck wrote it. */
    'phrase',
])

{{--
    THE LAUNCH CURTAIN under the skin: night sky, the lockup, a string of
    bulbs that lights one at a time, one line, and a snowy field at the foot.
    Drawn inside x-boot-splash, which owns whether it shows and for how long.

    Its own small drawing, NOT x-skin.scene: this sits in every page under
    `display: none`, and a gradient or <use> target in there that shared an id
    with the page's own scene would blank the scene.

    Nothing waits for Alpine. The line is plain text with no cloak, and the
    bulbs are lit in their own right: the animation only says when.
--}}
@php
    $bulbs = 9;

    // [x, foot, height]: the middle 390 is what a phone sees.
    $pines = [[90, 168, 70], [200, 164, 96], [330, 170, 60], [455, 166, 84], [556, 164, 92], [606, 172, 54], [846, 172, 50], [888, 162, 100], [990, 168, 66], [1100, 164, 92], [1230, 170, 62], [1350, 166, 88]];

    $flakes = [[548, 40, 1.6], [590, 14, 1.1], [628, 62, 2], [668, 30, 1.3], [704, 78, 1.2], [742, 18, 1.8], [778, 54, 1.1], [812, 88, 1.7], [846, 26, 1.4], [884, 48, 2], [480, 58, 1.8], [400, 24, 1.4], [300, 66, 1.9], [180, 34, 1.5], [60, 60, 1.8], [950, 20, 1.5], [1030, 64, 1.9], [1140, 30, 1.4], [1260, 58, 1.8], [1390, 26, 1.5]];
@endphp

<svg class="pointer-events-none absolute inset-x-0 bottom-0 -z-10 h-[200px] w-full" viewBox="0 0 1440 200" preserveAspectRatio="xMidYMax slice" focusable="false" data-boot-field>
    {{-- Not on a phone held sideways: the sky and the words share that room. --}}
    <g fill="#fff" class="[@media(height<35rem)]:hidden">
        @foreach ($flakes as [$x, $y, $r])
            <circle cx="{{ $x }}" cy="{{ $y }}" r="{{ $r }}" opacity=".75" />
        @endforeach
    </g>
    <path d="M0 152Q260 130 560 150T1060 148T1440 146V200H0Z" fill="#14294a" />
    @foreach ($pines as [$x, $foot, $tall])
        <g transform="translate({{ $x }} {{ $foot }}) scale({{ $tall / 100 }})">
            <path d="M-3 -8H3V4H-3Z" fill="#2a1c18" />
            <path d="M0 -62L32 -6H-32Z" fill="#0f4a38" />
            <path d="M0 -82L26 -32H-26Z" fill="#146047" />
            <path d="M0 -100L19 -58H-19Z" fill="#146047" />
            <path d="M0 -100L9 -80Q4 -84 0 -79Q-4 -84 -9 -80Z" fill="#eaf3fb" />
        </g>
    @endforeach
    <path d="M0 172Q180 156 420 172T780 172T1120 170T1440 172V200H0Z" fill="#eaf3fb" />
</svg>

<x-brand.lockup stacked size="lg" class="shrink-0 motion-safe:animate-boot-rise" />

<svg class="h-10 w-56 shrink-0 overflow-visible" viewBox="0 0 224 40" focusable="false" data-boot-lights>
    <path d="M0 4Q112 40 224 4" fill="none" stroke="#33527a" stroke-width="1.5" />
    @for ($i = 0; $i < $bulbs; $i++)
        @php
            $along = ($i + 0.5) / $bulbs;
            $x = round(224 * $along, 1);
            $y = round(4 + 72 * $along * (1 - $along) + 6, 1);
        @endphp
        <rect x="{{ $x - 3.5 }}" y="{{ $y - 5 }}" width="7" height="10" rx="3.5" fill="none" stroke="#7f9cc2" />
        <g data-boot-bulb style="animation-delay: {{ 150 + $i * 100 }}ms">
            <circle cx="{{ $x }}" cy="{{ $y }}" r="10" fill="#ffd166" opacity=".1" />
            <circle cx="{{ $x }}" cy="{{ $y }}" r="7.5" fill="#ffd166" opacity=".2" />
            <rect x="{{ $x - 3.5 }}" y="{{ $y - 5 }}" width="7" height="10" rx="3.5" fill="#ffd166" />
        </g>
    @endfor
</svg>

<p class="flex h-16 items-start justify-center px-6 text-center text-lg leading-tight font-semibold text-balance text-zinc-200" data-boot-phrase>{{ $phrase }}</p>
