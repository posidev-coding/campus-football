---
paths:
  - 'app/Actions/MakeBowlPick.php,app/Support/Bowl.php,app/Actions/BuildBowlSlate.php'
---

# Support Actions

## Bowl entry counting and the bowl builder's limits
Whether a bowl entry counts is decided in one place: Bowl::entryCounts(user, seat, at). A verified user always counts; otherwise only for Bowl::CONFIRMATION_DAYS after the seat's created_at. Never re-derive this in a screen, a standings query or a notification.
BuildBowlSlate refuses (BowlSlateRefused) when the final CFP release (poll cfp, the regular season's last week) is missing. It never falls back to tiering everything Undercard. It writes a line only before kickoff, rewriting it on every run until then and never over a closed one (contests.md, "The bowl line moves until kickoff"), never re-tiers a game that already has picks, and creates the house group only on apply(create: true), which the command passes only with --force. The Celebration Bowl (both teams null) is left off on every run by design.
