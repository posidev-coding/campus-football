---
paths:
  - 'app/Models/Pick.php,app/Services/Contests/PickGrader.php,app/Support/ActivityRollup.php'
---

# Contests Support

## picks.updated_at is the player's clock; a grade never moves it
The activity rollup (user_days, so every actives, adoption and retention number), LiveState's late_share and AnalyticsCatalog::pickTiming() all read picks.updated_at as the moment a person made or changed a pick. PickGrader used to save() over it, so one scoring drive made everybody with a pick on the game a daily active (CFB-162, 2026-12-13).
Any write to picks that is not the player's own (grading, a repair, a backfill) goes through Pick::withoutTimestamps(). A bulk Pick::query()->update() stamps updated_at too. GradedPickActivityTest reds on a break-back.
