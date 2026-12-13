<?php

namespace App\Support;

/**
 * THE SEASONAL SKIN (bowl-pickem.md slice 10): a coat the app wears, and
 * nothing more.
 *
 * `CFB_SKIN` names it; this class is the ONE place that decides what the
 * value means. `holiday` and `winter` are skins. Unset, blank, or any other
 * value is NO skin, and every reader of this class then gets null — never a
 * fallback skin, because a skin nobody chose is a skin the app never wears.
 *
 * What a skin is:
 *
 *  - ONE attribute, `data-skin`, on the root element of the app and auth
 *    layouts. Never on the admin panel, which has its own layout and its own
 *    stylesheet and loads none of this.
 *  - Everything else lives in `resources/css/skin.css`, under that
 *    attribute: color tokens re-pointed, the header and the tab bar
 *    re-colored, and the ornaments drawn.
 *  - Ornaments are empty, `aria-hidden` elements (x-skin.ornament) that
 *    exist ONLY while a skin wears them, so the unskinned page carries no
 *    trace of any of it.
 *
 * It moves, resizes and reflows nothing, and it leaves alone TeamPalette
 * surfaces, the admin panel, the app icon, the favicon and the boot splash.
 */
class Skin
{
    public const HOLIDAY = 'holiday';

    public const WINTER = 'winter';

    /** @var list<string> */
    public const NAMES = [self::HOLIDAY, self::WINTER];

    /**
     * Which skins wear which ornament. `winter` is the coat alone; `holiday`
     * is `winter` plus the Christmas touches, so the day after the holiday
     * is a one-word change.
     *
     * @var array<string, list<string>>
     */
    public const ORNAMENTS = [
        // Snow along the header's lower edge.
        'snowcap' => [self::HOLIDAY, self::WINTER],
        // Light snowfall behind the top of Home and the bowl screen.
        'snowfall' => [self::HOLIDAY, self::WINTER],
        // A string of lights across the bowl screen's top.
        'lights' => [self::HOLIDAY],
        // One small evergreen sprig beside the Bowl Pick'em heading.
        'sprig' => [self::HOLIDAY],
    ];

    /**
     * The skin's colors that have to be written OUTSIDE the stylesheet: mail
     * is inlined HTML and cannot read a custom property, and the browser's
     * own chrome takes its tint from a meta tag. Every value here is
     * declared under the same name in `resources/css/skin.css`
     * (`--skin-midnight`, ...), and SkinTest holds the two together — the
     * arrangement Brand::COLORS has with the theme.
     *
     * @var array<string, string>
     */
    public const COLORS = [
        // The header: a clear night sky.
        'midnight' => '#0b1b34',
        // The tab bar, and the chip that says where you are.
        'evergreen' => '#0e3326',
        // Type on the chrome.
        'snow' => '#f6f9fc',
        // Quieter type on midnight.
        'mist' => '#b4c2d6',
        // The accent: warm light.
        'gold' => '#f2b441',
        // The action color on a light surface. Never red (it reads as
        // destructive beside an error) and never green (a won pick).
        'frost' => '#0b6cb0',
        // The page in dark mode.
        'night' => '#070e1a',
        // Mail's paper, where the app has its snow-white page.
        'drift' => '#eef3f8',
    ];

    /**
     * The skin the app is wearing, or null for none.
     *
     * Strict on purpose: `Holiday`, `xmas`, `true` and an empty string are
     * all "no skin". A near miss that quietly dressed the app would be a
     * skin nobody chose.
     */
    public static function current(): ?string
    {
        $skin = config('cfb.skin');

        return is_string($skin) && in_array($skin, self::NAMES, true) ? $skin : null;
    }

    /** Whether the skin being worn carries this ornament. False with no skin. */
    public static function wears(string $ornament): bool
    {
        $skin = self::current();

        return $skin !== null && in_array($skin, self::ORNAMENTS[$ornament] ?? [], true);
    }

    /**
     * One of the skin's colors, or null with no skin — so a caller writes
     * `Skin::color('midnight') ?? <what it always was>` and can never dress
     * an unskinned page by accident.
     */
    public static function color(string $key): ?string
    {
        return self::current() === null ? null : (self::COLORS[$key] ?? null);
    }
}
