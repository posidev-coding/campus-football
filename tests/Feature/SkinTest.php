<?php

use App\Models\BrandSetting;
use App\Models\GroupMember;
use App\Models\User;
use App\Notifications\VerifyEmailNotification;
use App\Support\Brand;
use App\Support\Skin;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\View;

/*
 * THE SEASONAL SKIN (bowl-season-refresh.md, checkpoint 1).
 *
 * `CFB_SKIN` is `holiday`. Unset, or any other value, is no skin: the app
 * exactly as it is without one. A skin is ONE attribute on the root
 * element of the app and auth layouts and never the admin panel; everything
 * it does lives in resources/css/skin.css under that attribute.
 *
 * So the proof that "unset changes nothing" has three legs, and each has a
 * test here: the unskinned page carries no `data-skin` of any kind (not the
 * switch, not a handle, not a scene); the chrome's own tags are the ones
 * a skinned page renders minus the skin's attributes; and no rule in the
 * stylesheet can match without the attribute.
 */

/** The opening tag of the first element matching a pattern, whitespace collapsed. */
function skinTag(string $html, string $pattern): string
{
    expect(preg_match($pattern, $html, $found))->toBe(1, "No tag matching {$pattern}.");

    return trim(preg_replace('/\s+/', ' ', $found[0]));
}

/**
 * The layout header's opening tag. Its Alpine attributes hold `=>`, so "up to
 * the next >" stops short; the class list is the tag's last attribute.
 */
const SKIN_HEADER_TAG = '/<header\b(?:(?!<header\b).)*?class="sticky top-0 z-40[^"]*"\s*>/s';

/** The chrome's three tags: the root element, the header and the tab bar. */
function skinChrome(string $html): array
{
    return [
        'root' => skinTag($html, '/<html\b[^>]*>/'),
        'header' => skinTag($html, SKIN_HEADER_TAG),
        'tabs' => skinTag($html, '/<nav\b(?:(?!<nav\b).)*?aria-label="Primary"[^>]*>/s'),
    ];
}

/** A tag with the skin's own attributes taken back off. */
function skinStripped(string $tag): string
{
    return trim(preg_replace('/\s+/', ' ', preg_replace('/\s*data-skin(?:-[a-z]+)?="[^"]*"/', '', $tag)));
}

/** The bowl screen as a guest: the door, with the bowl open. */
function skinBowlDoor(): string
{
    bowlSlate([6]);
    test()->travelTo('2026-12-13 12:00:00');
    config(['cfb.bowl_open' => true]);

    return test()->get(route('bowl'))->assertOk()->getContent();
}

/** skin.css with its comments gone, as [selector, declarations] pairs, @media flattened. */
function skinRules(): array
{
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/skin.css')));

    // One level of nesting is all the file uses: @media { rule } and
    // @keyframes { step }. Lift the inner rules out, tagged with their at-rule.
    $rules = [];

    preg_match_all('/(@[a-z-]+[^{]*)\{((?:[^{}]*\{[^{}]*\})*[^{}]*)\}|([^{}@]+)\{([^{}]*)\}/s', $css, $blocks, PREG_SET_ORDER);

    foreach ($blocks as $block) {
        if (($block[1] ?? '') !== '') {
            preg_match_all('/([^{}]+)\{([^{}]*)\}/s', $block[2], $inner, PREG_SET_ORDER);

            foreach ($inner as $rule) {
                $rules[] = ['at' => trim($block[1]), 'selector' => trim($rule[1]), 'body' => trim($rule[2])];
            }

            continue;
        }

        $rules[] = ['at' => null, 'selector' => trim($block[3]), 'body' => trim($block[4])];
    }

    return $rules;
}

/** A hex color as [r, g, b], 0 to 255. */
function skinRgb(string $hex): array
{
    return array_map('hexdec', str_split(ltrim($hex, '#'), 2));
}

/** `$over` at `$alpha` on top of `$under`, as a hex color. */
function skinBlend(string $over, string $under, float $alpha): string
{
    return '#'.implode('', array_map(
        fn (int $top, int $bottom): string => sprintf('%02x', (int) round($top * $alpha + $bottom * (1 - $alpha))),
        skinRgb($over),
        skinRgb($under),
    ));
}

/** The WCAG contrast ratio between two hex colors. */
function skinContrast(string $one, string $other): float
{
    $luminance = function (string $hex): float {
        [$red, $green, $blue] = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, skinRgb($hex));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    };

    [$light, $dark] = [max($luminance($one), $luminance($other)), min($luminance($one), $luminance($other))];

    return round(($light + 0.05) / ($dark + 0.05), 2);
}

/** Every value skin.css gives a custom property, in the order it gives them. */
function skinValues(string $property): array
{
    $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/skin.css')));

    preg_match_all('/'.preg_quote($property, '/').':\s*(#[0-9a-f]{6});/', $css, $found);

    return $found[1];
}

