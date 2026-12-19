# Bowl Pick'em — one open slate, an email door, and Bowl Groups

Planned 2026-12-08 in a cloud session that could read the code and the
production board but could not run the suite. Written to be handed to a local
session: everything it needs is here or cited, and nothing in it has been built.

## Context

The regular season is over and the product has one playing group. Measured from
the production telemetry snapshot on 2026-12-07:

- **One group plays.** Group 52 (Woodshed, 19 members) took 13 complete entries
  on Nov 28. Every public room that week and the next had zero entries.
- **That group then lost a Saturday.** Dec 5 could not seat a 15-game card, the
  publish sweep left an unpublishable draft, and Saturday-to-Saturday retention
  fell from 13 of 13 to 2 of 13 (CFB-170).
- **Nobody is arriving.** Seven days: 3 member visitors, 0 registrations, and
  3,697 of 3,728 guest visitors viewed exactly one page (crawlers).

So this is not a funnel to tune. It is a new, smaller game that a person can be
sent a link to: **every bowl, one shared slate, pick the winner, join with a
name and an email.** It spreads only through links people pass along, which is
why self-serve Bowl Groups are in the first cut and the lobby is not.

The founder does not have most members' phone numbers — they arrived through
work and friends of friends — so the app's own mail, push and inbox are the
main channel to them, not a backstop.

The postseason as production holds it (week id 109): **36 bowls, Dec 15 to
Jan 2, and 11 playoff games, Dec 18 to Jan 25 — 47 games.** The postseason's
first kickoff is Tue Dec 15, 5:30pm ET.

**The slate starts later than the postseason does (the founder's call,
2026-12-11): its first day is Fri Dec 18.** The three bowls before it are left
off — Salute to Veterans and the Frisco Football Classic on Dec 15, the San
Juan Bowl on Dec 16. **The slate's first kickoff is Fri Dec 18, 11:00am ET**
(Boca Raton Bowl), then the Gasparilla Bowl at 2:30pm and the first playoff
game at 8:00pm.

## Decisions locked with the user — do not re-ask

