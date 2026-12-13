---
paths:
  - 'resources/views/livewire/auth/**,resources/views/sign-in-link.blade.php,resources/views/components/layouts/auth.blade.php,resources/views/components/bowl-card.blade.php,resources/views/components/plate.blade.php,resources/views/components/filter-menu.blade.php'
---

# Components Views Components

## A front door is 44/48px, and a small mark grows its target with ::after
Flux draws inputs and buttons at 40px. On a screen a stranger meets first (the bowl door, the page a mailed link opens, sign-in, register, Home's one call-to-action): fields get `class:input="min-h-11"` (a plain `class` on `flux:input` lands on its wrapper, not the field), the ONE primary action `min-h-12 text-base`, a second way in `min-h-11`. A small mark (a chevron link, an X, "Resend", Back, the plate's tabs) keeps its drawn size and extends its hit area instead: `relative after:absolute after:-inset-…`, sized to the gap around it so the grown target never covers a neighbor's. Nothing moves. A hit-area sweep has to measure the `::after` too or it reports the mark's own box. Each of these has a test that fails at the default size.