dataset('skins', Skin::NAMES);

dataset('not a skin', [
    'unset' => [null],
    'blank' => [''],
    'another word' => ['halloween'],
    'the wrong case' => ['Holiday'],
    'a boolean' => [true],
    'padded' => [' holiday '],
    // A skin until Dec 13, 2026: a value left over in an environment is none.
    'the retired one' => ['winter'],
]);

describe('the switch', function () {
    it('names a skin only for the value it knows', function (string $skin) {
        config(['cfb.skin' => $skin]);

        expect(Skin::current())->toBe($skin)
            ->and(Skin::color('midnight'))->toBe(Skin::COLORS['midnight'])
            ->and(Skin::image('og-bowl'))->toBe(asset('brand/skin/og-bowl.png'));
    })->with('skins');

    it('reads anything else as no skin', function (mixed $value) {
        config(['cfb.skin' => $value]);

        expect(Skin::current())->toBeNull()
            // Never a fallback color either: a caller writes `?? what it was`.
            ->and(Skin::color('midnight'))->toBeNull()
            ->and(Skin::image('og-bowl'))->toBeNull();
    })->with('not a skin');

    it('ships with no skin chosen', function () {
        // No default in config: a skin nobody chose is a skin nobody wears.
        expect(file_get_contents(config_path('cfb.php')))->toContain("'skin' => env('CFB_SKIN'),");
    });

});

describe('with no skin', function () {
    it('renders no trace of one on the app layout, the auth layout or the bowl screen', function (mixed $value) {
        config(['cfb.skin' => $value]);

        $pages = [
            'home' => $this->get(route('home'))->assertOk()->getContent(),
            'login' => $this->get(route('login'))->assertOk()->getContent(),
            'bowl' => skinBowlDoor(),
        ];

        foreach ($pages as $name => $html) {
            // One substring covers the switch, every chrome handle and the
            // scene with all its parts: all of them are spelled `data-skin…`.
            expect(str_contains($html, 'data-skin'))->toBeFalse("{$name} carries a skin attribute with no skin set.")
                ->and(str_contains($html, 'brand/skin/'))->toBeFalse("{$name} points at a skin picture with no skin set.");
        }

        expect(skinTag($pages['home'], '/<html\b[^>]*>/'))->toBe('<html lang="en" class="motion-safe:scroll-smooth">')
            ->and(skinTag($pages['login'], '/<html\b[^>]*>/'))->toBe('<html lang="en">');
    })->with('not a skin');

    it('leaves the chrome exactly as a skinned page has it, less the skin\'s own attributes', function (string $skin) {
        // The header and the tab bar are the two things a skin re-colors.
        // Dressed, each carries one handle; take the handles (and the switch)
        // back off and the three tags are the unskinned ones, to the letter.
        $plain = skinChrome($this->get(route('standings'))->assertOk()->getContent());

        config(['cfb.skin' => $skin]);

        $dressed = skinChrome($this->get(route('standings'))->assertOk()->getContent());

        expect($dressed['root'])->toContain('data-skin="'.$skin.'"')
            ->and($dressed['header'])->toContain('data-skin-chrome="header"')
            ->and($dressed['tabs'])->toContain('data-skin-chrome="tabs"');

        foreach ($plain as $part => $tag) {
            expect($tag)->not->toContain('data-skin')
                ->and(skinStripped($dressed[$part]))->toBe($tag, "The skin changed the {$part} tag beyond its own attribute.");
        }

        // And the classes are the ones that shipped: the skin re-colors the
        // bars from the stylesheet, never by swapping a utility.
        expect($plain['header'])->toContain('bg-white/85')->toContain('dark:bg-zinc-950/85')
            ->and($plain['tabs'])->toContain('bg-white/95')->toContain('dark:bg-zinc-950/95');
    })->with('skins');

    it('keeps the browser chrome tinted for the unskinned page', function (string $route) {
        expect($this->get(route($route))->assertOk()->getContent())
            ->toContain("\$flux.dark ? '#09090b' : '#ffffff'");
    })->with(['home', 'login']);
});

