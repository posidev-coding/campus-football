---
paths:
  - 'resources/css/skin.css,app/Support/Skin.php,resources/views/components/skin/**,resources/views/components/layouts/**'
---

# Layouts

## The seasonal skin is one attribute and one stylesheet
`CFB_SKIN=holiday` or `winter`; anything else is no skin (`Skin::current()` answers null, there is no default). One `data-skin` on the root of the app and auth layouts, never the admin panel. Everything a skin does is in `resources/css/skin.css`, gated on `[data-skin`: it may re-point colors and draw ornaments (aria-hidden, pointer-events none, never over a control), it may NOT move, resize or reflow anything. Two cascade facts carry it, with no `!important`: the rules are UNLAYERED (so they beat Tailwind's layered utilities) and tokens are re-pointed on `body > :not([data-boot-splash])` (one level in, so they beat `Brand::cssVariables()` on `:root`). Re-point the token, not the element. Leave TeamPalette surfaces, the admin panel, the app icon, the favicon and the boot splash alone. Cranberry lives in the holiday's ornaments only. `phpunit.xml` pins `CFB_SKIN` unset; `SkinTest` fails on any ungated selector.
