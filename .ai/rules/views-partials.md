---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/livewire/bowl-standings.blade.php,app/Livewire/Concerns/PlaysBowl.php,resources/views/components/bowl-card.blade.php,resources/views/partials/bowl-days.blade.php'
---

# Views Partials

## The bowl screen reads the viewer's own picks only, and never decides who counts
A table may say HOW MANY picks somebody has made (BowlBoard's `picks`), never which. `myPicks` is scoped to `auth()->id()` and is the only pick query on the screen, before kickoff and after: another player's pick must never reach the HTML or the Livewire snapshot (BowlScreenTest sweeps both, on `/bowls` and on `/bowls/standings`). Standings rows come from `BowlBoard::listed()` and whether a card takes a tap from `Bowl::entryCounts()`; the view maps those to scalars and counts nothing itself. Picks are written through `MakeBowlPick` only. A game with no line (no book number in `market_spread`, or a favorite that is not one of its two teams) shows no line row and no upset chip, never a zero. A pick'em — `market_spread` 0 with no favorite — IS a line: it states "Pick'em" and carries no chip. The row reads "Line: … · as of" while the line can move and "Closing line: …" once `line_closed_at` is stamped; a TBD game says its teams are not set and never says when, because the app holds no such date.

## Bowl screens poll only while a game can change them, and read the held standings
Picks, Standings and Home wear `wire:poll.30s.visible` on `PlaysBowl::polls()` and nothing else: a game on now, one kicking off within the hour, or a final whose `line_closed_at` is not stamped yet (grading is queued and the upset bonus waits for the close, so stopping at "Final" would leave its bulb unlit). Both are bounded by `Game::isPastGrace()`, so a postponed game cannot poll all season. A poll reads our own tables and never ESPN. Screens read `BowlBoard::listed()` (plain arrays, 30 seconds), never `rows()`, which recounts on every call; whatever puts somebody on a table calls `BowlBoard::forget()` for it. A poll must not move a card under a thumb: `openedAt` and `playedIds` freeze what is filed where for the visit.
