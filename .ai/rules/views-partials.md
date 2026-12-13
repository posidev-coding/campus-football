---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/livewire/bowl-standings.blade.php,app/Livewire/Concerns/PlaysBowl.php,resources/views/components/bowl-card.blade.php,resources/views/partials/bowl-days.blade.php'
---

# Views Partials

## The bowl screen reads the viewer's own picks only, and never decides who counts
`myPicks` is scoped to `auth()->id()` and is the only pick query on the screen, before kickoff and after: another player's pick must never reach the HTML or the Livewire snapshot (BowlScreenTest sweeps both, on `/bowl` and on `/bowl/standings`). Standings rows come from `BowlBoard::rows()` and whether a card takes a tap from `Bowl::entryCounts()`; the view maps those to scalars and counts nothing itself. Picks are written through `MakeBowlPick` only. A game with no line (no book number in `market_spread`, or a favorite that is not one of its two teams) shows no line row and no upset chip, never a zero. A pick'em — `market_spread` 0 with no favorite — IS a line: it states "Pick'em" and carries no chip. The row reads "Line: … · as of" while the line can move and "Closing line: …" once `line_closed_at` is stamped; a TBD game says its teams are not set and never says when, because the app holds no such date.
