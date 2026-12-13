<?php

namespace App\Support;

/**
 * THE SEASONAL SKIN: the night game (docs/plans/bowl-season-refresh.md).
 *
 * `CFB_SKIN` names it; this class is the ONE place that decides what the
 * value means. `holiday` is the only skin there is. Unset, blank, or any
 * other value is NO skin, and every reader of this class then gets null —
 * never a fallback skin, because a skin nobody chose is a skin the app
 * never wears.
 *
 * What a skin is:
 *
 *  - ONE attribute, `data-skin`, on the root element of the app and auth
 *    layouts. Never on the admin panel, which has its own layout and its own
 *    stylesheet and loads none of this.
 *  - `resources/css/skin.css`, under that attribute: color tokens
 *    re-pointed, the header and the tab bar re-colored, and the few places
 *    that carry a scene given the room for it.
 *  - `x-skin.scene`, the snowy stadium, which renders NOTHING without a
 *    skin, so the unskinned page carries no trace of any of it.
 *
 * It leaves alone TeamPalette surfaces, the admin panel, the app icon, the
 * favicon and the boot splash.
 */
class Skin
{
    public const HOLIDAY = 'holiday';

    /** @var list<string> */
    public const NAMES = [self::HOLIDAY];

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
        // The chrome: the header, the tab bar, and mail's header band.
        'midnight' => '#0b1d3a',
        // Type on the chrome, the light page itself, and mail's paper. The
        // page IS the snow: every scene's snowbank ends in this color.
        'snow' => '#f4f8fc',
        // The page in dark mode, and the snowbank there.
        'night' => '#0a1628',
        // Quieter type on the chrome.
        'mist' => '#a9bdd6',
        // Warm light: the goalpost, and the brand accent.
        'gold' => '#f2b441',
        // The one primary button. White type on it, in both modes.
        'berry' => '#b3142f',
        // A link on a light surface. Never berry: prose does not go red.
        'frost' => '#0b5c96',
        // The group card.
        'pine' => '#14513a',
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

    /**
     * One of the skin's colors, or null with no skin — so a caller writes
     * `Skin::color('midnight') ?? <what it always was>` and can never dress
     * an unskinned page by accident.
     */
    public static function color(string $key): ?string
    {
        return self::current() === null ? null : (self::COLORS[$key] ?? null);
    }

    /**
     * A picture of the scene, for the two places that cannot draw it: mail
     * (Gmail strips SVG) and a link preview. Null with no skin, like a
     * color. Both files are exported from `x-skin.scene` itself; see
     * `resources/views/dev/skin-art.blade.php`.
     */
    public static function image(string $name): ?string
    {
        return self::current() === null ? null : asset("brand/skin/{$name}.png");
    }
}