describe('wearing a skin', function () {
    it('puts the one attribute on the root of the app and auth layouts', function (string $skin, string $route) {
        config(['cfb.skin' => $skin]);

        $html = $this->get(route($route))->assertOk()->getContent();

        expect(skinTag($html, '/<html\b[^>]*>/'))->toContain('data-skin="'.$skin.'"')
            // On the root and nowhere else: the stylesheet hangs off one place.
            ->and(substr_count($html, 'data-skin="'))->toBe(1);
    })->with('skins')->with(['home', 'standings', 'login', 'register']);

    it('never reaches the admin panel', function (string $skin) {
        config(['cfb.skin' => $skin]);

        $guest = $this->get('/admin/login')->assertOk()->getContent();
        $panel = $this->actingAs(pickemAdmin())->get('/admin')->assertOk()->getContent();

        expect(str_contains($guest, 'data-skin'))->toBeFalse()
            ->and(str_contains($panel, 'data-skin'))->toBeFalse()
            // Nor does the panel's own stylesheet pull the skin in.
            ->and(file_get_contents(resource_path('css/filament/admin/theme.css')))->not->toContain('skin');
    })->with('skins');

    it('tints the browser chrome to the skin\'s bar, which is night in both modes', function (string $route) {
        config(['cfb.skin' => Skin::HOLIDAY]);

        expect($this->get(route($route))->assertOk()->getContent())
            ->toContain("\$flux.dark ? '".Skin::COLORS['midnight']."' : '".Skin::COLORS['midnight']."'");
    })->with(['home', 'login']);

    it('says whether the header has a strip, so snow lies only where there is an edge', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);

        // League carries a section strip below `sm`; Home's header is empty there.
        expect(skinChrome($this->get(route('standings'))->assertOk()->getContent())['header'])->toContain('data-skin-strip="yes"')
            ->and(skinTag($this->get(route('home'))->assertOk()->getContent(), SKIN_HEADER_TAG))->toContain('data-skin-strip="no"');
    });

    it('makes Home\'s brand bar the night bar a phone has no header for', function () {
        $bar = '/<div\b[^>]*class="-mt-5 flex items-center justify-between[^"]*"[^>]*>/';

        $plain = skinTag($this->get(route('home'))->assertOk()->getContent(), $bar);

        config(['cfb.skin' => Skin::HOLIDAY]);

        $dressed = skinTag($this->get(route('home'))->assertOk()->getContent(), $bar);

        expect($dressed)->toContain('data-skin-chrome="brand"')
            ->and(str_replace(' data-skin-chrome="brand"', '', $dressed))->toBe($plain);
    });

    it('draws the field on the bowl door, Home\'s bowl card and the auth screens, and nowhere else', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);

        $scenes = function (string $html): array {
            preg_match_all('/data-skin-scene="([a-z]+)"/', $html, $found);

            return $found[1];
        };

        $door = skinBowlDoor();

        expect($scenes($door))->toBe(['hero'])
            // `skinBowlDoor()` opened the bowl, so Home has its card.
            ->and($scenes($this->get(route('home'))->assertOk()->getContent()))->toBe(['strip'])
            ->and($scenes($this->get(route('login'))->assertOk()->getContent()))->toBe(['strip'])
            ->and($scenes($this->get(route('register'))->assertOk()->getContent()))->toBe(['strip'])
            ->and($scenes($this->get(route('standings'))->assertOk()->getContent()))->toBe([])
            // In the band, which is its own stacking context: a layer at
            // z-index -1 is over its surface and under its words.
            ->and($door)->toMatch('/class="[^"]*\bisolate\b[^"]*"[^>]*data-bowl-hero>\s*(?:<!--.*?-->\s*)*<div aria-hidden="true" data-skin-scene="hero"/s');

        // Seated: the low strip, under each screen's name.
        [$house] = bowlHouse();
        $user = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

        expect($scenes($this->actingAs($user)->get(route('bowl'))->assertOk()->getContent()))->toBe(['strip'])
            ->and($scenes($this->get(route('bowl.standings'))->assertOk()->getContent()))->toBe(['strip']);
    });

    it('leaves nothing of the old ornaments on a page', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);

        expect(skinBowlDoor().$this->get(route('home'))->getContent().$this->get(route('standings'))->getContent())
            ->not->toContain('data-skin-ornament');
    });

    it('unfurls a bowl link as the field, and as the brand card with no skin', function () {
        $image = fn (string $html): string => skinTag($html, '/<meta property="og:image" [^>]*>/');

        $plain = skinBowlDoor();

        expect($image($plain))->toBe('<meta property="og:image" content="'.Brand::asset('og-image').'">');

        config(['cfb.skin' => Skin::HOLIDAY]);

        $card = '<meta property="og:image" content="'.asset('brand/skin/og-bowl.png').'">';

        expect($image($this->get(route('bowl'))->assertOk()->getContent()))->toBe($card)
            // The link a Bowl Group texts around, live code or dead.
            ->and($image($this->get(route('bowl.group', ['code' => 'NOSUCH1']))->assertOk()->getContent()))->toBe($card);

        // One test is one container; a new request starts with a new card.
        app()->forgetScopedInstances();

        // Home is a bowl screen while it is open, so its link says so too.
        expect($image($this->get(route('home'))->assertOk()->getContent()))->toBe($card);

        app()->forgetScopedInstances();

        // Only the bowl's links: the rest of the app keeps its own.
        expect($image($this->get(route('standings'))->assertOk()->getContent()))->toContain(Brand::asset('og-image'));
    });

    it('meets the mail\'s own colors at both edges of its picture', function () {
        // The wordmark's band is the row above it and the paper the row
        // below: one stray pixel of lamp glow up there draws a seam.
        $picture = imagecreatefrompng(public_path('brand/skin/mail-header.png'));

        foreach ([0 => Skin::COLORS['midnight'], imagesy($picture) - 1 => Skin::COLORS['snow']] as $row => $hex) {
            $colors = [];

            for ($x = 0; $x < imagesx($picture); $x++) {
                $colors[sprintf('#%06x', imagecolorat($picture, $x, $row) & 0xFFFFFF)] = true;
            }

            expect(array_keys($colors))->toBe([$hex], "Row {$row} of the mail picture.");
        }
    });

    it('ships its two pictures at the size their readers expect', function () {
        // 1200x630 is what the head partial promises every unfurler.
        expect(array_slice(getimagesize(public_path('brand/skin/og-bowl.png')), 0, 2))->toBe([1200, 630])
            // Twice the mail's 570px body.
            ->and(getimagesize(public_path('brand/skin/mail-header.png'))[0])->toBe(1140);
    });
});

