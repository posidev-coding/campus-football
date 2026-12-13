---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/components/bowl-hero.blade.php,resources/views/components/pickem-teaser.blade.php,resources/views/livewire/home.blade.php'
---

# Components Views Components Views Livewire

## The bowl band tops a screen with no tabs, and the skin's ornaments hang inside it
`x-bowl-hero` is the top of the four bowl states that have no tabs: not open yet, no house, the house's door, a Bowl Group's door (group name as title, "Bowl Pick'em" as eyebrow). A seated reader gets `x-bowl-bar` (one row of the same night, with the screen's name) and NO band. The band's title is a `<p>`, never a heading: the screen's h1 stays sr-only, and whichever line repeats it is aria-hidden. Its fact pills come from the slate (game count, first and last kickoff in `cfb.timezone`); an empty slate draws none, never an invented one. Under a skin the snowfall and lights render INSIDE the band on those states, and at the page's top only when tabbed (`$tabbed`): snow over a white form reads as dust. Home's bowl door (`[data-bowl-teaser]`) wears the same surface and renders FIRST on Home while `Bowl::isOpen()`; closed, the teaser is the dashed row in the picks slot.
