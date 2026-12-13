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
 * THE SEASONAL SKIN (bowl-pickem.md slice 10, part 2).
 *
 * `CFB_SKIN` is `holiday` or `winter`. Unset, or any other value, is no skin:
 * the app exactly as it is without one. A skin is ONE attribute on the root
 * element of the app and auth layouts and never the admin panel; everything
 * it does lives in resources/css/skin.css under that attribute.
 *
 * So the proof that "unset changes nothing" has three legs, and each has a
 * test here: the unskinned page carries no `data-skin` of any kind (not the
 * switch, not a handle, not an ornament); the chrome's own tags are the ones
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

dataset('skins', [Skin::HOLIDAY, Skin::WINTER]);

dataset('not a skin', [
    'unset' => [null],
    'blank' => [''],
    'another word' => ['halloween'],
    'the wrong case' => ['Holiday'],
    'a boolean' => [true],
    'padded' => [' winter '],
]);

describe('the switch', function () {
    it('names a skin only for the two values it knows', function (string $skin) {
        config(['cfb.skin' => $skin]);

        expect(Skin::current())->toBe($skin)
            ->and(Skin::color('midnight'))->toBe(Skin::COLORS['midnight']);
    })->with('skins');

    it('reads anything else as no skin', function (mixed $value) {
        config(['cfb.skin' => $value]);

        expect(Skin::current())->toBeNull()
            // Never a fallback color either: a caller writes `?? what it was`.
            ->and(Skin::color('midnight'))->toBeNull()
            ->and(Skin::wears('snowfall'))->toBeFalse();
    })->with('not a skin');

    it('ships with no skin chosen', function () {
        // No default in config: a skin nobody chose is a skin nobody wears.
        expect(file_get_contents(config_path('cfb.php')))->toContain("'skin' => env('CFB_SKIN'),");
    });

    it('gives winter the coat and holiday the Christmas touches on top', function () {
        config(['cfb.skin' => Skin::WINTER]);

        expect(Skin::wears('snowcap'))->toBeTrue()
            ->and(Skin::wears('snowfall'))->toBeTrue()
            ->and(Skin::wears('lights'))->toBeFalse()
            ->and(Skin::wears('sprig'))->toBeFalse();

        config(['cfb.skin' => Skin::HOLIDAY]);

        foreach (array_keys(Skin::ORNAMENTS) as $ornament) {
            expect(Skin::wears($ornament))->toBeTrue();
        }

        expect(Skin::wears('reindeer'))->toBeFalse();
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
            // One substring covers the switch, both chrome handles and every
            // ornament: all of them are spelled `data-skin…`.
            expect(str_contains($html, 'data-skin'))->toBeFalse("{$name} carries a skin attribute with no skin set.");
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

    it('tints the browser chrome to the skin\'s own page, night and snow', function (string $route) {
        config(['cfb.skin' => Skin::WINTER]);

        expect($this->get(route($route))->assertOk()->getContent())
            ->toContain("\$flux.dark ? '".Skin::COLORS['night']."' : '".Skin::COLORS['snow']."'");
    })->with(['home', 'login']);

    it('hangs the snow cap on the header, and says whether the bar has a strip', function (string $skin) {
        config(['cfb.skin' => $skin]);

        // League carries a section strip below `sm`; Home's header is empty there.
        $league = $this->get(route('standings'))->assertOk()->getContent();
        $home = $this->get(route('home'))->assertOk()->getContent();

        expect(skinChrome($league)['header'])->toContain('data-skin-strip="yes"')
            ->and(skinTag($home, SKIN_HEADER_TAG))->toContain('data-skin-strip="no"');

        foreach ([$league, $home] as $html) {
            $header = substr($html, strpos($html, 'data-skin-chrome="header"'));
            $header = substr($header, 0, strpos($header, '</header>'));

            expect(substr_count($header, 'data-skin-ornament="snowcap"'))->toBe(1);
        }
    })->with('skins');

    it('lets snow fall behind the top of Home and the bowl screen, and nowhere else', function (string $skin) {
        config(['cfb.skin' => $skin]);

        expect(substr_count($this->get(route('home'))->assertOk()->getContent(), 'data-skin-ornament="snowfall"'))->toBe(1)
            ->and(substr_count(skinBowlDoor(), 'data-skin-ornament="snowfall"'))->toBe(1)
            ->and($this->get(route('standings'))->assertOk()->getContent())->not->toContain('data-skin-ornament="snowfall"')
            ->and($this->get(route('login'))->assertOk()->getContent())->not->toContain('data-skin-ornament');
    })->with('skins');

    it('strings the lights and sets the sprig for the holiday only', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);
        $holiday = skinBowlDoor();

        expect(substr_count($holiday, 'data-skin-ornament="lights"'))->toBe(1)
            // Beside the Bowl Pick'em heading: right after its text, inside
            // the band's title, with nothing between but Livewire's own markers.
            ->and($holiday)->toMatch('/data-bowl-hero-title>Bowl Pick&#039;em(?:<!--\[if (?:END)?BLOCK\]><!\[endif\]-->|\s)*<span aria-hidden="true" data-skin-ornament="sprig"/')
            ->and(substr_count($holiday, 'data-skin-ornament="sprig"'))->toBe(1);

        config(['cfb.skin' => Skin::WINTER]);
        $winter = $this->get(route('bowl'))->assertOk()->getContent();

        expect($winter)->not->toContain('data-skin-ornament="lights"')
            ->not->toContain('data-skin-ornament="sprig"')
            ->toContain('data-skin-ornament="snowfall"');
    });

    it('hangs the bowl screen\'s ornaments inside the door\'s band, and at the page\'s top once there are tabs', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);

        // The door: the band is the sky, so the snow and the lights are in it.
        $door = skinBowlDoor();
        $band = substr($door, strpos($door, 'data-bowl-hero'));
        $band = substr($band, 0, strpos($band, '</div>'));

        expect(substr_count($band, 'data-skin-ornament="snowfall"'))->toBe(1)
            ->and(substr_count($band, 'data-skin-ornament="lights"'))->toBe(1)
            ->and(substr_count($door, 'data-skin-ornament="snowfall"'))->toBe(1)
            // The band is its own stacking context: a layer at z-index -1 is
            // over its surface and under its words.
            ->and($door)->toMatch('/class="[^"]*\bisolate\b[^"]*"[^>]*data-bowl-hero/');

        // Seated: no band, and the same two ornaments once, above the tabs.
        [$house] = bowlHouse();
        $user = User::factory()->create();
        GroupMember::factory()->create(['group_id' => $house->id, 'user_id' => $user->id]);

        $seated = $this->actingAs($user)->get(route('bowl'))->assertOk()->getContent();

        expect($seated)->not->toContain('data-bowl-hero')
            ->and(substr_count($seated, 'data-skin-ornament="snowfall"'))->toBe(1)
            ->and(substr_count($seated, 'data-skin-ornament="lights"'))->toBe(1)
            ->and(strpos($seated, 'data-skin-ornament="snowfall"'))->toBeLessThan(strpos($seated, 'wire:key="bowl-view-picks"'));
    });

    it('renders every ornament empty and hidden from assistive tech', function () {
        config(['cfb.skin' => Skin::HOLIDAY]);

        $html = skinBowlDoor().$this->get(route('standings'))->assertOk()->getContent();

        preg_match_all('/<span\b[^>]*data-skin-ornament="([a-z]+)"[^>]*>(.*?)<\/span>/s', $html, $ornaments, PREG_SET_ORDER);

        expect(collect($ornaments)->pluck(1)->unique()->sort()->values()->all())
            ->toBe(['lights', 'snowcap', 'snowfall', 'sprig']);

        foreach ($ornaments as [$tag, $name, $inside]) {
            expect($tag)->toContain('aria-hidden="true"')
                ->and(trim($inside))->toBe('', "The {$name} ornament has content.");
        }
    });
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
                expect($rule['at'])->toBe('@keyframes skin-snowfall');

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
            ->toContain('--color-accent: var(--skin-frost);');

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

        // The snow cap is drawn in a data URI, which cannot read a custom
        // property: its fill repeats midnight by hand.
        expect($css)->toContain("fill='%23".ltrim(Skin::COLORS['midnight'], '#')."'");
    });

    it('keeps every color it re-points readable on the surface it put under it', function () {
        // The palette, read from the stylesheet so the figures follow it.
        $snow = Skin::COLORS['snow'];
        $night = Skin::COLORS['night'];
        $midnight = Skin::COLORS['midnight'];
        $evergreen = Skin::COLORS['evergreen'];
        $frost = Skin::COLORS['frost'];
        $gold = Skin::COLORS['gold'];

        [$slate] = skinValues('--skin-slate');
        [$pine] = skinValues('--skin-pine');
        [$sky, $nightSky] = skinValues('--skin-sky');
        [$blue50] = skinValues('--color-blue-50');
        [$blue400] = skinValues('--color-blue-400');
        [$blue700] = skinValues('--color-blue-700');
        [$card] = skinValues('--color-zinc-900');
        [$nightSlate] = skinValues('--color-zinc-500');
        [$onNightAccent] = array_slice(skinValues('--color-accent-foreground'), -1);

        // TYPE: 4.5:1. Each line is a pairing a screen actually draws.
        $type = [
            'the quietest type on the light page' => [$slate, $snow],
            'the quietest type over the sky behind a first row' => [$slate, $sky],
            'the quietest type on a blue tile' => [$slate, $blue50],
            'the quietest type on the night page' => [$nightSlate, $night],
            'the quietest type on a night card' => [$nightSlate, $card],
            'the primary button, light' => ['#ffffff', $frost],
            'the primary button, night' => [$onNightAccent, $blue400],
            'a link on the light page' => [$frost, $snow],
            'a link on the night page' => [$blue400, $night],
            'the header and the band, snow on midnight' => [$snow, $midnight],
            'the band\'s last row, snow on evergreen' => [$snow, $evergreen],
            'quieter type on midnight' => [Skin::COLORS['mist'], $midnight],
            'quieter type on evergreen' => [$pine, $evergreen],
            'gold on midnight' => [$gold, $midnight],
            'gold on evergreen' => [$gold, $evergreen],
            // The you-strip's label: blue-700 at 80% on a blue-50 tile at 60% on the page.
            'the you-strip\'s label' => [
                skinBlend($blue700, skinBlend($blue50, $snow, 0.6), 0.8),
                skinBlend($blue50, $snow, 0.6),
            ],
        ];

        foreach ($type as $what => [$ink, $surface]) {
            expect(skinContrast($ink, $surface))->toBeGreaterThanOrEqual(4.5, "{$what}: {$ink} on {$surface}");
        }

        // The sky wash only ever darkens a light page and lightens a night
        // one, so the page is the best case and the sky's own color the worst.
        expect(skinContrast($slate, $sky))->toBeLessThan(skinContrast($slate, $snow))
            ->and(skinContrast('#9f9fa9', $nightSky))->toBeGreaterThanOrEqual(4.5);
    });

    it('runs one animation, and none under reduced motion', function () {
        $rules = collect(skinRules());

        $animated = $rules->filter(fn (array $rule): bool => (bool) preg_match('/\banimation:\s*+(?!none)/', $rule['body']));
        $stilled = $rules->filter(fn (array $rule): bool => str_contains($rule['body'], 'animation: none'));

        expect($animated)->toHaveCount(1)
            ->and($animated->first()['body'])->toContain('skin-snowfall')
            ->and($rules->filter(fn (array $rule): bool => str_starts_with((string) $rule['at'], '@keyframes'))->pluck('at')->unique()->all())
            ->toBe(['@keyframes skin-snowfall'])
            ->and($stilled)->toHaveCount(1)
            ->and($stilled->first()['at'])->toBe('@media (prefers-reduced-motion: reduce)')
            ->and($stilled->first()['selector'])->toBe($animated->first()['selector']);
    });

    it('dresses the door\'s band as the night sky, and keeps the snow in the sky', function () {
        $all = collect(skinRules());
        $rules = $all->whereNull('at')->keyBy('selector');

        // The band: midnight into evergreen, and gated like everything else.
        // Home's door to the bowl screen is the same surface, by the same rule.
        $band = $rules->first(fn (array $rule): bool => str_contains($rule['selector'], ':root[data-skin] [data-bowl-hero]')
            && str_contains($rule['selector'], ':root[data-skin] [data-bowl-teaser]'));

        expect($band)->not->toBeNull()
            ->and($band['body'])->toContain('var(--skin-midnight)')
            ->toContain('var(--skin-evergreen)');

        // In the band the snow has no wash of its own and is white on the night.
        expect($rules[":root[data-skin] [data-bowl-hero] [data-skin-ornament='snowfall']"]['body'])
            ->toContain('background: none;')
            ->toContain('--skin-flake: rgb(255 255 255 / 0.7);');

        // On a page it stops where the sky does: six rem, masked out from a
        // third of the way down. At thirteen the flakes sat behind the words
        // on a card and read as dust.
        expect($rules[":root[data-skin] [data-skin-ornament='snowfall']"]['body'])
            ->toContain('height: 6rem;')
            ->not->toContain('13rem');

        // At rest the band's snow is above its first line and nowhere under
        // it: a flake hung behind a word for good reads as a stray period.
        $still = $all->where('at', '@media (prefers-reduced-motion: reduce)')
            ->firstWhere('selector', ":root[data-skin] [data-bowl-hero] [data-skin-ornament='snowfall']");

        // Both spellings: the prefixed one alone is not the property.
        expect($still['body'])->toMatch('/(?<![a-z-])mask-image: linear-gradient\(to bottom, #000 1\.75rem, transparent 2\.25rem\);/')
            ->toContain('-webkit-mask-image: linear-gradient(to bottom, #000 1.75rem, transparent 2.25rem);')
            // The band's top padding is those same 2.25rem: the title starts where the snow stops.
            ->and(file_get_contents(resource_path('views/components/bowl-hero.blade.php')))->toContain('pt-9');

        // No flake rests on a tab's label, the wordmark or a wallet chip.
        // In the first 96px none sits between 16px and 140px across (a
        // screen's first words), and none sits where Home puts a member's
        // chips: 228px to 374px across, 16px to 44px down.
        preg_match_all('/circle at (\d+)px (\d+)px/', $rules[":root[data-skin] [data-skin-ornament='snowfall']::before"]['body'], $flakes, PREG_SET_ORDER);

        expect($flakes)->toHaveCount(7);

        foreach ($flakes as [, $x, $y]) {
            $down = (int) $y;

            // Every flake and its twin one tile (240px) to the right.
            foreach ([(int) $x, (int) $x + 240] as $across) {
                expect($down < 96 && $across >= 16 && $across < 140)
                    ->toBeFalse("A flake rests at {$across}px, {$y}px: on a screen's first words.")
                    ->and($down >= 16 && $down <= 44 && $across >= 228 && $across <= 374)
                    ->toBeFalse("A flake rests at {$across}px, {$y}px: on a wallet chip.");
            }
        }

        // The lights and the sprig keep their holiday gate wherever they are
        // restyled: in the band, and at night.
        $christmas = $rules->keys()
            ->filter(fn (string $selector) => preg_match('/lights|sprig/', $selector) === 1)
            ->flatMap(fn (string $selector) => array_map('trim', preg_split('/,(?![^()]*\))/', $selector)));

        expect($christmas->contains(":root[data-skin='holiday'] [data-bowl-hero] [data-skin-ornament='lights']"))->toBeTrue()
            ->and($christmas->contains(":root[data-skin='holiday'] [data-bowl-hero] [data-skin-ornament='sprig']"))->toBeTrue();

        $christmas->each(fn (string $selector) => expect($selector)->toStartWith(":root[data-skin='holiday']"));
    });

    it('takes every ornament out of flow and out of reach', function () {
        $shared = collect(skinRules())->first(fn (array $rule): bool => $rule['selector'] === ':root[data-skin] [data-skin-ornament]');

        expect($shared)->not->toBeNull()
            ->and($shared['body'])->toContain('position: absolute;')
            ->toContain('pointer-events: none;');

        // No ornament is given a width or an offset that could push the
        // page sideways: they pin to both edges or size themselves in em.
        foreach (skinRules() as $rule) {
            if (str_contains($rule['selector'], 'data-skin-ornament')) {
                expect($rule['body'])->not->toMatch('/\b(?:width|min-width):\s*\d+(?:vw|%)/')
                    ->not->toContain('position: fixed');
            }
        }
    });

    it('keeps cranberry to the holiday\'s two ornaments', function () {
        // Red means an error or a lost pick everywhere a reader has to act.
        foreach (skinRules() as $rule) {
            if (preg_match('/%23(?:b3263a|c9324a)/i', $rule['body'])) {
                expect($rule['selector'])->toStartWith(":root[data-skin='holiday'] [data-skin-ornament=");
            }
        }

        expect(file_get_contents(resource_path('css/skin.css')))->toContain('%23b3263a');
    });
});

