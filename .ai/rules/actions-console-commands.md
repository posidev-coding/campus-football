---
paths:
  - 'app/Actions/BuildBowlSlate.php,app/Console/Commands/BowlSlateCommand.php,config/cfb.php'
---

# Actions Console Commands

## The bowl slate's first day: unset means none, a bad value refuses, and it never removes a game
Decided 2026-12-11. config('cfb.bowl_first_day') (BOWL_FIRST_DAY, no default) is a YYYY-MM-DD date that BuildBowlSlate::firstDay() reads once per plan() as the START of that day in config('cfb.timezone'). A game not yet on the slate that kicks off before it is SKIP with a reason naming the day, on the first build and on every scheduled top-up. With a first day set, a game with no kickoff time is left off too: it cannot be placed, so it is never guessed onto the slate.
Only null is "no first day" (every game offered, the behavior before the key existed). Anything else that is not a real, strict Y-m-d date, a blank included, throws BowlSlateRefused and writes nothing. Never read a bad value as "none": a game that reaches the slate is never removed, so that mistake cannot be taken back. phpunit.xml pins the key unset with "(null)" because a blank would be refused.
It only keeps games OFF. A game already on the slate stays (KEEP, and the plan says why it is still there) and its line keeps moving like any other row's. Never make the first day remove or re-tier a row.
Compare instants, never dates: 10pm ET on the 17th is 03:00 UTC on the 18th and is still before the 18th. BowlSlateCommandTest's Eastern test goes red when firstDay() is built in UTC (broken back 2026-12-11); a fixture whose kickoffs sit at midday cannot see that bug. pickem:bowl-slate prints the day and the count it left off on every run that plans, or "No first day set, every game is offered."
