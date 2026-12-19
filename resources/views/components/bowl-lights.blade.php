{{--
    THE STRING OF LIGHTS: one bulb per slate game, in kickoff order
    (bowl-season-refresh.md). Hollow is not picked, gold is picked, green won,
    red with no glow lost, and any of them flashes while its game is being
    played. App\Support\BowlLights decides every bulb.

    It is INFORMATION, so it renders with no skin too and takes nothing from
    skin.css. It belongs on a dark band. Hidden from assistive tech, so the
    host always says the same fact in words beside it.

    The bulbs are flex children on a wire drawn in percentages, so 46 of them
    fit any width: the string never scrolls and never wraps.
--}}
@props([
    /** @var list<array{id: int, state: string, tbd: bool, live: bool}> from BowlLights::for() */
    'lights',
    /** How far the wire hangs, in pixels. */
    'sag' => 13,
])

@php
    $swags = 4;
    $count = count($lights);

    $wire = 'M0 2';

    for ($i = 0; $i < $swags; $i++) {
        $wire .= sprintf('Q%s %s %s 2', 100 / $swags * ($i + 0.5), 2 + $sag * 2, 100 / $swags * ($i + 1));
    }

    $bulbs = [
        App\Support\BowlLights::PICKED => 'bg-[#ffd166] shadow-[0_0_8px_3px_#ffd16673]',
        App\Support\BowlLights::WON => 'bg-[#4ade80] shadow-[0_0_8px_3px_#4ade8073]',
        App\Support\BowlLights::LOST => 'bg-[#ff6b6b]',
    ];
@endphp

@if ($count > 0)
    <div aria-hidden="true" {{ $attributes->class(['relative']) }} style="height: {{ $sag + 21 }}px" data-bowl-lights>
        <svg viewBox="0 0 100 {{ $sag + 21 }}" preserveAspectRatio="none" focusable="false" class="absolute inset-0 size-full">
            <path d="{{ $wire }}" fill="none" stroke="#33527a" stroke-width="1.2" vector-effect="non-scaling-stroke" />
        </svg>

        <ol class="absolute inset-0 flex">
            @foreach ($lights as $i => $light)
                @php $along = fmod(($i + 0.5) / $count * $swags, 1); @endphp
                <li wire:key="bulb-{{ $light['id'] }}" class="flex min-w-0 flex-1 justify-center" style="padding-top: {{ round(2 + $sag * 4 * $along * (1 - $along), 1) }}px">
                    <i
                        data-light="{{ $light['state'] }}"
                        @class([
                            'block shrink-0 rounded-full transition-[background-color,box-shadow] duration-300',
                            'h-2 w-[5.5px]' => ! $light['tbd'],
                            'h-[5.5px] w-1 opacity-60' => $light['tbd'],
                            'animate-bulb-flash' => $light['live'],
                            $bulbs[$light['state']] ?? 'bg-[#94b2d62e] shadow-[inset_0_0_0_1px_#7f9cc2]',
                        ])
                    ></i>
                </li>
            @endforeach
        </ol>
    </div>
@endif
