{{--
    Local-only: the skin's two PICTURES, laid out at their exact size so
    headless Chrome can export them. Mail cannot draw the scene (Gmail strips
    SVG) and a link preview has to be a file, so both are photographs of
    x-skin.scene and never a second drawing.

    Needs CFB_SKIN=holiday and a fresh `npm run build`. Then, from the repo:

      chrome --headless=new --ignore-certificate-errors --hide-scrollbars \
        --force-prefers-reduced-motion --force-color-profile=srgb \
        --force-device-scale-factor=2 --window-size=570,224 \
        --screenshot=public/brand/skin/mail-header.png \
        "https://campusfootball.test/__skin-art?name=mail-header"

      …and `--force-device-scale-factor=1 --window-size=1200,630` with
      `?name=og-bowl` for public/brand/skin/og-bowl.png.

    Light mode on purpose, both of them: mail is light-only, and the mail
    header's snowbank has to be the color of the paper under it.
--}}
@php
    $mail = request('name') !== 'og-bowl';

    // 44 bulbs on a sagging wire, twelve of them lit: the mockup's string.
    $bulbs = 44;
    $swags = 4;
@endphp
<!DOCTYPE html>
<html lang="en" data-skin="{{ App\Support\Skin::HOLIDAY }}">
<head>
    <meta charset="utf-8">
    <title>Skin art</title>
    @fonts
    @vite(['resources/css/app.css'])
    <style>
        html, body { margin: 0; overflow: hidden; scrollbar-gutter: auto; }
        .frame { position: relative; isolation: isolate; overflow: hidden; background: var(--skin-sky-1); color: #fff; }
        .mail { width: 570px; height: 224px; background: var(--skin-midnight); }
        /* The crop starts halfway down the sky, and its first row has to be
           the header band's own color: that is the row above it in the mail.
           The fade is for the floodlights, whose glow reaches past the crop. */
        .mail [data-skin-scene] { --skin-sky-1: var(--skin-midnight); --skin-sky-2: var(--skin-midnight); -webkit-mask-image: linear-gradient(transparent 1px, #000 38px); mask-image: linear-gradient(transparent 1px, #000 38px); }
        .card { width: 1200px; height: 630px; }
        :root[data-skin] .card [data-skin-scene] { --skin-art: 630px; --skin-bank: 41px; --skin-fall: 305px; }
        .card .dark span { color: #f4f8fc; }
        .wire { position: absolute; inset: 0 0 auto; height: 70px; }
        .wire svg { position: absolute; inset: 0; width: 100%; height: 100%; }
        .wire i { position: absolute; width: 11px; height: 16px; margin: 0 0 0 -5px; border-radius: 50%; background: #94b2d62e; box-shadow: inset 0 0 0 2px #7f9cc2; }
        .wire i.lit { background: #ffd166; box-shadow: 0 0 16px 6px #ffd16673; }
    </style>
</head>
<body>
    @if ($mail)
        <div class="frame mail"><x-skin.scene size="hero" /></div>
    @else
        <div class="frame card">
            <x-skin.scene size="hero" />
            <div class="wire">
                <svg viewBox="0 0 100 70" preserveAspectRatio="none"><path d="M0 4Q12.5 56 25 4T50 4Q62.5 56 75 4T100 4" fill="none" stroke="none" /><path d="M0 4Q12.5 56 25 4Q37.5 56 50 4Q62.5 56 75 4Q87.5 56 100 4" fill="none" stroke="#33527a" stroke-width="2" vector-effect="non-scaling-stroke" /></svg>
                @for ($i = 0; $i < $bulbs; $i++)
                    @php $along = fmod(($i + 0.5) / $bulbs * $swags, 1); @endphp
                    <i class="{{ $i < 12 ? 'lit' : '' }}" style="left: {{ round(($i + 0.5) / $bulbs * 100, 3) }}%; top: {{ round(4 + 104 * $along * (1 - $along), 1) }}px"></i>
                @endfor
            </div>
            <div style="position:absolute; left:72px; top:84px; display:flex; flex-direction:column; gap:22px">
                <div class="dark"><x-brand.lockup size="lg" /></div>
                <div>
                    <div style="font-size:92px; font-weight:850; letter-spacing:-.035em; line-height:1">Bowl Pick'em</div>
                    <div style="padding-top:14px; font-size:34px; font-weight:500; color:#d5e3f3">Every bowl. One slate. Pick the winners.</div>
                </div>
            </div>
        </div>
    @endif
</body>
</html>
