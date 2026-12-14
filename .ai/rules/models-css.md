---
paths:
  - 'resources/views/components/bowl-card.blade.php,app/Models/Game.php,resources/css/app.css'
---

# Models Css

## A bowl card shows its tier as a banner, never as our tier names
Founder, 2026-12-13. "Main Card" and "Undercard" are names for stored tiers 5 and 6 and never reach a reader, on a card or in ContestMode::ruleLines(). The card's title row says it: gold with the CFP football for tiers 1-4, silver plus "Top 25 team" for tier 5, no banner for tier 6. Satin, not foil: a whole card of metal was rejected as overkill and black as too noisy, so keep the banner close to the card under it. No box or divider round the CFP mark (founder): the metal is nearly white at that end, near-black in dark mode, and deepens to the right. One band of light crosses it and rests (bowl-sheen): a transform only, clipped by ITSELF because a clipped banner would cut the chevron's tap target, and parked outside the box so reduced motion leaves plain metal. The metal lives in app.css (bowl-gold, bowl-silver, bowl-banner, bowl-sheen), NOT skin.css, because it states a fact about the game and must show with no skin on; BowlScreenTest holds its ink, and the graded green and red, to 4.5:1. A pick card prints Game::bowlName() ("CFP Quarterfinal - Goodyear Cotton Bowl"), never games.note; note stays what ESPN sent because BuildBowlSlate reads tiers from it, and Scores and the game page keep the official name.
