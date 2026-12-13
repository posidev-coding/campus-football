---
paths:
  - 'resources/css/skin.css,app/Support/Skin.php,resources/views/components/skin/**,resources/views/components/layouts/**'
---

# Layouts

## The seasonal skin is one attribute and one stylesheet
`CFB_SKIN=holiday`, the one skin there is; anything else (the retired `winter` too) is no skin: `Skin::current()` answers null, there is no default. One `data-skin` on the root of the app and auth layouts, never the admin panel. Everything a skin does is in `resources/css/skin.css`, gated on `[data-skin`: it may re-point colors, draw the scene (`x-skin.scene`: aria-hidden, no pointer, nothing at all without a skin) and make room for it in the places that carry one. It may NOT move or resize anything on a screen that carries none. The page is the snow: only the scene's snowbank, filled with the page's color, may touch the scene's bottom edge. Cut the full-bleed art with `overflow-x: clip`, never `hidden` on the body: that unsticks every sticky bar. Two cascade facts carry it, with no `!important`: the rules are UNLAYERED (so they beat Tailwind's layered utilities) and tokens are re-pointed on `body > :not([data-boot-splash])` (one level in, so they beat `Brand::cssVariables()` on `:root`). Re-point the token, not the element. Flux's accent is the berry button; its accent CONTENT and the blue scale are the link blue, so prose and selected states never go red. Leave weekly pick cards, TeamPalette surfaces, the admin panel, the app icon, the favicon and the boot splash alone; the one exception is the bowl card, whose picked tile is a small snowy night keyed to `data-picked` and takes no room. `phpunit.xml` pins `CFB_SKIN` unset; `SkinTest` fails on any ungated selector.
