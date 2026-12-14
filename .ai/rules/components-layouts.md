---
paths:
  - 'resources/css/skin.css,resources/views/components/layouts/**'
---

# Components Layouts

## iOS copies the bar at the top edge, and blurs the page when there is none
Since iOS 26 an installed app starts BELOW the status bar and `env(safe-area-inset-top)` is 0. iOS fills that strip itself: it carries up the color of a bar pinned to the top edge and drops its blur, or falls back to the body's background-COLOR with a blur over our first 24px. WebKit only takes a bar that is sticky/fixed, 90% of the width, MORE than 10px tall and has no backdrop-filter. So the skin's header stays opaque, unfiltered and at least 12px tall on iOS, and the body's color is midnight with the page painted over it as a background image. Never pad one screen to dodge the blur, and never size anything from the top inset alone. Only a real iPhone can confirm it.
