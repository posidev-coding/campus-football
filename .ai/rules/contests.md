---
paths:
  - 'app/Services/Contests/**'
---

# Contests

## game_odds.spread is the HOME handicap — never read its sign as the favorite's
Verified against live 2026 lines: ESPN's scoreboard spread is home-relative — negative when home is favored, POSITIVE when the road team is (Navy at Army stored +2.5 with details "NAVY -2.5"). The favorite's burden is abs(spread); favorite_team_id says whose it is. SpreadGrader is built on magnitude + favorite_team_id and is invariant to the sign; any new consumer that reads the sign as "the favorite's number" will silently flip every away-favorite grade. Line MOVEMENT is correctly computed as abs(current - open) in that home-relative space, where a flip through zero counts as real movement.

## The half-point law: contest lines never sit on whole numbers
A league rule from the founders, hard product requirement: every contest spread is a HALF POINT so no pick can ever push. slate_games.spread is the COMMISSIONER'S line, not the book's — seeded from game_odds current via ContestLine::seedValues (whole numbers shade down 0.5), adjustable through SetSlateGameLine within ContestLine::MAX_ADJUSTMENT (3.0) of the book, floor MIN_BURDEN (0.5), favorite never flips. market_spread keeps the book's number for the audit trail. PublishSlate VALIDATES and commits — it never copies the market. The engine refuses whole-number lines with picks.publish.whole_line. SpreadGrader keeps its push branch purely as defense against corrupt data.

## Bowl mode is straight up; every weekly mode stays against the spread
Decided 2026-12-08 (bowl-pickem.md). ContestMode::Bowl / BowlMode picks the WINNER; Classic, Tiered and Woodshed grade against the frozen line exactly as before. The seam is two overridable hooks on ModeEngine, both defaulting to today's weekly behavior: validateCadence() (size, line, Saturday window, one Saturday, tiebreaker, tier spec — validateForPublish() stays final) and resultFor() (default SpreadGrader; PickGrader asks the engine). A null result means "not gradeable yet" (a level score straight up) and leaves result AND points null. The bowl line moves until kickoff and closes once (its own rule below, 2026-12-11), and is never a grading line, only information and the upset test (outside the playoff, complete, line closed with the book's number at BowlMode::UPSET_LINE or more, picked team won and was not the closing favorite; founder, 2026-12-13). BowlMode::bonusOn() is the one answer to "can an upset pay extra here": the card's chip and the grade both ask it, and it reads `market_spread`, never the shaded `spread`. Bowl is a case but never offered: list modes with ContestMode::offered(), never cases(). BowlMode::slateSize() throws on purpose — a weekly caller asking it is the bug.

## The bowl line moves until kickoff and closes once; the upset bonus is paid only against a closed line
Decided 2026-12-11, reversing "frozen once" (bowl-pickem.md, "The line moves until kickoff"). Until kickoff, BuildBowlSlate rewrites a bowl slate game's line on every top-up to the book's current number (BowlLine::current); when the book shows nothing the last line seen stands — never write a blank over a line, and never write a line after kickoff.
After the final, pickem:bowl-close (CloseBowlLine) writes ESPN's closing line onto the row, stamps slate_games.line_closed_at and re-dispatches GradeGamePicks. A stamped row is never rewritten by anything. If ESPN has no close CloseBowlLine::GIVE_UP_AFTER_HOURS past kickoff, the last line seen stands and the row is closed with it; a game never lined closes with no line.
BowlMode::upsetBonus() requires line_closed_at: paying against an open line pays a bonus the close can take back. Any new reader of favorite_team_id on a bowl row must ask whether it wants the provisional line or the closed one.
A pick'em is a real bowl line: market_spread 0, favorite_team_id null, spread null. It states itself on the card and pays no upset. That is why bowl rows are written through BowlLine, not ContestLine::seedValues (to a weekly slate a line with no favorite is no line).
Weekly slates never set line_closed_at; their line is frozen at publish.