| Question | Decision (2026-12-08) |
|---|---|
| Pick format | **Straight-up: pick the winner.** The spread is still SHOWN so people can see who is favored. This overrides "never straight-up" for this one mode only |
| Scoring | Three tiers, as in [Tiers and scoring](#tiers-and-scoring) |
| Sign-in | **Email, and no password needed.** A new person gives first name, last name and email and picks straight away; a sign-in link is emailed. Existing passwords keep working |
| Confirmation | **An email must be confirmed within seven days of joining for the picks to count.** It never locks a game or closes the contest, and a late confirmation restores the whole entry — see [The confirmation rule](#the-confirmation-rule) |
| Phone and text | **Dropped for this season.** No Twilio, no phone sign-in, no text reminders. Vonage failed validation, and a phone-only account could not be reminded at all |
| Existing members | Recognized by their email, so they cannot end up with a second account |
| Member mail | **Two messages:** a thank-you this week, the opening on Sunday — slice 7 |
| Weekly pick'em | **Dark for this postseason.** The Picks tab is the bowl pick'em and nothing else |
| Groups | **New Bowl Groups.** The existing unified group is not split, moved or touched |
| The opening (2026-12-13) | **One site-wide pool and private groups, not two founder groups.** Everybody who joins is in the house contest, the Campus Football site pool, open to the public. The founder starts one Bowl Group of his own for friends and family and shares its link himself. Anyone can start and share their own. The opening mail offers the site pool only: a group button would put work colleagues in the founder's family group |
| The two invites (2026-12-13) | **Personal first, general second, and nobody gets both.** The founder starts a private group and asks people into it by name: tick them on the admin Users list and press **Invite to my Bowl Group**, which runs `pickem:group-invite CODE --to=EMAIL,EMAIL`. Then `pickem:bowl-invite` (no `--groups`) goes to every other account, skipping anybody invited personally or already in a Bowl Group. Joining the private group enters a person in the Challenge with the same picks; it is not an opt-in |
| The prize (2026-12-13) | **First place in the Stocking Stuffer Bowl Challenge wins a $25 Amazon eGift card**, sent by the founder to the winner's email address. The Challenge is the house contest under its public name. Private groups win nothing, and say so. **A tie goes to the closest guess at the title game's total points.** The Standings card already says so |
| One set of picks (2026-12-13) | **A player picks once, and it counts in the Challenge and in every group they are in.** Never a set per group |
| The regular-season groups (2026-12-13) | **Archived: hidden altogether while the bowl is open**, and their addresses land on `/bowls`. Replaces "stays reachable" below. Nothing is deleted |
| Who can start a Bowl Group | **Any player** |
| Reminders | Mail, push and the inbox. Mail only to a confirmed address. **The mail stops after three reminders in a row with no new pick (2026-12-13);** push and the inbox carry on, and one new pick starts it again |
| The Picks area (2026-12-10) | **Pared down while the bowl is open.** The lobby, open rooms and whatever else nobody used are hidden, not deleted. The regular-season group stays reachable and gets a simpler clubhouse — slice 9 |
| The look (2026-12-10) | **A winter coat over the whole app for the holidays** — slice 10 |
| The first impression (2026-12-12) | **The winter coat and the pared-down Picks area are in place before the first invite goes out.** The invite waits for slice 10. Slice 9 is merged and switches on with `BOWL_OPEN` |
| Where the slate starts (2026-12-11) | **Fri Dec 18.** The three bowls on Dec 15 and 16 are left off the slate. They stay on Scores like any other game. The copy still says "every bowl": it was already one short (the Celebration Bowl), and nobody will miss these three |

**Next season is a different shape, and it is not this plan:** groups persist
year-round and a regular-season group gets a "bowl finale". Build nothing for
that now, but do not block it — see [Next season](#next-season).

## What the user has to provide

1. **Merges, and nothing in the panel.** Every session stops at an open pull
   request; the user merges, and every merge to `main` releases and deploys.
   CFB-169, CFB-170, CFB-153, CFB-154 and CFB-162 sit in Inbox and can stay
   there — `/work CFB-n` starts a named card whatever its status. Do not click
   "Mark ready" on them: a ready card is one a cloud routine may claim on its
   own schedule.
2. **One Bowl Group of his own** for friends and family, created on the bowl
   screen's Groups tab, its link shared by him. The opening mail names none
   (decided 2026-12-13).
3. **Answers to the open questions** at the end.

## Things to know before starting

**1. Check the data first. Nothing else matters if this is wrong.** At
2:40pm ET on Dec 7, a day after selections, all 47 postseason games in
production read TBD vs TBD. The cause is in `SyncGamesCommand`: `syncWeek()`,
`recentTier()`, `refreshStaleOdds()` and `currentWeekNumber()` all resolve
`Season::REGULAR`, so the hourly `current` tier and the nightly `recent` tier
never fetch a bowl date. The only scheduled fetch of bowl dates before game day
is the Tuesday 05:00 `season` tier (`routes/console.php`).

Slice 1 (#256) fixed the cause, and its local run on Dec 7 answered the open
half: ESPN has the matchups. 47 postseason games stored for 18 requests, 39
with both teams. The 8 without are expected:

- four quarterfinals waiting on first-round winners (the seeded team is set),
  two semifinals and the title game;
- the Celebration Bowl, whose teams are FCS and never arrive in the FBS feed.
  It can never be picked.

**Production's dry run on Dec 11 is the count to trust: 48 postseason games,
47 of them offered, 198 points before upset bonuses.** That is one more than
this plan carried from Dec 7. By tier: 1 title game, 2 semifinals, 4
quarterfinals, 4 first-round games, 10 Main Card bowls and 26 Undercard. The
ten Main Card bowls are exactly the ten that show a ranked team on
production's scoreboard, and no kickoff reads as a placeholder.

With the three bowls before Dec 18 left off, **the slate tops out at 44 games,
37 of them pickable on opening day, worth 192 points before upset bonuses.**
With the first day set, the dry run's summary should read: 48 postseason
games, 44 to add, 4 left off. The four are the three early bowls and the
Celebration Bowl, which now carries the first day as its reason.

**Production was still TBD at 9:57pm ET on Dec 7**, fifteen minutes after that
merge and before its first scheduled run (23:45 and 04:10 ET daily). Confirm
production shows teams on Tuesday morning before slice 4. If it does not after
the 04:10 run and the 05:00 `season` pass, stop: the schedule or its gate is
not running in production, and that is the first thing to fix.

**2. Three quarterfinals showed a 12:00am kickoff on Jan 1.** That is a
placeholder, not a time. Picks lock on `Game::hasKickedOff()`, which is a clock
check, so a placeholder locks a game half a day early and invites the grader to
read scores that do not exist. Find out whether the sync stores ESPN's
time-valid flag. If it does not, the slate builder must name every game whose
kickoff is exactly midnight ET in its dry run so a person sees it. After
slice 1's local sync none of the three carries a midnight kickoff. Keep the
dry-run check all the same: a placeholder can return when a round is decided.

**3. The engine is against-the-spread and one-Saturday all the way down.**
`ModeEngine::validateForPublish()` is `final` and requires an exact slate size,
a frozen half-point line on every game, `Game::inSlateWindow()` (Saturday, noon
ET or later), every kickoff on `slates.saturday`, and a designated tiebreaker.
`PickGrader` calls `SpreadGrader::resultFor()`, which throws without a frozen
line. `slates.saturday` is `NOT NULL` with `unique(contest_id, saturday)`. A
game with a TBD team cannot be published at all today.

**4. Every verification mail assumes a password.** `verification.verify` sits
inside the `auth` group (`routes/auth.php`), so a link opened in a browser with
no session asks the reader to log in first, and its link is short-lived
(`auth.verification.expire`). An account with no password cannot do that. Any
confirmation link sent to a passwordless account — at sign-up, on resend, in
the day-11 reminder — has to be the kind that signs the reader in.

**5. Unconfirmed accounts are deleted, and that now agrees with the rule.**
`User::prunable()` removes a never-confirmed account after 14 days, once the
day-11 warning has gone out. Leave it alone: a person who ignores the sign-up
mail, the deadline nudge and the warning has an entry that does not count
anyway. Do make sure the day-11 mail works for a passwordless account (item 4).

**6. The reminder stamps are per slate, once.** `picks_reminded_at` and
`last_call_sent_at` give a slate one reminder wave ever. A 47-game slate over
six weeks needs its own daily cadence, not this machinery.

**7. Do not add a `UxSignal` case.** The enum is bounded on purpose
(`docs/plans/app-invites.md`, `.ai/rules/enums.md`). Fire `Registered` from the
new door so `CountRegistration` counts it; read everything else from tables.

**8. Voice still applies.** Pick'em is a LOUD surface: every new string gets
all three `ContentRating` registers through `Voice`. Keep the string count
small rather than skipping registers.

**9. Tooling.** This plan was written without Boost (it failed to connect) and
without a vendor directory. The local session has both: `search-docs` before
the Livewire and notification work, `database-schema` before each migration,
and `record-rule` for the durable decisions listed at the end.

**10. `CfbCalendar::phase()` reads Regular until 3:00am ET on Sun Dec 13.**
ESPN's regular season runs through Army–Navy week, a week after selections. A
gate on the phase alone therefore stays off all of this week — including
Saturday's rehearsal — and flips in the small hours of opening day. Slice 1
hit this and added `CfbCalendar::postseasonInView()`: true in the postseason
and in the regular season's final week, read off the week rows. **Wherever
this plan gates on the postseason, that is the method.** It is still never a
date.

## Tiers and scoring

One pick meaning everywhere: tap the team you think wins. Tiers change only the
payoff.

| Heading | Stored `tier` | Games | Pays |
|---|---|---|---|
| Playoff — National Championship | 1 | 1 | 20 |
| Playoff — Semifinal | 2 | 2 | 12 |
| Playoff — Quarterfinal | 3 | 4 | 8 |
| Playoff — First Round | 4 | 4 | 6 |
| Main Card — a bowl with a CFP-ranked team | 5 | ~10 | 4, and **5 on a big upset** |
| Undercard — every other bowl | 6 | 23 | 2, and **3 on a big upset** |

A big upset is a win by a team the book closed as an underdog of **6.5 points or
more** (`BowlMode::UPSET_LINE`), outside the playoff.

Every step up pays more, and an upset never lifts a bowl to the step above. Changed on
2026-12-13, before anything kicked off (founder):

- The first round and the Main Card both paid 5. A team's playoff game cannot be worth
  the same as the bowl of a rival who missed it.
- The upset bonus was 2, on the Undercard, for any underdog. An unranked coin flip
  could pay what a ranked bowl does. It is 1, for a big underdog only, and a ranked
  bowl pays it too: Cincinnati beating Alabama is worth something extra.

On that day's lines 9 of the slate's 33 bowls outside the playoff qualified, 2 of them
Main Card. A line can move a game in or out until kickoff.

186 points before upset bonuses, a little over half in the playoff, on purpose.
Only seven games are played after Jan 2; if they were cheap the contest would be
decided three weeks before it ends and nobody would open the app in January. Late
joiners miss only the early, 2-point games.

The three headings (Playoff, Main Card, Undercard) were screen vocabulary until Dec
13; a card now shows gold, silver or no banner, and the words are ours alone. The
six stored tiers are what grades, so a round is decided once, at build, where a
person can read it — never re-parsed from `games.note` on a scoring drive.

**The line moves until kickoff, and the upset bonus is paid against the
close.** Decided 2026-12-11, reversing "the spread is frozen" below.

- *Until kickoff* the daily top-up rewrites `spread`, `market_spread`,
  `favorite_team_id`, `odds_provider` and `odds_captured_at` on every game
  still to kick, to where the book has it now (`BowlLine::current()`). The
  card states that line and the day it was read, and the list says the line
  moves until kickoff: the "+1 upset" chip rides a big underdog on the line
  shown, so it can come, go or change sides. When the book shows nothing, the
  last line seen stands; a blank is never written over a line.
- *After the final* `pickem:bowl-close` asks ESPN's per-game odds resource for
  its own closing line (`SyncOdds::closingLine()`), writes it onto the slate
  game, stamps `slate_games.line_closed_at` and regrades the game
  (`CloseBowlLine`). The card then reads "Closing line: …" with no date. One
  request per game, once.
- *The bonus* is paid only against a closed line, so it is never paid and then
  taken back. A game that closes under 6.5, or a pick'em, pays none.
- *If ESPN has no close* six hours past kickoff, the last line seen before
  kickoff stands and the row is closed with it. A game that never had a line
  closes with none: no line on the card, no bonus. It is skipped, never
  guessed.

Why it changed: the first build wrote the line once, the first time one
existed (Dec 7 or 8 for most of the slate) and never rewrote it. A bowl three
weeks out moves, sometimes across to the other team, and a frozen card would
have paid the upset bonus on a team the book favored by kickoff. And "the last
line we synced" is not the close either: the scoreboard drops its odds block
at kickoff and the weekday pass is at 04:10, so on a finished-game sample the
last line seen was half a point off ESPN's close, and no game has ever gained
a `close` row from the scoreboard (0 of 494 finished 2026 games locally). The
core odds resource does keep a `close` block per side after the final —
checked on three finished games up to eight weeks old, one of which flipped
favorites between open and close.

Not verified: whether that `close` block is filled in at kickoff or only
later. The sweep asks once the game is final, which is the only case
measured. Read the first bowl day's `bowl-close` runs in Sync Health.

*Originally:* "The spread is information, and it is frozen. The first time a
slate game has a usable current line, write the five columns once and never
rewrite them … so the '+2 upset' chip can never flip after somebody has
picked."

## The confirmation rule

A person picks the moment they join. Their email has to be confirmed for those
picks to count.

**This deadline is about the email address and nothing else.** Joining stays
open through the title game, and every game locks at its own kickoff, exactly
as in the regular season. Somebody who joins on Dec 28 has missed the early
games, picks everything still to be played, and has their own seven days to
confirm. Nothing in this rule closes the contest or locks a game early.

- **The deadline is seven days after joining.** One rule, the same for
  everybody, with no calendar date in it — a fixed date reads as the contest
  closing, and it would lock out anyone who joined after it. Seven because it
  is easy to say, it spans a weekend for somebody who rarely opens that
  inbox, and it sits ahead of the account's own clock: the nudge on day 6,
  off the boards on day 7, the existing warning on day 11, the existing
  deletion on day 14. The window is one constant; do not scatter the number.
- **Inside the window, unconfirmed:** picks are accepted and graded, and the
  entry is on every board, marked unconfirmed.
- **Past the deadline, still unconfirmed:** the entry is off every board, new
  picks are refused, and no reminder is sent. The screen says one thing:
  confirm to get back on.
- **Confirmed, at any time:** the entry counts, whole — decided by the
  founder, 2026-12-08. Somebody who confirms late has already paid for it in
  the games that kicked off while they were locked out. Nothing is voided and
  nothing is written on their behalf.
- **At settlement** only a confirmed entry can place.
- One question, asked in one place. A single predicate answers "does this
  entry count right now" for the pick action, every board and the reminder
  audience, so the three can never disagree.

An existing member's email is already confirmed, so none of this touches them.

## Build order

Each slice is its own branch and pull request off `main`, lands green, and is
invisible until `BOWL_OPEN` is set — a plain config flag, read directly, so a
guest and a member always get the same answer (`.ai/rules/partials.md` is what
goes wrong when a guest's answer rides Pennant). Read `CLAUDE.md` and match
`.ai/rules/index.md` against the paths before each slice.

### Slice 0 — four fixes on five board cards, fitted around the slices

**This slice is not a gate.** Only CFB-169 has to land before the bowl work
starts. Each of the others has its own deadline, and they are worked in the
gaps — while a slice's pull request waits to be merged, not instead of the
slice.

| Order | Card | Merged before | Why it is in this plan |
|---|---|---|---|
| 1 | CFB-169 | **Merged Dec 7, #254** | `FeedRun::begin()` runs outside the guard, so a sweep can die before doing any work. Every new command here uses that trait |
| 2 | CFB-170 | **Merged Dec 7, #257** | The publish sweep creates a draft before asking whether the Saturday can seat the mode. It will recur on every bowl Saturday until slice 2 lands, and its fix is the half of slice 2 that already has a brief |
| 3 | CFB-153, then CFB-154 | The opening, Sun Dec 13 | A Redis connect stall 500s any throttled route, and it threw again on Dec 7. The door and the sign-in link are throttled routes. Same root cause: merge 153 first, and 154 should then be mostly verification |
| 4 | CFB-162 | The first graded game, Fri Dec 18 | The grader moves `picks.updated_at`, so every entrant is counted active on every scoring drive. Unfixed, 44 graded games make this contest read as a success whatever happens |

- **A card never displaces a slice.** If one grows past its brief, it slips
  down this table and the slices keep moving. CFB-162 can wait longest.
- Aim to have all five merged by Saturday's rehearsal, so the opening runs on
  code that has been rehearsed and nothing but the flag changes on Sunday.
- One card per session and per branch, as the `work` skill requires:
  `/work CFB-169` in a fresh session on an up-to-date `main` with nothing
  uncommitted.
- `CFB_BOARD_URL` must point at production or the commands read an empty local
  table. `cfb:issues --ready` will list nothing and that is not a fault: the
  ready queue is cards that are Planned *and* marked ready, and these five are
  neither. A named card does not need the queue.

The other 22 open cards wait until after Jan 25.

### Slice 1 — a daily postseason sync

**Merged Dec 7, #256.** What it built, and where it differs from what this
plan first asked for:

- `cfb:games --tier=postseason`, resolving the `Season::POSTSEASON` row for the
  year `CfbCalendar` reports. Scheduled at 04:10 and 23:45 ET, so a playoff
  round decided in the evening shows its next matchup the same night.
- **One request per open ET day, not `SyncGames::week()`.** The postseason
  "week" is 47 days long; a pass asks only for days from yesterday on that
  still hold an unfinished game. 18 requests measured on Dec 7, falling to 1.
- **Gated on `postseasonInView()`, not on the phase** — see item 10 above.
- Bowl lines ride the same payload, so they now move twice a day. The core
  odds fallback (`SyncOdds::refreshStale()`) still covers regular-week Saturday
  games only; a bowl has no second source for a line.

### Slice 2 — the weekly cadence goes dark in the postseason

- `pickem:publish-slates` and the lobby spawn and stocking sweeps no-op, with
  a line saying so, while `CfbCalendar::postseasonInView()` is true. **One
  gate for the sweeps and the redirect**, never `phase()` alone and never a
  date: two gates would disagree until Sunday, and the redirect could not be
  rehearsed on Saturday. Going dark in Army–Navy week costs nothing — CFB-170
  (#257) already refuses a one-game Saturday before a draft is written.
- `/picks` and `/lobby` send people to `/bowls` while `BOWL_OPEN` is on and
  that same gate is true. Group 52's clubhouse keeps its season and gains one
  card pointing at the bowl pick'em. Nothing about that group's data changes.
- `PickemPreflight` will read red all postseason (it wants 15 lined Saturday
  games). CFB-170 also added a "Group slates" row naming every private group
  that has no slate and cannot have one; once the sweeps go dark that is every
  group, every week. Either teach both rows the postseason or pause the
  advisor routine until Jan 26, or it will file them weekly.
- Tests: a sweep run in the postseason creates no slate row and no room; the
  same run in the regular season is unchanged.

### Slice 3 — sign in by emailed link

Small on purpose. Email stays the identity, nothing about existing accounts
changes, and no vendor is added.

**The schema.** `users.password` becomes nullable. Null means the account has
no password — never a random hash standing in for one. Confirm the password
login form answers a passwordless account with its ordinary "those credentials
do not match", not an error.

**The link.** One signed route that signs a person in to **their own** account
and then lands on one of a fixed list of destinations. Opening it confirms the
email when it was not confirmed yet — the reader has just proved they own the
inbox. On that first confirmation, end every other session of the account, so
whoever typed the address in is not left signed in to it. Refuse the link for
admins; they use the panel. Lifetimes: short for a link somebody just asked
for, seven days for the two member messages in slice 7.

**One mail, not two.** `Registered` triggers the framework's verification
mail. A passwordless account must get the sign-in-and-confirm mail instead of
it, not in addition. The same goes for "resend" and the day-11 warning.

**The login screen** gains "Email me a sign-in link" beneath the existing
form. Without it a passwordless person on a new device has no way in.
`/register`, the Home sign-up wizard and the Filament login are untouched.

**Abuse.** A public form that sends mail to any address is a way to spam
strangers. Named rate limits per address and per IP on both send endpoints,
and they count against the existing daily mail budget.

Tests: the link signs in the right account and no other; it expires; a
tampered or unknown destination is refused; it is refused for an admin; first
use confirms the email and ends other sessions; a passwordless account gets
exactly one mail on sign-up; the rate limits hold. The suites in
`tests/Feature/Auth` and `tests/Feature/Onboarding` stay green and whole —
nothing they cover is being removed.

### Slice 4 — the bowl contest engine

- **`ContestMode::Bowl`** (`bowl`) and **`BowlMode extends ModeEngine`**.
  Every `match` in the enum gains an arm, and every place that offers modes to
  a group (`ContestMode::cases()`, `available()`, the mode doors, the lobby
  explainer, `pickem:merge-groups --mode`) must not offer this one.
- **A seam in `ModeEngine`, not a fork.** Keep `validateForPublish()` final.
  Move the cadence invariants (size, line, Saturday window, same Saturday,
  tiebreaker, tier spec) behind one overridable hook whose default is today's
  behavior exactly. `BowlMode` replaces them: every game is in the postseason
  week, every game carries a tier 1–6, nothing has kicked off, a TBD team and
  a missing line are both allowed.
- **Grading.** Give the engine the result question
  (`resultFor(SlateGame, Game, int $teamId)`), defaulting to `SpreadGrader`.
  `BowlMode` answers win or loss by score. A tied score in a live game is not
  a loss and not a push: leave the pick ungraded until somebody leads. Never
  grade a game with a null score.
- **Points.** `TIER_POINTS = [1 => 20, 2 => 12, 3 => 8, 4 => 6, 5 => 4, 6 => 2]`
  and `UPSET_BONUS = 1` on tiers 5 and 6, paid when the game is complete, its
  line has closed at `UPSET_LINE` (6.5) or more, the picked team won, and it is
  not the closing favorite.
  No closing favorite (a pick'em, or no line at all), no bonus. No Lock, no
  Tallboy, no Bear.
- **`slates.saturday` becomes nullable** and the bowl slate stores null: it has
  no Saturday, and a made-up one is the default-for-missing-data bug.
  `week_id` is the real postseason week. Then prove the wall: a test that
  publishes a bowl slate and runs every `pickem:*` sweep, asserting none of
  them touches it or throws. Find the readers with
  `grep -rn "saturday" app resources routes` — settle, remind, announce,
  `PickemPulse`, `TelemetrySnapshot`, `Leaderboard`, `SlateResults`,
  `WeekTrends`, `MakePick::milestones()`.
- **`pickem:bowl-slate {--dry} {--force}`**, on `TracksFeedRun`, zero ESPN
  requests. It creates the house group ("Bowl Pick'em", a new `bowl` kind),
  its one contest and its one slate if missing, then adds every postseason
  game that carries a note:
  - Playoff tier from the note's round wording. An unrecognized
    `College Football Playoff…` note stops the run rather than guessing.
  - Notes beginning `FCS` are not bowls and are left out.
  - Main Card when either team is in the season's final CFP release in
    `rankings`; Undercard otherwise. A non-playoff bowl with a TBD team cannot
    be tiered yet: leave it off and say so.
  - Writes the book's current line onto every game still to kick, and
    rewrites it on each run. Never after kickoff, and never over a closed
    line (see "The line moves until kickoff").
  - **Leaves off every game that kicks off before the slate's first day**
    (#274, merged Dec 12). The day is `BOWL_FIRST_DAY`, a `YYYY-MM-DD` date
    read as the start of that day in Eastern time. With the variable absent
    there is no first day and every game is offered, which is slice 4's
    behavior. Any other value, a blank one included, stops the run. Every run
    that plans prints the day and names each game it leaves off. A game
    already on the slate is never removed, so **`BOWL_FIRST_DAY=2026-12-18`
    has to be set and deployed in production before `--force`.** The dry
    run's second line is the proof: `First day: Fri Dec 18. 4 game(s) left
    off by it.` If it reads `No first day set`, stop.
  - Re-runnable after each sync. It adds, it never removes, and it never
    changes the tier of a game that has picks.
  - `--dry` prints every game, its tier, its points, its line and any
    placeholder kickoff. Run it against real data and read it before `--force`.
- **`MakeBowlPick`** — a new action with its own gates, leaving `MakePick`
  alone: signed in, the entry counts under the confirmation rule, seated in
  the house group, slate published, both teams known, not kicked off, team is
  in the game. No handle. No XP this year. `Pick::visibleTo()` keeps picks
  private until kickoff.
- Tests: every tier's payoff; the upset bonus's four conditions, each broken
  back; a tie mid-game; a TBD game refuses a pick and accepts one once teams
  land; the builder's idempotence; a weekday bowl grades live off
  `GameScoreChanged`; and the confirmation rule at each of its four states.

### Slice 5 — Bowl Groups and joining

- A Bowl Group is a `groups` row of kind `bowl` with a name, a code and
  members, and **no contest of its own**. Its leaderboard is the house slate's
  entries filtered to its members. A person in two groups picks once.
- **The door:** first name, last name, email, one button.
  - An email nobody holds: the account is created with no password,
    `Registered` fires, they are signed in with `remember`, seated, and
    picking. The sign-in-and-confirm mail goes out behind them.
  - An email somebody holds: nobody is signed in at the door. A sign-in link
    goes to that inbox and the screen says to check it, with "use your
    password instead" beside it. This is what makes a second account
    impossible for an existing member.
  - Signed in already: there is no door. They are seated.
- `JoinBowl` seats a person in the house group, and in the Bowl Group when a
  code came with them. `CreateBowlGroup` takes one field, a name, and seats
  the creator. Neither goes through `CreateGroup` or `JoinGroup`, whose gates
  and side effects (mode choice, handle, first-group XP, room caps) do not
  apply.
- Routes: `/bowls` and `/bowls/{code}`, public. A dead code says so on the
  page; it is never a 404. The existing `/join` machinery is not touched.
- The share affordance reuses what exists: `navigator.share()`,
  `InviteTemplates`, `QrCode`.
- Tests: all three door cases; joining by code seats both; a group's board
  shows only its members; creating a group needs only a name.

### Slice 6 — the one screen

`resources/views/livewire/bowl.blade.php`, designed at 390px.

- **Guest:** the group's name when a code is present, one line of pitch, the
  door inline, and the slate below it read-only.
- **Three tabs, no more** (`x-plate` throws past three): Picks, Standings,
  Groups.
- **Picks:** games by day, the next unpicked game first, played games folded
  away. Each card: bowl name, tier and what it pays, the line (the closing
  line once it has been read), the upset chip on a big underdog. A tap saves; there is no submit. A TBD
  game says when its teams are decided and cannot be tapped. A running count
  of picks made out of games available.
- **Standings:** Overall and each of my Bowl Groups. Rank, name (first name
  and last initial; handles are not required here), points, correct of
  played. Entries that count, and only those; an unconfirmed one inside its
  window carries a mark.
- **Groups:** my groups with their share links, and "Start a group".
- **Unconfirmed:** one band that cannot be dismissed, naming the deadline and
  offering a resend. `verify-callout` already polls for the confirmation and
  is the component to reuse.
- Chrome rules hold: no `<flux:select>`, nothing scrolls horizontally,
  Bootstrap Icons as children, every loop child keyed.
- Verify with `/__device?path=/bowl&w=390,768&h=800` in light and dark, and
  assert end states rather than animations.

### Slice 7 — two messages to existing members

There is no broadcast tool in the app: every notification is purpose-built.
`GroupsMerged` is the precedent to copy — `database` always, `mail` for a
confirmed email, push where a subscription exists. Both messages respect the
pick'em mail consent and carry the one-click unsubscribe. Both mails use slice
3's signed link, because a mailed link opens a browser where the member is
usually signed out.

**7a — the thank-you, this week.** `pickem:season-wrap {--dry} {--user=}`, to
every existing confirmed account.

- Thank you for the season.
- Bowl Pick'em opens Sunday: every bowl, one slate, pick the winner.
- One sentence on sign-in: no password needed anymore, the link in a message
  signs you in. Their password still works.
- One button, "See how the season finished", signing them in to their
  group's final standings. It gives the message something to do, and it puts
  the signed link in front of nineteen friendly people three days before the
  opening depends on it.

A draft of the Medium register, for the founder to edit; Mild and Spicy are
written with it, through `Voice`:

> **Thanks for the season. Bowls are next.**
> Thanks for playing this year. Bowl Pick'em opens Sunday: every bowl, one
> slate, pick the winner. No spreads to sweat.
> One change you will like: no more passwords. A link like the one below
> signs you in.
> **[See how the season finished]**

Whether it also says that championship week never got a slate is the
founder's call. The recommendation is one plain sentence owning it: these are
people who noticed.

**7b — the opening, on launch day.** `pickem:bowl-invite {--dry}
{--groups=}`: "Bowl Pick'em is open", signing them in to `/bowls`. Sent
WITHOUT `--groups` (decided 2026-12-13): the mail goes to every account the
personal invite did not (see the decisions), and a
group button would invite all of them into one private group. It offers the
site pool; private groups travel by their own links.

**Two sends, then quiet.** After the opening, the only thing these members
hear is slice 8's game-day reminder, and only on a day they have open picks.

Tests: `--dry` sends nothing; a second run does not send twice; an
unsubscribed member gets no mail and still gets the inbox row; each button
signs in the right account and lands where it says.

### Slice 8 — game-day reminders

**Built Dec 13, waiting on the founder's merge.** It has to be live by Thu
Dec 17 in the afternoon: the first lock is Fri Dec 18 at 11:00am ET, and the
first confirmation windows close on Dec 20.

Two commands, because a window can close on a day with no games. Both are
scheduled every morning at 8:00am ET while the postseason is in view, both
record a zero on a day with nothing to send, and both send nothing to
everybody while the bowl is closed.

**`pickem:bowl-remind {--dry} {--user=} {--day=}`**

- The audience is house-group **members** whose entry counts and who have a
  pickable, unpicked game that day: memberships, never entries, or it reminds
  only people who already played (`BowlReminders::owedOn`).
- One per person per game day, by a key on the `member_messages` ledger
  (`bowl-remind:2026-12-18`), not by the slate's stamps. `--day` names the game
  day, so Friday's reminder can go out on Thursday evening and the morning run
  then sends nothing to anyone who has it.
- A send to everybody takes today or tomorrow only, so a mistyped `--day`
  cannot mail the contest about games two weeks off. `--dry` and `--user` take
  any day.
- Channels: mail for a confirmed email on the pick'em list; push where
  subscribed; the inbox always. An unconfirmed player inside their window gets
  the inbox row and push, and no mail.
- The job counts again as it sends. A reminder held until the games have
  locked, or overtaken by the picks being made, is dropped.

**`pickem:bowl-nudge {--dry} {--user=}`**

- One mail, ever, to each unconfirmed player the day before their window
  closes, with the button that confirms and signs them in. Mail only. A reader
  with a password gets the ordinary confirmation link instead, because a first
  confirmation by sign-in link clears the password.
- It is the one member message sent to an unconfirmed address. It honors the
  pick'em unsubscribe.

**Decided 2026-12-13: reminder mail stops after three in a row with no new
pick.** Mail only. The inbox row and the push carry on, and one new pick starts
the mail again. There are 16 game days, and somebody who joined and never picks
should not get 16 mails from a friend's app. Picking everything ends the
reminders by itself. "New" is read from `picks.created_at`, never `updated_at`,
which grading moves (CFB-162), so changing a pick does not count. Reminders
from before an address was confirmed are not counted, because none of them was
a mail (`BowlReminders::mailStopped`).

### Slice 9 — the Picks area, pared down

Asked for on Dec 10. It starts after slice 6 is merged: both work in the bowl
screen and its neighbors.

What the last 28 days say members opened in the Picks area (telemetry, Dec 7):

| Screen | Views | People |
|---|---|---|
| The group clubhouse | 180 | 11 |
| My Picks | 110 | 7 |
| Leaderboard | 15 | 5 |
| Lobby | 14 | 5 |
| History | 9 | 3 |
| A public room | 2 | — |
| Start a group | 2 | — |
| How it works | 1 | — |
| Slate builder, the invite landing | 0 | — |

A dash is a count the snapshot does not report, not a zero. Two screens were
used. In the last seven days nobody picked, talked, joined, invited or opened
the lobby.

- **Hide, never delete.** No route, table, action or test is removed. Every
  hidden thing comes back by itself when its gate goes false, so next season's
  shape is still an open decision and this slice does not make it.
- **Two gates that already exist, no new one.** Doors and navigation follow
  `Bowl::isOpen()`, the answer that already redirects `/picks` and `/lobby`.
  The clubhouse follows `SlateFeasibility::postseason()`, the answer that
  already closed its build door.
- **While the bowl is open, the Picks tab is the bowl screen and nothing
  else.** `/bowls` lights the Picks tab. No section chips: no My Picks, Lobby,
  Leaderboard or History. Home, the group switcher, search, help topics and
  tours stop offering the lobby, rooms, "start a group" and "how it works".
  A hidden screen opened by its old URL goes to `/bowls`, temporarily, never
  a 404 and never a 301.
- **The regular-season group stays one tap away.** (Reversed Dec 13: it is
  hidden while the bowl is open. See the decisions.) A member of a weekly group
  gets one row for it on the bowl screen's Groups tab, named as the regular
  season. Slice 2 already put the card pointing the other way.
- **The clubhouse in the postseason is a record, not a lobby.** It opens on
  the final standings. It keeps the played slates and their results, and
  Talk. It drops what can do nothing now: the build call, the invite tab,
  wagers and their explanations, and any prompt to act on a week that will
  not come. Nothing about the group's data changes.
- **The keep-and-hide list is the user's to approve.** Before changing
  anything, the session lists every element on My Picks, the clubhouse and
  the Picks navigation with what it proposes, and waits. This is the one
  slice that stops for an answer before it builds.
- Tests: with the gates on, each hidden door is gone from every surface that
  offered it and its URL lands on `/bowls`; with the gates off, every one of
  those surfaces is exactly as it was. The existing suites for the lobby,
  rooms and the clubhouse stay whole and green, because nothing they cover is
  removed.

### Slice 10 — a winter coat

Asked for on Dec 10. **Merged Dec 13 (#275) and on in production as
`holiday`.** Since Dec 12 the invite waits for it (the founder's call). The door can open and be rehearsed
without it; the mail does not go out until the skin is on and has been looked
at on a phone. The first lock is Fri Dec 18 at 11:00am ET, so every day the
invite waits is a day fewer for people to arrive: Monday is the last sensible
day to send.

- **Three parts, in this order, since Dec 12:** the confirmation copy, the
  skin, then an audit of the invitee's path with fixes. The founder asked for
  the whole UI to be audited against this plan and made beautiful and
  obvious to use. The audit is bounded so it can ship: it changes how the
  bowl path looks and reads, never what it does, and it is committed apart
  from the other two parts so it can be cut if it runs long.
- **The audit walks what an invited person sees, at 390px:** the opening
  mail, the sign-in page, the door, the first visit, Picks in every card
  state, Standings, Groups, the confirm band, the confirmation mail, the
  page after confirming, Home, the header and bottom nav, the pared-down
  clubhouse, Account and the sign-in screens. Findings are written down
  before anything is changed. Fixes go to the bowl path first, then Home and
  the chrome, then the clubhouse and Account. Scores, League and team pages
  get the skin and a list of findings, not a rework.
- **The skin is not a redesign.** One attribute on the root element, set from one
  config value (`cfb.skin`, `CFB_SKIN`). Unset is the default and means the
  app is exactly as it is today. The skin re-points color tokens and adds
  ornaments in the stylesheet, which is how it reaches every screen without
  editing every screen.
- **The skin changes no layout.** Nothing moves, resizes or reflows because
  of the skin; layout changes belong to the audit, on the screens it names. Ornaments are decorative layers: hidden from screen readers, never
  catching a tap, never covering a control, and never scrolling the page
  sideways.
- **What it touches:** the action color and the brand accent, the page and
  plate backgrounds, the header and the bottom nav, the bowl screen's top,
  and the mail header so the opening message matches the app.
- **What it leaves alone:** team-colored surfaces (`TeamPalette`), the admin
  panel, the app icon, the favicon and the boot splash. Installed copies
  cache those, and most members are on an installed copy.
- **Two settings, because Christmas ends and bowl season does not.**
  *Superseded Dec 13 by [bowl-season-refresh.md](bowl-season-refresh.md):
  `holiday` is the only skin, and it stays on until Jan 26.*
  `holiday` is winter plus Christmas touches; `winter` is the same skin
  without them. Winter carries it: snow, evergreen, a cold night with warm
  light. Christmas-only symbols live in the `holiday` layer alone, so they
  come off with a config change after Christmas.
- **Words stay as they are, with one exception (the founder's call,
  2026-12-12): the confirmation copy stops selling a Tallboy.** The mail a
  bowl-door account gets says "Confirming pays out your first Tallboy and XP
  — and unlocks Pick'em when it opens." That reader is already in and
  already picking, Tallboys and XP are no part of Bowl Pick'em, and the
  weekly game is dark. For somebody seated in the bowl house the mail says
  the one true thing: confirm by their deadline to keep their picks on the
  standings. For everybody else it says what confirming does, plainly. The
  same sentence comes off Home's callout, the page a mail click opens, Home's
  celebration row and the day-11 warning. The grant itself is left alone;
  the copy stops advertising it. Every line in all three registers.
- **Legibility is still the floor.** Every re-pointed color is checked for
  contrast in light and dark. At most one slow animation, and none under
  reduced motion.
- Tests: unset, the root carries no skin and the rendered chrome is unchanged;
  set, the attribute is present on the app and auth layouts and absent from
  the admin panel; an unknown value is treated as unset. `ChromeConsistencyTest`
  stays green. Browser at 390 and 768, light and dark, with the skin on: Home,
  Scores, a game, the bowl screen in each state, the clubhouse, Account, a
  team page and the login screen.

The zero-code version exists today: the App Branding page in the admin
retints the three brand colors at runtime. It does not reach the action
color or add an ornament.

## After launch, by the date it is needed

| By | What |
|---|---|
| Dec 19 | Confirm the evening sync puts quarterfinal teams on the slate the night the first round ends |
| Done Dec 13 | The tiebreaker: combined points in the title game (`GuessTitleTotal`), asked under that game on Picks and on the Challenge page from the moment both teams are known until it kicks off. Ties break only once that game is final, on every table the same way (`BowlBoard`): the closest guess, then the most winners picked, then whoever saved their final guess first (the founder's answer on two equally close guesses). No guess loses to any guess; two people level on all three still share the place |
| Jan 26 | Settlement: one run after the title game is final, confirmed entries only, then the announcement. Unset `CFB_SKIN` |
| After Jan 26 | Decide, with the bowl numbers in hand, whether the lobby and rooms come back next season. Slice 9 hid them; it did not settle this |

## Not building

Phone sign-in, Twilio and text reminders. Removing passwords. Tallboys, the
Lock and the Bear. XP or currency for bowl picks. Talk for Bowl Groups. Tours,
the team picker and the handle claim on any bowl path. A lobby. Account
merging. A new `UxSignal`. A change to what any screen does for the holidays:
slice 10 is a skin, a copy fix and a polish pass on the invitee's path. Deleting any pick'em feature: slice 9 hides.

## Where this stands (Sun Dec 13, evening)

**Built, merged and in production:** slices 1 to 7, 9 and 10, the slate's
first day, the book's line and its close, CFB-169, CFB-170 and CFB-153. The house
slate is built: 44 games from Fri Dec 18.

**The door is open, the holiday skin is on, and the invite is out.** `/picks`
lands on `/bowls`, a guest sees the form, and the slate under it starts with the
Boca Raton Bowl. On Sunday evening the founder invited people to a private group
by name, then sent the opening to everybody else: 9 people, with 12 skipped
because they had the personal invite or were already in a group.

**Merged and live on 2026-12-13:** slice 8 (PR #292), CFB-162 (PR #291), and the
Picks list in date order (PR #293). The **Bowl Pick'em** admin page is in its own
pull request.

**Not done:**

| What | Needed by |
|---|---|
| Settlement and the announcement | Jan 26 |

## Schedule

| Day | Work |
|---|---|
| Mon Dec 7 | **Done:** CFB-169, Slice 1, CFB-170, Slices 2 and 3 |
| Tue Dec 8 | **Done:** Slice 4, Slice 2b landed on `main` |
| Thu Dec 10 | **Done:** Slice 5. Slice 6 running |
| Fri Dec 11 | **Done:** Slices 6, 7 and 9, the book's line on the card (#272), the moving line and its close (#273) |
| Sat Dec 12 | **Done:** the slate's first day (#274), and **the house slate is built in production** (8:49pm ET): 44 games, 37 with a line, 192 points before upset bonuses, the four early games left off by name. Still to do: rehearse the door in production with `BOWL_OPEN` on, unannounced, as the device pass. CFB-153, then CFB-154 |
| Sun Dec 13 | **Done:** slice 10 merged, `CFB_SKIN=holiday`, `BOWL_OPEN` on. The [bowl season refresh](bowl-season-refresh.md), all of it. The founder's private group, the personal invites, then the opening to the 9 people left |
| Mon Dec 14 | Merge slice 8 (built Dec 13). CFB-162 |
| Thu Dec 17 | The first reminder goes out in the evening, for Friday's 11:00am lock: `pickem:bowl-remind --day=2026-12-18`, run by the founder |
| Fri Dec 18 | First kickoff, 11:00am ET |

CFB-153, CFB-154 and CFB-162 have no day of their own. They go in the gaps
while a slice waits on a merge, by the deadlines in
[Slice 0](#slice-0--four-fixes-on-five-board-cards-fitted-around-the-slices).

Slice 8 stays on Monday, and it now has until Thursday: the first reminder is
for Friday's games. Starting the slate on Dec 18 puts five days between the
opening and the first lock instead of two, so anybody who joins by Friday
morning has a whole entry. The opening did go out on Sunday. The first lock is 11:00am on a workday,
so Thursday evening's reminder is the one that matters. If something still has to go, cut the
deadline nudge before the daily reminder. Self-serve groups go last;
they are the only way this reaches anyone the founder cannot reach himself.

**The thank-you and the opening were built together as slice 7 (#270, merged
Dec 11).** The thank-you was due on Thursday, so it goes out late or not at
all; that is the user's call.

A signed-out stranger's door cannot be rehearsed "as an admin with the flag
off", which is what this plan first said. Rehearsing it means turning
`BOWL_OPEN` on, so Saturday evening is a soft opening: any member who taps
Picks lands on the bowl screen a day before the mail goes out.

## How we will know

**Bowl Pick'em** in the admin panel, under Community (the founder's call,
2026-12-13, instead of a `pickem:bowl-status` command): `App\Support\BowlStatus`
reads tables and sends nothing. It lists every account with the people to nudge
first, and adds up house-group seats per day, accounts created through the door and how
many confirmed, players with one pick and with ten, picks per game day, Bowl
Groups and their sizes. CFB-162 has to be merged before the first graded game
on Dec 18 or the existing activity numbers will overstate all of it.

To put somebody in a private Bowl Group without waiting on their tap: **Groups**,
open the group, **Add people**. It seats them through `JoinBowl`, the house
included, and tells nobody.

## Open questions for the user

1. **Success, in numbers, written down before launch.** A suggestion to argue
   with: 40 players with a pick by Dec 20, 25 of them new accounts, and 60% of
   those still picking on Jan 1.
2. **The advisor routine during bowl season:** pause it, or accept weekly
   preflight noise.
3. **The thank-you's copy:** the draft in slice 7a, and whether it owns that
   championship week had no slate.

## Rules to record when the work lands

With Boost's `record-rule`, not by hand:

- Bowl mode is straight-up; every other mode stays against the spread.
- A bowl slate has a null `saturday`; every weekly reader must leave it alone.
- The bowl line moves until kickoff and closes once, from ESPN's closing
  line. It is information plus the upset bonus, never a grading line.
- A null password means the account has none, and any confirmation link sent
  to such an account must sign the reader in.
- Whether a bowl entry counts is one predicate, asked by the pick action, the
  boards and the reminder audience alike.

`docs/game-modes.md`, `docs/roadmap.md` and `docs/product.md` each state
something this plan overrides (against-the-spread only, the postseason left in
2016, confirmation and the handle before a pick). Update them with the user's
go-ahead once the slices are merged.

## Next season

Groups persist year-round and a regular-season group plays a bowl finale. This
year's shape already allows it: the bowl slate is one house slate, and a
group's board is a filter over it by membership, so next year an existing group
gets its bowl board without a second slate or a second set of picks. The Bowl
Group kind is this season's shortcut and can be retired then.
