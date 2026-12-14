---
paths:
  - 'resources/views/livewire/bowl.blade.php,resources/views/partials/bowl-list.blade.php'
---

# Livewire Views Partials

## The bowl quick filters narrow Coming up only, and every jump link must survive one
Founder, 2026-12-13. All / Playoffs / Top 25 / Snoozers filter the `ahead` zone and nothing else: On now and Played are never filtered, and the running count is every pickable game. The labels are the founder's, Snoozers included (every bowl with no banner); each has a `bowl.view.*` line under the tabs, ONE line for every content rating by the founder's choice: the loud one, with no profanity. Do not split it into registers. `$view` is deliberately NOT #[Url] and resets to 'all' on every visit, because a forgotten filter hides games somebody still has to pick. Read `viewing`, never `view`: it answers 'all' for a value not offered, including a filter whose last game just kicked off. Anything in the bar that scrolls to a card ahead (Next, the tiebreaker link) must set the view back to 'all' when its target is filtered out, or it becomes a button that does nothing.
