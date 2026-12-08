---
paths:
  - 'app/Support/SlateFeasibility.php,app/Support/PickemPulse.php,resources/views/livewire/slate-builder.blade.php,resources/views/components/group-card.blade.php,resources/views/livewire/group.blade.php,resources/views/livewire/pickem-home.blade.php,app/Actions/AutoPublishStandardSlate.php'
---

# Livewire Actions

## SlateFeasibility carries the postseason: every weekly build door closes on one answer
Since 2026-12-07 SlateFeasibility's answer has a `postseason` key (CfbCalendar::postseasonInView(), via SlateFeasibility::postseason()), and it forces `ok` false and `awaitingLines` false. The clubhouse door, the My Picks card, Home's build nudge (PickemPulse), the wizard (refused before firstOrCreate) and AutoPublishStandardSlate (so SpawnPublicContest too) all close on it. Every surface says "No weekly slate in the postseason" (`data-postseason-dark`; clubhouse and wizard add Voice `group.slate.postseason`) and never a "next Saturday". Members see it too, not "the commissioner is on the clock". It does NOT read BOWL_OPEN: the weekly game is dark whether or not the bowl pick'em has opened. A screen calling fromCount() per row asks postseason() ONCE beside its count, never per row. An existing draft keeps its wizard, as it always has. A bowl-kind group is never weekly and is never called dark: the house group's slate has no Saturday, so onCard() misses it and its card reads "waiting" while the bowl slate is open, the way the publish sweep already leaves `kind = bowl` out.
