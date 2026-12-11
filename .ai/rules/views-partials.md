---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/components/bowl-card.blade.php,resources/views/partials/bowl-days.blade.php'
---

# Views Partials

## The bowl screen reads the viewer's own picks only, and never decides who counts
`myPicks` is scoped to `auth()->id()` and is the only pick query on the screen, before kickoff and after: another player's pick must never reach the HTML or the Livewire snapshot (BowlScreenTest sweeps both, on all three tabs). Standings rows come from `BowlBoard::rows()` and whether a card takes a tap from `Bowl::entryCounts()`; the view maps those to scalars and counts nothing itself. Picks are written through `MakeBowlPick` only. A game with no frozen line (no favorite among its two teams, or no book number in `market_spread`) shows no line row and no upset chip, never a zero; a TBD game says its teams are not set and never says when, because the app holds no such date.
