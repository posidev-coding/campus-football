---
paths:
  - 'app/Actions/AutoPublishStandardSlate.php,app/Console/Commands/PublishSlatesCommand.php,app/Support/SlateFeasibility.php,app/Notifications/**'
---

# Notifications

## A Saturday that cannot seat a group's mode sends no notification
Founder's call, 2026-12-07 (CFB-170). When SlateFeasibility says a group's Saturday is thin, the deadline sweep publishes nothing and writes no draft, and members are NOT notified. The clubhouse ("Not enough games this Saturday" / "Waiting on betting lines") and the My Picks card are the whole member-facing surface; the operator sees it on pickem:preflight's `groups` row. Do not add a push, mail or SMS for a blocked Saturday, and do not file one as a finding, without a new founder decision.
