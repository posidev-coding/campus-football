---
paths:
  - 'resources/views/vendor/mail/**,resources/views/mail/**'
---

# Mail

## Nothing blank between a mail component's tags, and the skin's mail colors are inline
A mail component renders inside a Markdown body, where a blank line ENDS an HTML block. A `@php` line or a Blade comment on its own line between the tags compiles to nothing and leaves that blank line: the anchor below stopped being HTML and a caller's label was parsed as Markdown, so a Bowl Group named `[x](https://…)` became a live link in the invite mail. Compute values ABOVE the first tag. Under a skin the mail takes its colors from `Skin::COLORS` inline (a mail client reads no custom property): header band, paper, button, and body links via a `<style>` block in the layout (`.inner-body a:not(.button)`) that is not printed with no skin, where the mail must stay byte-identical. `SkinTest` renders the button both ways and fails on a blank line.