describe('the scene', function () {
    it('renders nothing at all with no skin', function (mixed $value) {
        config(['cfb.skin' => $value]);

        expect(trim(Blade::render('<x-skin.scene size="hero" /><x-skin.scene size="strip" />')))->toBe('');
    })->with('not a skin');

    it('is hidden from assistive tech, holds no words and draws the same sky every time', function (string $size) {
        config(['cfb.skin' => Skin::HOLIDAY]);

        $scene = Blade::render('<x-skin.scene :size="$size" />', ['size' => $size]);

        expect(trim($scene))->toStartWith('<div aria-hidden="true" data-skin-scene="'.$size.'"')
            ->and(trim(strip_tags($scene)))->toBe('')
            ->and(substr_count($scene, '<svg'))->toBe(substr_count($scene, 'focusable="false"'))
            // A Livewire morph compares this with the last render.
            ->and(Blade::render('<x-skin.scene :size="$size" />', ['size' => $size]))->toBe($scene);
    })->with(['hero', 'strip']);

    it('lets only the snowbank touch the bottom edge', function (string $size, int $height) {
        // Anything else down there shows as a hairline of sky between the
        // bank and the page, and the page is the snow.
        config(['cfb.skin' => Skin::HOLIDAY]);

        $scene = Blade::render('<x-skin.scene :size="$size" />', ['size' => $size]);

        expect($scene)->toContain("viewBox=\"0 0 1440 {$height}\"")
            ->toMatch('/<path data-skin-bank d="[^"]*V'.($height + 1).'H0Z" fill="var\(--skin-page\)"/')
            // The sky stops behind the bank, and so does the far drift.
            ->toContain('<rect width="1440" height="'.($height - 24).'" fill="url(#skin-sky-'.$size.')"')
            ->toMatch('/V'.($height - 10).'H0Z" fill="var\(--skin-far\)"/');

        // The bank is drawn over every pine, and each pine stands above the edge.
        preg_match_all('/<use href="#skin-pine-[a-z]+" transform="translate\([\d.]+ ([\d.]+)\) scale\(([\d.]+)\)"/', $scene, $pines, PREG_SET_ORDER);

        expect($pines)->not->toBeEmpty()
            ->and(strrpos($scene, '#skin-pine-'))->toBeLessThan(strpos($scene, 'data-skin-bank'));

        foreach ($pines as [, $foot, $scale]) {
            expect((float) $foot + 2 * (float) $scale)->toBeLessThan($height);
        }
    })->with([['hero', 372], ['strip', 150]]);
});

