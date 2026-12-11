---
paths:
  - resources/views/dev/device.blade.php
---

# Dev

## The device harness's dark flip is caught mid-transition in the automated tab
`/__device?...&dark=1` adds `.dark` after each frame loads, so every `transition-colors` element starts a 150ms fade that the hidden automated tab never finishes painting. A screenshot then shows light borders and invisible text on dark surfaces, which reads as a dark-mode bug and is not one. Before a dark screenshot, inject `*{transition:none!important}` into each frame, or read computed styles instead. Two neighbors of the same trap: scroll a frame with `behavior: 'instant'` (a smooth scroll never arrives), and lazy images below the fold do not load. Same family as "verify the END state, not the animation".
