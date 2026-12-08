# Bowl Pick'em — one open slate, a passwordless door, and Bowl Groups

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
texted into: **every bowl, one shared slate, pick the winner, join with a phone
number.** It spreads only through links people send each other, which is why
self-serve Bowl Groups are in the first cut and the lobby is not.

The postseason as production holds it (week id 109): **36 bowls, Dec 15 to
Jan 2, and 11 playoff games, Dec 18 to Jan 25 — 47 games.** First kickoff is
**Tue Dec 15, 5:30pm ET**.

## Decisions locked with the user — do not re-ask

| Question | Decision (2026-12-08) |
|---|---|
| Pick format | **Straight-up: pick the winner.** The spread is still SHOWN so people can see who is favored. This overrides "never straight-up" for this one mode only |
| Scoring | Three tiers, as in [Tiers and scoring](#tiers-and-scoring) |
| Sign-in | **Passwordless through Twilio Verify, identity is the mobile number** (SMS code). App-wide direction, not a bowl-only door |
| Rollout | **Staged.** Codes before launch; passwords removed in January. Existing password sign-in and the admin panel keep working until then |
| Existing members | **Must not end up with duplicate accounts.** They are invited separately, by personal link — see slice 7 |
| Before launch | **Thank existing members for the season, announce the bowl pick'em, and ask for their mobile number** — slice 7a, sent ahead of the opening |
| Weekly pick'em | **Dark for this postseason.** The Picks tab is the bowl pick'em and nothing else |
| Groups | **New Bowl Groups.** The existing unified group is not split, moved or touched |
| Who can start a Bowl Group | **Any player** |
| Reminders | **Both:** a text opt-in box at the door, and an optional email ask after first picks |

**Next season is a different shape, and it is not this plan:** groups persist
year-round and a regular-season group gets a "bowl finale". Build nothing for
that now, but do not block it — see [Next season](#next-season).

## What the user has to provide before the door can open

1. **Twilio:** an account, a Verify service, and `TWILIO_ACCOUNT_SID`,
   `TWILIO_AUTH_TOKEN` (or an API key pair) and `TWILIO_VERIFY_SERVICE_SID` in
   the Cloud environment. In the Twilio console, limit the Verify service's SMS
   geo permissions to the US and Canada. Without these the door stays shut — it
   fails closed, it never lets anyone through unverified.
2. **Vonage:** whether production can deliver a text today. The one-minute
   test: open Account on a phone, add a mobile number, and see whether the
   code arrives (`account.blade.php` `sendPhoneCode()` sends it through
   Vonage). Two things hang on the answer. If the code arrives, the season
   wrap message (slice 7a) can go out as soon as it is built; if it does not,
   7a waits for slice 3. And reminder texts ride the same channel, wired and
   switched off (`PICKEM_REMINDER_SMS`): if the sending number is not
   carrier-approved (A2P 10DLC), they stay off, and approval should be
   started today because it is not a same-week process.
3. **The board:** CFB-170, CFB-153, CFB-154, CFB-162 and CFB-169 sit in Inbox
   with `ready_at` null. Move them to ready in the panel so `/work` can take
   them.

## Things to know before starting

**1. Check the data first. Nothing else matters if this is wrong.** At
2:40pm ET on Dec 7, a day after selections, all 47 postseason games in
production read TBD vs TBD. The cause is in `SyncGamesCommand`: `syncWeek()`,
`recentTier()`, `refreshStaleOdds()` and `currentWeekNumber()` all resolve
`Season::REGULAR`, so the hourly `current` tier and the nightly `recent` tier
never fetch a bowl date. The only scheduled fetch of bowl dates before game day
is the Tuesday 05:00 `season` tier (`routes/console.php`). Confirm that Tuesday
Dec 8's run filled the matchups before writing a line of contest code.

**2. Three quarterfinals showed a 12:00am kickoff on Jan 1.** That is a
placeholder, not a time. Picks lock on `Game::hasKickedOff()`, which is a clock
check, so a placeholder locks a game half a day early and invites the grader to
read scores that do not exist. Find out whether the sync stores ESPN's
time-valid flag. If it does not, the slate builder must name every game whose
kickoff is exactly midnight ET in its dry run so a person sees it.

**3. The engine is against-the-spread and one-Saturday all the way down.**
`ModeEngine::validateForPublish()` is `final` and requires an exact slate size,
a frozen half-point line on every game, `Game::inSlateWindow()` (Saturday, noon
ET or later), every kickoff on `slates.saturday`, and a designated tiebreaker.
`PickGrader` calls `SpreadGrader::resultFor()`, which throws without a frozen
line. `slates.saturday` is `NOT NULL` with `unique(contest_id, saturday)`. A
game with a TBD team cannot be published at all today.

**4. Unverified accounts are deleted.** `User::prunable()` removes any account
with a null `email_verified_at` after 14 days once the day-11 reminder has gone
out. A phone-only account has no email to verify. Left alone, somebody who
joins Dec 13 is deleted around Dec 27 with their picks.

**5. The reminder stamps are per slate, once.** `picks_reminded_at` and
`last_call_sent_at` give a slate one reminder wave ever. A 47-game slate over
six weeks needs its own daily cadence, not this machinery.

**6. Do not add a `UxSignal` case.** The enum is bounded on purpose
(`docs/plans/app-invites.md`, `.ai/rules/enums.md`). Fire `Registered` from the
new door so `CountRegistration` counts it; read everything else from tables.

**7. Voice still applies.** Pick'em is a LOUD surface: every new string gets
all three `ContentRating` registers through `Voice`. Keep the string count
small rather than skipping registers.

**8. Tooling.** This plan was written without Boost (it failed to connect) and
without a vendor directory. The local session has both: `search-docs` before
the Livewire, Pennant and notification work, `database-schema` before each
migration, and `record-rule` for the durable decisions listed at the end.

## Tiers and scoring

One pick meaning everywhere: tap the team you think wins. Tiers change only the
payoff.

| Heading | Stored `tier` | Games | Pays |
|---|---|---|---|
| Playoff — National Championship | 1 | 1 | 20 |
| Playoff — Semifinal | 2 | 2 | 12 |
| Playoff — Quarterfinal | 3 | 4 | 8 |
| Playoff — First Round | 4 | 4 | 5 |
| Main Card — a bowl with a CFP-ranked team | 5 | ~10 | 5 |
| Undercard — every other bowl | 6 | ~26 | 2, and **4 when the underdog wins** |

About 200 points, roughly half in the playoff, on purpose. Only seven games are
played after Jan 2; if they were cheap the contest would be decided three weeks
before it ends and nobody would open the app in January. Late joiners miss only
the early, 2-point games.

The three headings (Playoff, Main Card, Undercard) are screen vocabulary. The
six stored tiers are what grades, so a round is decided once, at build, where a
person can read it — never re-parsed from `games.note` on a scoring drive.

**The spread is information, and it is frozen.** The first time a slate game
has a usable current line (`GameQualityScore::usableCurrentOdd()`,
`ContestLine::seedValues()`), write `spread`, `market_spread`,
`favorite_team_id`, `odds_provider` and `odds_captured_at` once and never
rewrite them. The card shows that line and its date. The same frozen favorite
decides the Undercard bonus, so the "+2 upset" chip can never flip after
somebody has picked. A game with no line shows no line and pays no bonus — it
is skipped, never guessed.

## Build order

Each slice is its own branch and pull request off `main`, lands green, and is
invisible until `BOWL_OPEN` is set. Read `CLAUDE.md` and match
`.ai/rules/index.md` against the paths before each one.

### Slice 0 — four board cards, through `/work`

One card per branch, as the `work` skill requires. `CFB_BOARD_URL` must point
at production or the commands read an empty local table.

| Card | Why it is in this plan |
|---|---|
| CFB-170 | The publish sweep creates a draft before asking whether the Saturday can seat the mode. It will recur on every bowl Saturday until slice 2 lands, and its fix is the half of slice 2 that already has a brief |
| CFB-153 + CFB-154 | A Redis connect stall 500s any throttled route, and it threw again on Dec 7. The code-send and code-check endpoints are throttled routes. Same root cause; size them together |
| CFB-162 | The grader moves `picks.updated_at`, so every entrant is counted active on every scoring drive. Unfixed, 47 graded games make this contest read as a success whatever happens |
| CFB-169 | `FeedRun::begin()` runs outside the guard, so a sweep can die before doing any work. Every new command here uses that trait |

The other 22 open cards wait until after Jan 25.

### Slice 1 — a daily postseason sync

- A `postseason` tier on `cfb:games` that syncs the postseason week through
  `SyncGames::week()`. Resolve the week from the `Season::POSTSEASON` row for
  the year `CfbCalendar` reports — never a hardcoded id or year.
- Schedule it daily in the early morning ET while `CfbCalendar::phase()` is
  postseason, and once more late evening so a decided playoff round's next
  matchup appears the same night.
- **State the request cost in the command output and the schedule comment.**
  The `season` tier is documented at about 213 requests while ESPN refuses date
  ranges, one per ET day. Measure what one postseason-week pass costs and keep
  it inside the sync cost tiers; skip days already played.
- Lines ride the same payload (`SyncOdds::fromCompetition()`), so this is also
  what makes bowl lines daily instead of weekly.
- Tests: the tier fetches the postseason week and no regular week; a TBD slot
  becoming a real team updates the row; the schedule entry is gated on phase.

### Slice 2 — the weekly cadence goes dark in the postseason

- `pickem:publish-slates` and the lobby spawn and stocking sweeps no-op, with
  a line saying so, while the phase is postseason. Gate on
  `CfbCalendar::phase()`, never on a date.
- `/picks` and `/lobby` send people to `/bowl` while `BOWL_OPEN` is on and the
  phase is postseason. Group 52's clubhouse keeps its season and gains one
  card pointing at the bowl pick'em. Nothing about that group's data changes.
- `PickemPreflight` will read red all postseason (it wants 15 lined Saturday
  games). Either teach its rows the postseason or pause the advisor routine
  until Jan 26, or it will file that red row weekly.
- Tests: a sweep run in the postseason creates no slate row and no room; the
  same run in the regular season is unchanged.

### Slice 3 — passwordless sign-in, stage one

**The service.** One class under `app/Services` wrapping Twilio Verify with
Laravel's `Http` client — two calls, start a verification and check a code. No
new Composer dependency. Confirm the endpoint and field names against Twilio's
current Verify documentation before coding; do not work from memory. Config
under `services.twilio`; unset config means the door reports that sign-in is
unavailable. Every test uses `Http::fake()`.

**The schema.** `users.email` and `users.password` become nullable. A null
password means the account has none — never a random hash standing in for one.
Phone is already stored E.164 with `phone_verified_at`; `App\Support\PhoneNumber`
normalizes and refuses to guess, and stays the only normalizer.

**The door.** One Livewire screen: mobile number, then the six-digit code
(`autocomplete="one-time-code"` so phones fill it). After an approved code:

| Who | What happens |
|---|---|
| Signed in already | The number is linked to THIS account. If another account holds it, refuse with a sentence; never merge silently |
| Guest, number matches a verified phone | Signed in to that account |
| Guest, unknown number | Asked for first and last name, then the account is created, `Registered` fires, and they are signed in with `remember` |

**One seam for "verified".** Add `User::isVerified()`: a verified phone OR a
verified email. The bowl actions use it. The weekly actions keep
`hasVerifiedEmail()` until January — they are dark, and their gates are pinned
by rules and tests that should move in one deliberate pass.

**Everything that assumed an email.** Sweep every reader of `$user->email`:
the verification mail on `Registered` (skip when there is no email), mail
routing, the newsletter and digest, the unsubscribe link, the verification
reminder command, the Filament user table. `prunable()` and the reminder must
both treat a verified phone as verified.

**Abuse.** A public endpoint that sends texts is a way to spend the owner's
money. Named rate limits per number and per IP on both send and check; accept
+1 numbers only; answer the same way whether or not the number has an account;
regenerate the session on sign-in.

**What stays for now.** The email and password form remains on the login
screen underneath "Text me a code", for existing accounts. The Filament login
is untouched. `/register` and the header "Sign up" go to the new door.

Tests: all three rows of the table above; a wrong and an expired code; the
rate limits; a phone-only account survives `model:prune`; a null-email account
receives no mail and breaks no mail job; Twilio unset fails closed. The
existing suites in `tests/Feature/Auth` and `tests/Feature/Onboarding` stay
green and stay whole in this stage — the password paths still exist. Deleting
their password tests is January's work and needs the user's approval then.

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
- **Points.** `TIER_POINTS = [1 => 20, 2 => 12, 3 => 8, 4 => 5, 5 => 5, 6 => 2]`
  and `UPSET_BONUS = 2` on tier 6 only, paid when the game is complete, the
  picked team won, and it is not the frozen favorite. No frozen favorite, no
  bonus. No Lock, no Tallboy, no Bear.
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
  - Freezes a line where one exists and none is frozen.
  - Re-runnable after each sync. It adds, it never removes, and it never
    changes the tier of a game that has picks.
  - `--dry` prints every game, its tier, its points, its line and any
    placeholder kickoff. Run it against real data and read it before `--force`.
- **`MakeBowlPick`** — a new action with its own gates, leaving `MakePick`
  alone: signed in, `isVerified()`, seated in the house group, slate published,
  both teams known, not kicked off, team is in the game. No handle. No XP this
  year. `Pick::visibleTo()` keeps picks private until kickoff.
- Tests: every tier's payoff; the upset bonus's four conditions, each broken
  back; a tie mid-game; a TBD game refuses a pick and accepts one once teams
  land; the builder's idempotence; a weekday bowl grades live off
  `GameScoreChanged`.

### Slice 5 — Bowl Groups and joining

- A Bowl Group is a `groups` row of kind `bowl` with a name, a code and
  members, and **no contest of its own**. Its leaderboard is the house slate's
  entries filtered to its members. A person in two groups picks once.
- `JoinBowl` seats a person in the house group, and in the Bowl Group when a
  code came with them. `CreateBowlGroup` takes one field, a name, and seats
  the creator. Neither goes through `CreateGroup` or `JoinGroup`, whose gates
  and side effects (mode choice, handle, first-group XP, room caps) do not
  apply.
- Routes: `/bowl` and `/bowl/{code}`, public. A dead code says so on the
  page; it is never a 404. The existing `/join` machinery is not touched.
- The share affordance reuses what exists: `navigator.share()`,
  `InviteTemplates`, `QrCode`.
- Tests: joining by code seats both; a signed-in member opening a code never
  sees the door; a group's board shows only its members; creating a group
  needs only a name.

### Slice 6 — the one screen

`resources/views/livewire/bowl.blade.php`, designed at 390px.

- **Guest:** the group's name when a code is present, one line of pitch, the
  door inline, and the slate below it read-only.
- **Three tabs, no more** (`x-plate` throws past three): Picks, Standings,
  Groups.
- **Picks:** games by day, the next unpicked game first, played games folded
  away. Each card: bowl name, tier and what it pays, the frozen line, the
  upset chip on the Undercard underdog. A tap saves; there is no submit. A TBD
  game says when its teams are decided and cannot be tapped. A running count
  of picks made out of games available.
- **Standings:** Overall and each of my Bowl Groups. Rank, name (first name
  and last initial; handles are not required here), points, correct of
  played.
- **Groups:** my groups with their share links, and "Start a group".
- **After the first picks,** one dismissible card asks for an email for
  game-day reminders and runs the existing verification mail.
- The text opt-in box on the door is unchecked by default and writes
  `sms_opt_in` and `sms_opted_in_at`. Consent stays three separate claims
  (`docs/operations.md`).
- Chrome rules hold: no `<flux:select>`, nothing scrolls horizontally,
  Bootstrap Icons as children, every loop child keyed.
- Verify with `/__device?path=/bowl&w=390,768&h=800` in light and dark, and
  assert end states rather than animations.

### Slice 7 — existing members: a season wrap now, a personal link at launch

This is the answer to the duplicate-account risk. An existing member has an
email account and usually no phone on file. If they meet the phone door signed
out, they will make a second account. The fix is to have their number on their
account **before the door opens**, so the door recognizes them, and to never
send them to the door at all.

There is no broadcast tool in the app: every notification is purpose-built.
`GroupsMerged` is the precedent to copy — one announcement, `database` always,
`mail` for a verified email, push where a subscription exists.

**The signed link, built first because both sends need it.** A route that
signs a person in to **their own** account from a signed URL valid seven days,
then lands on one of a fixed list of destinations (the phone prompt, `/bowl`).
Refuse it for admins; they use the panel. An emailed link opens a browser
where the member is usually signed out, and without this the first thing the
message does is ask for the password it is announcing the end of.

**7a — the season wrap, ahead of launch.** `pickem:season-wrap {--dry}
{--user=}`, sent to every existing verified account. One message, one ask:

- Thank you for the season.
- Bowl Pick'em opens Sunday: every bowl, one slate, pick the winner.
- **The one button: add your mobile number.** One sentence of why — sign-in is
  moving to a texted code — and no more. The full explanation belongs on the
  login screen when it is real, not in a message a week early.
- Push and the inbox carry it to the installed app, where the member is
  already signed in. Mail carries the signed link.
- It does not switch on text reminders. `sms_opt_in` is its own consent and
  stays whatever the member set.

Where the button lands depends on what can verify a phone that day. Before
slice 3 is merged it is Account's existing phone section, which sends its code
through Vonage — usable only if the test in "What the user has to provide"
passed. After slice 3 it is the new link-your-phone prompt on Twilio Verify.
Both write the same `phone` and `phone_verified_at`, so nothing collected
early is thrown away. **If Vonage does not deliver in production, do not send
7a until slice 3 is merged:** a button that dead-ends is worse than a message
two days later.

A draft of the Medium register, for the founder to edit; Mild and Spicy are
written with it, through `Voice`:

> **Thanks for the season. Bowls are next.**
> Thanks for playing this year. Bowl Pick'em opens Sunday: every bowl, one
> slate, pick the winner. No spreads to sweat.
> One favor first — add your mobile number. Passwords are on their way out,
> and soon you will sign in with a texted code instead.
> **[Add my number]**

Whether it also says that championship week never got a slate is the
founder's call. The recommendation is one plain sentence owning it: these are
people who noticed.

**7b — the opening, at launch.** `pickem:bowl-invite {--dry}` sends the same
audience "Bowl Pick'em is open" with the signed link to `/bowl`. A member who
still has no phone on file gets one skippable prompt on arrival.

**Two sends, not a drip.** After the opening, the only thing these members
hear is slice 8's game-day reminder, and only on a day they have open picks.

Also in this slice:

- A signed-in user never sees the door, on any bowl route.
- The door carries one quiet line for anyone who slips through: "Played this
  season? Sign in with your email." It leads to the existing login.
- If a duplicate happens anyway, repair it by hand before it holds picks. No
  merge tool is being built for nineteen people.
- Tests: the link signs in the right account and no other; it expires; it is
  refused for an admin; an unknown destination is refused; `--dry` sends
  nothing; a second run does not send twice; linking a phone already held by
  another account is refused.

### Slice 8 — game-day reminders

- `pickem:bowl-remind`, each morning ET on a day with a bowl kickoff. The
  audience is house-group **members** with a pickable, unpicked game today —
  memberships, never entries, or it reminds only people who already played.
- One per person per day, enforced by a key, not by the slate's stamps.
- Channels: text through the existing Vonage channel for a verified phone with
  consent; mail for a verified email on the pick'em list; push where
  subscribed; the inbox always. Twilio Verify sends sign-in codes only.
- Tests: a member with every game picked hears nothing; a second run the same
  day sends nothing; no consent means no text.

## After launch, by the date it is needed

| By | What |
|---|---|
| Dec 19 | Confirm the evening sync puts quarterfinal teams on the slate the night the first round ends |
| Jan 15 | The tiebreaker: combined points in the title game, asked when that game becomes pickable. `EnterTiebreaker` gates on a handle; this needs its own action |
| Jan 26 | Settlement: one run after the title game is final, then the announcement |
| January | Stage two of passwordless: move every gate to `isVerified()`, convert the Home sign-up wizard and the Filament login, delete the password, reset and confirm screens |

## Not building

Tallboys, the Lock and the Bear. XP or currency for bowl picks. Talk for Bowl
Groups. Tours, the team picker and the handle claim on any bowl path. A lobby.
Account merging. A new `UxSignal`.

## Schedule

| Day | Work |
|---|---|
| Tue Dec 8 | Confirm matchups landed. Test a Vonage code on Account. Slice 0. Slice 1 |
| Wed Dec 9 | The signed link and slice 7a. Slice 3. Slice 2 |
| Thu Dec 10 | Send the season wrap (as soon as a phone can be verified in production). Slice 4. Dry-run the builder on real data |
| Fri Dec 11 | Slices 5 and 6 |
| Sat Dec 12 | Slices 7b and 8. Device pass. Rehearse in production with `BOWL_OPEN` off, as an admin |
| Sun Dec 13 | Open it. Send the opening. The founder texts the group links |
| Tue Dec 15 | First kickoff, 5:30pm ET |

This is a full week and the sign-in change is the largest risk in it. **If
slice 3 is not merged by the end of Thursday, stop and say so** rather than
compressing the contest slices behind it. If something has to go, cut in this
order: the upset bonus, the email ask, text reminders. Self-serve groups go
last; they are the only way this reaches anyone the founder does not text.

## How we will know

No new instruments. A `pickem:bowl-status` command reading tables, zero
requests: house-group seats per day, accounts created through the phone door,
players with one pick and with ten, picks per game day, Bowl Groups and their
sizes. CFB-162 has to be fixed first or the existing activity numbers will
overstate all of it.

## Open questions for the user

1. **The Home sign-up wizard.** It collects a password as its last step and is
   pinned by `GuidedSetupTest` and the wire-key rules. Recommendation: leave it
   until January and point the header "Sign up" at the new door now.
2. **Is the Vonage number carrier-approved in production?**
3. **Success, in numbers, written down before launch.** A suggestion to argue
   with: 40 players with a pick by Dec 20, 25 of them new accounts, and 60% of
   those still picking on Jan 1.
4. **The advisor routine during bowl season:** pause it, or accept weekly
   preflight noise.
5. **The season wrap's copy:** the draft in slice 7a, and whether it owns
   that championship week had no slate.

## Rules to record when the work lands

With Boost's `record-rule`, not by hand:

- Bowl mode is straight-up; every other mode stays against the spread.
- A bowl slate has a null `saturday`; every weekly reader must leave it alone.
- The bowl line is frozen once and is information plus the upset bonus, never
  a grading line.
- `isVerified()` is a verified phone or a verified email; a phone-only account
  is never pruned.
- Twilio Verify is sign-in only; reminder texts are Vonage.

`docs/game-modes.md`, `docs/roadmap.md` and `docs/product.md` each state
something this plan overrides (against-the-spread only, the postseason left in
2016, verification and the handle before a pick). Update them with the user's
go-ahead once the slices are merged.

## Next season

Groups persist year-round and a regular-season group plays a bowl finale. This
year's shape already allows it: the bowl slate is one house slate, and a
group's board is a filter over it by membership, so next year an existing group
gets its bowl board without a second slate or a second set of picks. The Bowl
Group kind is this season's shortcut and can be retired then.