describe('the stylesheet', function () {
    it('is imported by the app stylesheet and by nothing the admin panel loads', function () {
        expect(file_get_contents(resource_path('css/app.css')))->toContain("@import './skin.css';");
    });

    it('cannot match a thing without the attribute', function () {
        $rules = skinRules();

        expect($rules)->not->toBeEmpty();

        foreach ($rules as $rule) {
            if (str_starts_with((string) $rule['at'], '@keyframes')) {
                // A keyframe step is not a selector; the animation is only
                // ever named by a gated rule, and its name is the skin's own.
                expect($rule['at'])->toBeIn(['@keyframes skin-snowfall', '@keyframes skin-flurry', '@keyframes skin-bulb-on']);

                continue;
            }

            // Split the list on its own commas, not the ones inside :is().
            foreach (preg_split('/,(?![^()]*\))/', $rule['selector']) as $selector) {
                expect(trim($selector))->toStartWith(':root[data-skin', "An ungated selector: {$selector}");
            }
        }
    });

    it('wins by specificity and scope, never by !important and never from a layer', function () {
        $css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(resource_path('css/skin.css')));

        expect($css)->not->toContain('!important')
            // Unlayered is what lets it out-rank a utility class at all.
            ->not->toContain('@layer');
    });

    it('re-points the accent where a retinted brand cannot reach it', function () {
        // An admin's retint is a `:root{…}` block in the head. The skin's
        // own gold is declared one level in, on the body's children, by a
        // selector that out-ranks `:root` — and skips the boot splash.
        BrandSetting::current()->update(['color_lager' => '#ff8200']);

        expect(Brand::cssVariables())->toBe(':root{--color-brand-lager:#ff8200}');

        $accent = collect(skinRules())->first(fn (array $rule): bool => str_contains($rule['body'], '--color-brand-lager:'));

        expect($accent)->not->toBeNull()
            ->and($accent['selector'])->toBe(':root[data-skin] body > :not([data-boot-splash])')
            ->and($accent['body'])->toContain('--color-brand-lager: var(--skin-gold);')
            // The one button is berry; a link, which reads the accent's
            // CONTENT, is never red.
            ->toContain('--color-accent: var(--skin-berry);')
            ->toContain('--color-accent-content: var(--skin-frost);');

        // The retint still renders, untouched: the skin wins in the cascade
        // while it is set and hands the color straight back when it is not.
        config(['cfb.skin' => Skin::HOLIDAY]);

        expect($this->get(route('home'))->assertOk()->getContent())
            ->toContain('<style>:root{--color-brand-lager:#ff8200}</style>');
    });

    it('agrees with Skin::COLORS about the palette', function () {
        // Two copies of eight values: one here for mail and the meta tag,
        // one in the stylesheet. They have to be the same colors.
        $css = file_get_contents(resource_path('css/skin.css'));

        foreach (Skin::COLORS as $name => $hex) {
            expect($css)->toContain("--skin-{$name}: {$hex};");
        }
    });

    it('keeps every color it re-points readable on the surface it put under it', function () {
        // The palette, read from the stylesheet so the figures follow it.
        [
            'snow' => $snow, 'night' => $night, 'midnight' => $midnight, 'mist' => $mist,
            'gold' => $gold, 'berry' => $berry, 'frost' => $frost, 'pine' => $pine,
        ] = Skin::COLORS;

        [$lit] = skinValues('--skin-lit');
        [$skyTop] = skinValues('--skin-sky-1');
        [$skyLow] = skinValues('--skin-sky-2');
        [$cold100] = skinValues('--skin-cold-100');
        [$cold300] = skinValues('--skin-cold-300');
        [$cold400] = skinValues('--skin-cold-400');
        [$cold500] = skinValues('--skin-cold-500');
        [$cold600] = skinValues('--skin-cold-600');
        [$meLight, $meNight] = skinValues('--skin-me');
        [$onPine] = skinValues('--skin-on-pine');
        [$onGold] = skinValues('--skin-on-gold');
        [$foilDeep] = skinValues('--skin-foil-3');
        [$blue50] = skinValues('--color-blue-50');
        [$blue400] = skinValues('--color-blue-400');
        [$blue700] = skinValues('--color-blue-700');
        [$nightCard] = skinValues('--color-zinc-900');
        [$nightChip] = skinValues('--color-zinc-800');
        [$barQuiet, $nightQuiet] = skinValues('--color-zinc-400');
        [$nightQuietest] = skinValues('--color-zinc-500');
        $onNightControl = last(skinValues('--color-accent-foreground'));

        // What the floodlights do to the sky behind the last line of the
        // band: its own second color, with the glow at the strength it has
        // 46 units from the near lamp.
        $glow = skinBlend('#ffe4a0', $skyLow, 0.14);

        // TYPE: 4.5:1. Each line is a pairing a screen actually draws.
        $type = [
            'quiet type on the snow' => [$cold500, $snow],
            'quiet type on a chip' => [$cold500, $cold100],
            'the quietest type on the snow' => [$cold400, $snow],
            'the quietest type on a chip' => [$cold400, $cold100],
            'quiet type on a blue tile' => [$cold500, $blue50],
            'quiet type on the night page' => [$nightQuiet, $night],
            'quiet type on a night chip' => [$nightQuiet, $nightChip],
            'the quietest type on a night card' => [$nightQuietest, $nightCard],
            'the berry button, in both modes' => ['#ffffff', $berry],
            'a link on the snow' => [$frost, $snow],
            'a link on a blue tile' => [$frost, $blue50],
            'a link on the night page' => [$blue400, $night],
            'a link on a night card' => [$blue400, $nightCard],
            'the mark on a lit control, light' => ['#ffffff', $frost],
            'the mark on a lit control, night' => [$onNightControl, $blue400],
            'the bar, snow on midnight' => [$snow, $midnight],
            'the bar, quiet type on midnight' => [$mist, $midnight],
            // Tailwind's own red-300, which no skin re-points: it sits on the pick list's bar.
            'the live games on the pick list\'s bar' => ['#ffa2a2', $midnight],
            'the light bar\'s quietest type' => [$barQuiet, $midnight],
            'where you are, lit on midnight' => [$lit, $midnight],
            'where you are, lit over a scene' => [$lit, $skyTop],
            'white on the pine card' => ['#ffffff', $pine],
            'quiet type on the pine card' => [$onPine, $pine],
            'the group name\'s placeholder on the pine card, night' => [$onPine, skinBlend('#ffffff', $pine, 0.1)],
            'the gold button on the pine card' => [$onGold, $gold],
            // The darkest the Challenge's foil gets, in either mode.
            'the gold card\'s type on its shaded foil' => [$onGold, $foilDeep],
            'the reader\'s row, light' => [$night, $meLight],
            'the reader\'s quiet type, light' => [$cold600, $meLight],
            'the reader\'s row, night' => [$snow, $meNight],
            'the reader\'s quiet type, night' => [$cold300, $meNight],
            'the bar\'s title and tally, as low in the sky as they come' => ['#ffffff', $skyLow],
            'the band\'s title at the top of the sky' => ['#ffffff', $skyTop],
            'the band\'s pitch at the bottom of its words' => [$cold300, $skyLow],
            'the band\'s eyebrow at the bottom of its words' => [$gold, $skyLow],
            // The pills: zinc-100 on white at a tenth, over the glow.
            'a fact beside the floodlights' => [$cold100, skinBlend('#ffffff', $glow, 0.1)],
            // The you-strip's label: blue-700 at 80% on a blue-50 tile at 60% on the page.
            'the you-strip\'s label' => [
                skinBlend($blue700, skinBlend($blue50, $snow, 0.6), 0.8),
                skinBlend($blue50, $snow, 0.6),
            ],
        ];

        foreach ($type as $what => [$ink, $surface]) {
            expect(skinContrast($ink, $surface))->toBeGreaterThanOrEqual(4.5, "{$what}: {$ink} on {$surface}");
        }
    });

    it('animates the falling snow and the launch curtain, and nothing under reduced motion', function () {
        $rules = collect(skinRules());

        $animated = $rules->filter(fn (array $rule): bool => (bool) preg_match('/\banimation:\s*+(?!none)/', $rule['body']));
        // A list of selectors is indented deeper inside the media query.
        $flat = fn (string $selector): string => preg_replace('/\s+/', ' ', $selector);
        $stilled = $rules->filter(fn (array $rule): bool => str_contains($rule['body'], 'animation: none'));

        expect($animated)->toHaveCount(3)
            ->and($animated->values()[0]['body'])->toContain('skin-snowfall')
            ->and($animated->values()[1]['body'])->toContain('skin-flurry')
            ->and($animated->last()['body'])->toContain('skin-bulb-on')
            ->and($animated->last()['selector'])->toBe(':root[data-skin] [data-boot-bulb]')
            ->and($rules->filter(fn (array $rule): bool => str_starts_with((string) $rule['at'], '@keyframes'))->pluck('at')->unique()->all())
            ->toBe(['@keyframes skin-snowfall', '@keyframes skin-flurry', '@keyframes skin-bulb-on'])
            ->and($stilled->pluck('at')->unique()->all())->toBe(['@media (prefers-reduced-motion: reduce)'])
            ->and($stilled->pluck('selector')->map($flat)->values()->all())->toBe($animated->pluck('selector')->map($flat)->values()->all());
    });

    it('lets snow fall only between the words and the snowbank', function () {
        $rules = collect(skinRules())->whereNull('at')->keyBy('selector');

        // The snow's box ends on the bank, and it clips: no flake can leave
        // it, falling or hung where reduced motion leaves it. One beside a
        // word reads as a stray period.
        expect($rules[':root[data-skin] [data-skin-snowfall]']['body'])
            ->toContain('bottom: var(--skin-bank);')
            ->toContain('height: var(--skin-fall);')
            ->toContain('overflow: hidden;');

        // And its host's words stop above it: each pads its bottom by at
        // least the bank and the fall together, at a phone's width and at
        // the widths past 1440px where the drawing grows with the window.
        $room = fn (string $selector, string $property): array => preg_match(
            '/(?<![\w-])'.preg_quote($property, '/').':[^;]*?max\((\d+)px, ([\d.]+)(?:cqw|vw)\)/',
            $rules[$selector]['body'],
            $found,
        ) === 1 ? [(float) $found[1], (float) $found[2]] : throw new RuntimeException("No {$property} in {$selector}.");

        $hero = ':root[data-skin] [data-skin-scene]';

        foreach ([0, 1] as $unit) {
            expect($room($hero, '--skin-bank')[$unit] + $room($hero, '--skin-fall')[$unit])
                ->toBeLessThanOrEqual($room(':root[data-skin] [data-bowl-hero]', 'padding')[$unit] + 0.001);
        }

        // Home's own top, the whole field and a guest's low strip.
        $strip = ':root[data-skin] [data-skin-scene=\'strip\']';

        foreach ([0, 1] as $unit) {
            expect($room($hero, '--skin-bank')[$unit] + $room($hero, '--skin-fall')[$unit])
                ->toBeLessThanOrEqual($room(':root[data-skin] [data-bowl-scene]', 'padding')[$unit] + 0.001)
                ->and($room($hero, '--skin-bank')[$unit] + $room($strip, '--skin-fall')[$unit])
                ->toBeLessThanOrEqual($room(':root[data-skin] [data-bowl-scene=\'strip\']', 'padding-bottom')[$unit] + 0.001)
                // The strip of field under the pick list's sticky bar.
                ->and($room($hero, '--skin-bank')[$unit] + $room($strip, '--skin-fall')[$unit])
                ->toBeLessThanOrEqual($room(':root[data-skin] [data-bowl-strip]', 'padding-bottom')[$unit] + 0.001);
        }
    });

    it('lets snow fall on a picked bowl tile, keyed to the pick and never on its words', function () {
        $rules = collect(skinRules())->whereNull('at')->filter(fn (array $rule): bool => str_contains($rule['selector'], 'data-picked'));
        $room = ':root[data-skin] [data-picked=\'true\'] > [data-bowl-flakes]';

        // `data-picked` is the one owner of the picked look: no class, and
        // nothing on a tile that is not picked.
        expect($rules->pluck('selector')->all())->toBe([
            ':root[data-skin] [data-bowl-side][data-picked=\'true\']::after',
            $room,
            "{$room}::before,\n{$room}::after",
            "{$room}::after",
        ]);

        [$drift, $flakes, $sheets] = $rules->pluck('body')->all();

        // The drift is paint behind the words, out of flow and out of the
        // tap's way. The flakes fall in the room the words leave, cut to it
        // and behind the drift, so none can reach a word on its way down.
        expect($drift)->toContain('position: absolute;')
            ->toContain('z-index: -1;')
            ->toContain('pointer-events: none;')
            ->not->toContain('animation')
            ->and($flakes)->toContain('overflow: hidden;')
            ->toContain('z-index: -1;')
            ->toContain('mask-image:');

        // Each sheet starts one copy of itself above the tile and travels
        // exactly that copy. Any other distance and the snow jumps.
        $fall = collect(skinRules())->firstWhere('at', '@keyframes skin-flurry')['body'];

        expect(preg_match('/inset: -(\d+)px 0 0;/', $sheets, $start))->toBe(1)
            ->and($fall)->toBe("transform: translateY({$start[1]}px);")
            ->and($rules->pluck('body')->implode(' '))->toMatch("/100% 0 \\/ \d+px {$start[1]}px;.*100% 0 \\/ \d+px {$start[1]}px;/s");
    });

    it('takes the scene and the snowbank out of flow and out of reach', function () {
        $rules = collect(skinRules())->whereNull('at');

        $scene = $rules->firstWhere('selector', ':root[data-skin] [data-skin-scene]');
        $bank = $rules->first(fn (array $rule): bool => str_contains($rule['selector'], "[data-skin-chrome='header']::after")
            && str_contains($rule['body'], 'position: absolute;'));

        foreach ([$scene, $bank] as $rule) {
            expect($rule)->not->toBeNull()
                ->and($rule['body'])->toContain('position: absolute;')
                ->toContain('z-index: -1;')
                ->toContain('pointer-events: none;');
        }
    });

    it('gives iOS a bar whose color it can carry behind the clock', function () {
        /*
         * An installed app on iOS 26 starts below the status bar, and iOS
         * fills that strip. It copies a bar pinned to the top edge and drops
         * its blur, but only a solid one with no filter and MORE than 10px
         * tall. Ours was 0px, so the strip came out pale over a night sky.
         */
        $bar = ":root[data-skin] [data-skin-chrome='header']";
        $rules = collect(skinRules())->where('selector', $bar);

        expect($rules->pluck('body')->implode(' '))->toContain('backdrop-filter: none;')
            ->and((string) file_get_contents(resource_path('css/skin.css')))
            ->toMatch('/@supports \(-webkit-touch-callout: none\) \{\s*@media \(width < 40rem\) \{\s*:root\[data-skin\] \[data-skin-chrome=\'header\'\] \{\s*padding-top: max\(env\(safe-area-inset-top\), 0\.75rem\);/');

        // Without a bar it uses the body's background COLOR, never its image.
        expect(collect(skinRules())->where('selector', ':root[data-skin] body')->pluck('body')->implode(' '))
            ->toContain('background: var(--skin-midnight) linear-gradient(var(--skin-page), var(--skin-page));');
    });

    it('cuts what bleeds past the window, and never makes the body a scroll container', function () {
        // `overflow-x: hidden` on the body computes its other axis to `auto`,
        // and every sticky bar in the app stops sticking.
        $css = collect(skinRules())->pluck('body')->implode("\n");

        expect($css)->toContain('overflow-x: clip;')
            ->not->toContain('overflow-x: hidden');
    });
});