describe('mail', function () {
    it('dresses the header, the paper and the button to match', function (string $skin) {
        config(['cfb.skin' => $skin]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        $header = skinTag($html, '/<td class="header"[^>]*>/');
        $button = skinTag($html, '/<a [^>]*class="button button-primary"[^>]*>/');

        expect($header)->toContain('background-color: '.Skin::COLORS['midnight'])
            ->toContain('border-bottom: 3px solid '.Skin::COLORS['gold'])
            // The wordmark, legible on the band it now sits on.
            ->and($html)->toContain('color: '.Skin::COLORS['snow'].'; line-height: 1.1;')
            ->toContain('color: '.Skin::COLORS['mist'].'; line-height: 1.1;')
            ->and(skinTag($html, '/<table class="wrapper"[^>]*>/'))->toContain('background-color: '.Skin::COLORS['drift'])
            // Inline, and LAST in the attribute: after the theme's own
            // fill and its four borders, so the skin's color is the one a
            // mail client paints.
            ->and($button)->toEndWith('background-color: '.Skin::COLORS['frost'].'; border-color: '.Skin::COLORS['frost'].';">')
            ->and($html)->not->toContain('<svg');
    })->with('skins');

    it('draws a link in the body in the action color, and leaves the button\'s label white', function (string $skin) {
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
    })->with(['holiday' => [Skin::HOLIDAY], 'winter' => [Skin::WINTER], 'no skin' => [null]]);

    it('is the mail that always shipped with no skin', function (mixed $value) {
        config(['cfb.skin' => $value]);

        $html = (string) (new VerifyEmailNotification)->toMail(User::factory()->unverified()->create())->render();

        expect($html)->toContain('background-color: #f5f2ea')
            ->toContain('background-color: #2563eb')
            // A link in the body is the theme's own blue, and the skin's
            // rule for it is not in the document at all.
            ->toMatch('/<a (?![^>]*class="button)[^>]*href="[^"]*verify-email[^"]*"[^>]*(?<![\w-])color: #2563eb/')
            ->not->toContain('a:not(.button)')
            ->toContain('color: '.Brand::color('ink').'; line-height: 1.1;')
            ->toContain('color: #71717a; line-height: 1.1;');

        foreach (Skin::COLORS as $hex) {
            expect($html)->not->toContain($hex);
        }
    })->with('not a skin');
});
