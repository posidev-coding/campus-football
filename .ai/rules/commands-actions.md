---
paths:
  - 'resources/views/components/bowl-card.blade.php,app/Console/Commands/BowlSlateCommand.php,app/Actions/BuildBowlSlate.php'
---

# Commands Actions

## A bowl surface states the book's number (market_spread), never slate_games.spread
Shipped wrong 2026-12: the bowl card printed `slate_games.spread` as "Line: Team −N". That column is the CONTEST BURDEN from ContestLine::defaultBurden() — a whole-number book line shaded down a half point so a weekly pick cannot push — so a book −7 read −6.5 (11 of the 46 games on the local dev slate, every whole-number line). Bowl picks are straight up and carry no burden: the card, and the `pickem:bowl-slate` plan's Line column, print `market_spread`, magnitude only, with the favorite from favorite_team_id (never the sign).
When `market_spread` is null there is NO line to state — no line row, no number. Never fall back to `spread`. BuildBowlSlate still freezes both columns through ContestLine::seedValues and BowlMode's upset test still reads favorite_team_id only; neither reads the number.
A fixture whose two columns agree (bowlSlate() freezes −6.5 / −6.5) cannot see this bug. Test with a WHOLE-number book line frozen through ContestLine::seedValues, and break it back.