describe('mail', function () {
    it('dresses the header, the paper and the button to match', function (string $skin) {
        config(['cfb.skin' => $skin]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        $header = skinTag($html, '/<td class="header"[^>]*>/');
        $button = skinTag($html, '/<a [^>]*class="button button-primary"[^>]*>/');

        $night = skinTag($html, '/<table class="night"[^>]*>/');

        expect($header)->toContain('padding: 0')
            // As wide as the body under it, so the field meets the card.
            ->and($night)->toContain('width="570"')
            ->toContain('background-color: '.Skin::COLORS['midnight'])
            // A picture, never an SVG: Gmail strips those. It says nothing,
            // so it has an empty alt rather than none.
            ->and(skinTag($html, '/<img src="[^"]*brand\/skin\/mail-header\.png"[^>]*>/'))->toContain('alt=""')
            // The wordmark, legible on the band it now sits on.
            ->and($html)->toContain('color: '.Skin::COLORS['snow'].'; line-height: 1.1;')
            ->toContain('color: '.Skin::COLORS['mist'].'; line-height: 1.1;')
            ->and(skinTag($html, '/<table class="wrapper"[^>]*>/'))->toContain('background-color: '.Skin::COLORS['snow'])
            // Inline, and LAST in the attribute: after the theme's own
            // fill and its four borders, so the skin's color is the one a
            // mail client paints.
            ->and($button)->toEndWith('background-color: '.Skin::COLORS['berry'].'; border-color: '.Skin::COLORS['berry'].';">')
            ->and($html)->not->toContain('<svg');
    })->with('skins');

    it('draws a link in the body in the link blue, and leaves the button\'s label white', function (string $skin) {
        config(['cfb.skin' => $skin]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        // The URL written out under the button: an anchor that is not one.
        $link = skinTag($html, '/<a (?![^>]*class="button)[^>]*href="[^"]*verify-email[^"]*"[^>]*>/');
        $button = skinTag($html, '/<a [^>]*class="button button-primary"[^>]*>/');

        // `color:` on its own, not the tail of background-color or border-color.
        expect($link)->toMatch('/(?<![\w-])color: '.Skin::COLORS['frost'].'/')
            ->and($button)->toMatch('/(?<![\w-])color: #fff/')
            ->not->toMatch('/(?<![\w-])color: '.Skin::COLORS['frost'].'/')
            // The header's and the footer's links are not the body's.
            ->and(skinTag($html, '/<td class="header"[^>]*>/'))->not->toMatch('/(?<![\w-])color: '.Skin::COLORS['frost'].'/');
    })->with('skins');

    it('centers a button label long enough to wrap', function (mixed $skin) {
        config(['cfb.skin' => $skin]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        expect(skinTag($html, '/<a [^>]*class="button button-primary"[^>]*>/'))->toContain('text-align: center');
    })->with(['holiday' => [Skin::HOLIDAY], 'no skin' => [null]]);

    it('keeps the button one HTML block, where Markdown cannot read its label', function (mixed $skin) {
        // The button renders inside the message body, which Markdown parses,
        // and a blank line ends an HTML block. A comment or a directive on a
        // line of its own between the button's tags leaves one — and then a
        // caller's label (a Bowl Group's name) is read as Markdown and
        // `[x](https://…)` becomes a live link. The skin's color is computed
        // above the table for exactly this reason.
        config(['cfb.skin' => $skin]);
        View::replaceNamespace('mail', [resource_path('views/vendor/mail/html')]);

        $button = Blade::render('<x-mail::button url="https://example.test/in">[x](https://evil.example)</x-mail::button>');

        expect(trim($button))->not->toMatch('/\n[ \t]*\n/')
            ->and((string) Markdown::parse($button))->not->toContain('href="https://evil.example"')
            ->toContain('[x](https://evil.example)</a>');
    })->with(['holiday' => [Skin::HOLIDAY], 'no skin' => [null]]);

    it('is the mail that always shipped with no skin', function (mixed $value) {
        config(['cfb.skin' => $value]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        expect($html)->toContain('background-color: #f5f2ea')
            ->toContain('background-color: #2563eb')
            // A link in the body is the theme's own blue, and the skin's
            // rule for it is not in the document at all.
            ->toMatch('/<a (?![^>]*class="button)[^>]*href="[^"]*verify-email[^"]*"[^>]*(?<![\w-])color: #2563eb/')
            ->not->toContain('a:not(.button)')
            ->not->toContain('class="night"')
            ->not->toContain('brand/skin/')
            ->toContain('color: '.Brand::color('ink').'; line-height: 1.1;')
            ->toContain('color: #71717a; line-height: 1.1;');

        foreach (Skin::COLORS as $hex) {
            expect($html)->not->toContain($hex);
        }
    })->with('not a skin');
});
