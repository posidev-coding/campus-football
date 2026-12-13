@props([
    /** `hero`: sky, floodlights, pines, field. `strip`: the same field, cropped low. */
    'size' => 'hero',

    /** How tall the pines stand, against the drawing's own. A host with words right above the strip lowers them. */
    'pines' => 1,
])

{{--
    THE SNOWY STADIUM, the skin's one piece of art. Renders NOTHING with no
    skin: the host is then whatever it always was.

    ONE 1440-wide drawing. The goalpost, both floodlight towers and the near
    pines sit inside the middle 390, and it is cropped from the middle
    (`xMidYMax slice`), so a phone and a desktop see the same field.

    THE PAGE IS THE SNOW. The snowbank is filled with the page's own color,
    and it is the only shape allowed to touch the bottom edge: anything else
    down there shows as a hairline of sky between the bank and the page.

    THE HOST gives it room. The art sits at the bottom of the nearest
    positioned box, under the host's words, and skin.css pads the host by the
    scene's room (204px for `hero`, 74px for `strip`) so nothing drawn and no
    falling flake ever reaches the type above it.

    Colors are custom properties from skin.css, so dark mode needs no second
    drawing. Decoration only: hidden from assistive tech, and no pointer.
--}}
@if (App\Support\Skin::current() !== null)
    @php
        // `copy` is how far down the art the host's words may come.
        // `posts` is the height of the uprights: shorter in the strip.
        [$height, $copy, $posts] = $size === 'strip' ? [150, 76, 78] : [372, 168, 96];

        $width = 1440;
        $at = fn (float $x): float => 525 + $x * 390;
        $ground = $height - 24;

        // The far treeline: one jagged path along the horizon.
        $treeline = 'M0 '.($height - 62);

        for ($i = 0; $i < 148; $i++) {
            $step = $width / 148;
            $treeline .= sprintf(
                'L%.1f %dL%.1f %d',
                ($i + 0.5) * $step,
                $height - 74 - ($i * 7 % 5) * 4,
                ($i + 1) * $step,
                $height - 58 - ($i * 3 % 4) * 2,
            );
        }

        // Every near pine is one drawing, 100 tall, placed and scaled.
        $pine = '';
        $draw = fn (string $path, float ...$points): string => vsprintf($path, array_map(fn (float $point): float => round($point, 2), $points));

        for ($i = 3; $i >= 0; $i--) {
            $top = -100 + $i * 19;
            $half = 52 * (0.4 + 0.15 * ($i + 1));
            $foot = $top + 35;

            $pine .= $draw(
                '<path d="M0 %1$sQ%2$s %3$s %4$s %5$sQ%6$s %7$s %8$s %9$sQ0 %10$s -%11$s %9$sQ-%12$s %7$s -%4$s %5$sQ-%2$s %3$s 0 %1$sZ" fill="currentColor"/>',
                $top, $half * 0.16, $top + 20, $half / 2, $foot, $half * 0.22, $foot - 1.5,
                $half * 0.12, $foot + 3, $foot - 0.5, $half * 0.14, $half * 0.24,
            );
            $pine .= $draw(
                '<path d="M0 %1$sQ%2$s %3$s %4$s %5$sQ%6$s %7$s %8$s %9$sQ%10$s %11$s -%12$s %13$sQ-%14$s %15$s -%16$s %15$sQ-%17$s %18$s 0 %1$sZ" fill="#eaf3fb"/>',
                $top, $half * 0.1, $top + 13, $half * 0.24, $top + 21, $half * 0.13, $top + 20, $half * 0.08, $top + 16,
                $half * 0.02, $top + 22, $half * 0.06, $top + 17, $half * 0.14, $top + 25, $half * 0.3, $half * 0.12, $top + 15,
            );
        }

        // [x, how far above the bottom edge, height, green]: the flanks, then the near ones.
        $stand = [];

        foreach ([[40, 96], [98, 62], [168, 84], [300, 70], [372, 100], [446, 58], [962, 88], [1040, 60], [1118, 98], [1236, 66], [1320, 104], [1398, 72]] as $i => [$x, $tall]) {
            $stand[] = [$x, 12 + $i % 3 * 4, $tall, $i % 2 === 1 ? '#146047' : '#0f4a38'];
        }

        array_push(
            $stand,
            [$at(0.06), 18, 84, '#0f4a38'],
            [$at(0.145), 12, 58, '#146047'],
            [$at(0.95), 16, 92, '#0f4a38'],
            [$at(0.87), 10, 54, '#146047'],
            [$at(0.7), 22, 44, '#12553f'],
        );

        // Snow falls between the words and the bank. A fixed seed, so the sky
        // is the same on every render and a Livewire morph has nothing to do.
        $room = $ground - $copy;
        $seed = 7;
        $next = function () use (&$seed): float {
            $seed = $seed * 16807 % 2147483647;

            return $seed / 2147483647;
        };
        $flakes = '';

        for ($i = 0; $i < ($size === 'strip' ? 70 : 150); $i++) {
            $weight = $next();
            $flakes .= sprintf(
                '<circle cx="%.1f" cy="%.1f" r="%.2f" opacity="%.2f"/>',
                $next() * $width,
                3 + $next() * ($room - 6),
                0.7 + $weight * 1.7,
                0.35 + $weight * 0.6,
            );
        }
    @endphp
    <div aria-hidden="true" data-skin-scene="{{ $size }}" {{ $attributes }}>
        <svg viewBox="0 0 {{ $width }} {{ $height }}" preserveAspectRatio="xMidYMax slice" focusable="false">
            <defs>
                <linearGradient id="skin-sky-{{ $size }}" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0" stop-color="var(--skin-sky-1)" />
                    <stop offset=".5" stop-color="var(--skin-sky-2)" />
                    <stop offset=".82" stop-color="var(--skin-sky-3)" />
                    <stop offset="1" stop-color="var(--skin-sky-4)" />
                </linearGradient>
                <radialGradient id="skin-glow-{{ $size }}">
                    <stop offset="0" stop-color="#fff1c4" stop-opacity=".75" />
                    <stop offset=".25" stop-color="#ffe4a0" stop-opacity=".28" />
                    <stop offset="1" stop-color="#ffe4a0" stop-opacity="0" />
                </radialGradient>
                <g id="skin-pine-{{ $size }}"><rect x="-2.5" y="-10" width="5" height="12" fill="#2a1c18" />{!! $pine !!}</g>
            </defs>

            <rect width="{{ $width }}" height="{{ $ground }}" fill="url(#skin-sky-{{ $size }})" />
            <path d="{{ $treeline }}V{{ $ground }}H0Z" fill="#1b466e" />

            @foreach ([[$at(0.2), 118, 7], [$at(0.84), 132, -7]] as [$x, $tall, $lean])
                <g data-skin-tower>
                <circle cx="{{ $x }}" cy="{{ $height - 40 - $tall }}" r="{{ $tall * 0.62 }}" fill="url(#skin-glow-{{ $size }})" />
                <path d="M{{ $x - 1.6 }} {{ $height - 40 }}L{{ $x - 1 }} {{ $height - 40 - $tall }}h2L{{ $x + 1.6 }} {{ $height - 40 }}Z" fill="#0a1a30" />
                <g transform="translate({{ $x }} {{ $height - 40 - $tall }}) skewY({{ $lean }})">
                    <rect x="-17" y="-9" width="34" height="17" rx="2" fill="#0a1a30" />
                    @foreach ([-12, -4, 4, 12] as $lamp)
                        <circle cx="{{ $lamp }}" cy="-4.6" r="2.9" fill="#fff6d8" /><circle cx="{{ $lamp }}" cy="3.4" r="2.9" fill="#fff6d8" />
                    @endforeach
                </g>
                </g>
            @endforeach

            <path d="M0 {{ $height - 40 }}Q260 {{ $height - 64 }} 560 {{ $height - 42 }}T1060 {{ $height - 44 }}T{{ $width }} {{ $height - 46 }}V{{ $height - 10 }}H0Z" fill="var(--skin-far)" />
            <path d="M{{ $at(0.52) }} {{ $height - 30 }}V{{ $height - 56 }}M{{ $at(0.52) - 19 }} {{ $height - $posts }}V{{ $height - 56 }}H{{ $at(0.52) + 19 }}V{{ $height - $posts }}" fill="none" stroke="var(--skin-gold)" stroke-width="3.4" stroke-linecap="round" />

            @foreach ($stand as [$x, $up, $tall, $green])
                <use href="#skin-pine-{{ $size }}" transform="translate({{ $x }} {{ $height - $up }}) scale({{ $tall * $pines / 100 }})" color="{{ $green }}" />
            @endforeach

            <path data-skin-bank d="M0 {{ $height - 18 }}Q180 {{ $height - 34 }} 420 {{ $height - 18 }}T780 {{ $height - 18 }}T1120 {{ $height - 20 }}T{{ $width }} {{ $height - 18 }}V{{ $height + 1 }}H0Z" fill="var(--skin-page)" />
        </svg>

        {{-- The same snow twice, one above the other, so sliding down by
             exactly one copy lands on the frame it started from. --}}
        <div data-skin-snowfall>
            <svg viewBox="0 0 {{ $width }} {{ $room * 2 }}" preserveAspectRatio="xMidYMin slice" fill="#fff" focusable="false">
                <g id="skin-snow-{{ $size }}">{!! $flakes !!}</g>
                <use href="#skin-snow-{{ $size }}" y="{{ $room }}" />
            </svg>
        </div>
    </div>
@endif
