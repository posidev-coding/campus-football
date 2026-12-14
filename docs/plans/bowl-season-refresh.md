# Bowl season refresh: a simpler app and one real winter skin

Planned and approved by the founder on Sun Dec 13, 2026. Written to be built by
a fresh session at each checkpoint: everything a session needs is here or cited.
It amends [bowl-pickem.md](bowl-pickem.md), which still governs the game itself.

**The look to build:** [bowl-season-refresh-mockup.html](bowl-season-refresh-mockup.html).
Open it in a browser. It shows Home, Picks and Standings on a phone in light and
dark, and Home on a desktop. Its scene and lights are written to be lifted.

## Status

| Checkpoint | What | Branch | State |
| --- | --- | --- | --- |
| 1 | The look | `bowl-refresh-1-look` | Merged: [PR 278](https://github.com/posidev-coding/campus-football/pull/278) |
| 2 | Tabs and Standings | `bowl-refresh-2-tabs` | Merged: [PR 279](https://github.com/posidev-coding/campus-football/pull/279) |
| 3 | Home | `bowl-refresh-3-home` | Merged: [PR 280](https://github.com/posidev-coding/campus-football/pull/280) |
| 4 | Compact cards and live scores | `bowl-refresh-4-picks` | Merged: [PR 282](https://github.com/posidev-coding/campus-football/pull/282) |
| 4b | Last-minute changes (unplanned) | `bowl-refresh-5-last-minute` | Merged: [PR 283](https://github.com/posidev-coding/campus-football/pull/283) |
| 4b | Changes after the first test mail and the first live invite (unplanned) | several | Merged: PRs [284](https://github.com/posidev-coding/campus-football/pull/284), [285](https://github.com/posidev-coding/campus-football/pull/285), [286](https://github.com/posidev-coding/campus-football/pull/286), [287](https://github.com/posidev-coding/campus-football/pull/287), [288](https://github.com/posidev-coding/campus-football/pull/288), [289](https://github.com/posidev-coding/campus-football/pull/289) |
| 5 | Production check, then the invite | none | **Done Dec 13.** Both invites are out; see the notes |

**How a checkpoint works.** One session, one pull request. Start from an
up-to-date `main` after the previous PR has merged. The last commit updates the
row above with the PR link and adds anything the next session must know under
[Notes between sessions](#notes-between-sessions). The session then opens the PR
and gives the founder the next prompt from this file. The founder does every
merge, and every merge to `main` deploys.

## Context

Bowl Pick'em works, but the app around it still looks and reads like the regular
season, and the seasonal skin landed flat. The invite has not gone out. The first
kickoff is **Fri Dec 18, 11:00am ET**.

**Why the skin fails.** It only paints the header and tab bar. The "snow" is a
navy scallop hanging off the header, with a white edge nobody can see on a white
page, so it reads as torn paper. Evergreen on navy is mud. The sprig reads as a
radish. The page under it is plain white with blue buttons.

**Why the app isn't simple.** Home stacks about ten unrelated blocks and two
competing sign-ups. League holds a tab nobody uses, while the bowl standings and
groups hide behind a second row of tabs inside `/bowls`. The pick list is about
10,700px tall at 786px wide, live games sit folded at the bottom, and scores
there never refresh.

**Decided by the founder, Dec 13:**

| Question | Answer |
| --- | --- |
| Look | **Night game**: snowy stadium, floodlights, pines, a string of lights that tracks your picks |
| Tabs | **Home · Picks · Standings · Scores · Account**. League comes back by itself after the bowls |
| Home | Picks, next games, standings, groups. **Nothing else** |
| Invite | **Waits for all four PRs**, aiming for Mon Dec 14 |

## Two switches, kept apart

- `Bowl::isOpen()` (config `cfb.bowl_open` plus the calendar) decides the
  **structure**: tabs, Home, Standings.
- `Skin::current()` (config `cfb.skin`) decides the **look**.
- With both off, the regular-season app renders exactly as it does today.
  `phpunit.xml` pins both off, so the existing suite is that check.
- With the bowl open and no skin, every screen still works. The scene renders
  nothing and its place is a plain dark band.

## The design

**The page is the snow.** Every screen opens on a night sky that ends in a
snowbank drawn in the page's own color, so the content sits on the field.

**The lights are the scorecard.** One bulb per slate game, in kickoff order:
hollow = not picked, gold = picked, green = won, red with no glow = lost. A tap
lights a bulb. The string is `aria-hidden` and always sits beside the same fact
in words ("12 of 37 picked"). **Bulbs stay in the string.** The founder tried one on
each pick card and dropped it: too many contrasting colors.

**A picked team is a small snowy night.** Its tile fills with the team color as the sky,
with a few flakes falling and a drift in the bottom right corner. In dark mode the tile
stays neutral with a light border, as it is today, and gets the same snow.

**No Christmas words or objects.** Snow, pines, floodlights, a goalpost. It holds
through the title game on Jan 25, so there is no second skin and no Dec 27 switch.

| Token | Light | Dark | Used for |
| --- | --- | --- | --- |
| sky | `#08162e → #123560 → #2f6491 → #7aa7c4` | same | scenes |
| chrome | `#0b1d3a`, quiet `#a9bdd6`, active `#ffd166` | same | header, tab bar, sticky count |
| page (snow) | `#f4f8fc` | `#0a1628` | page and snowbank edge |
| far snow | `#cfe0ef` | `#1d3352` | the drift behind the bank |
| card | `#ffffff` | `#13233b` | cards, tables |
| berry | `#b3142f`, white text | same | the one primary button |
| link | `#0b5c96` | `#7fb8e6` | text links, quiet actions |
| pine / gold | `#14513a` / `#f2b441` | same | group card and its button |

Flux split: `--color-accent` = berry (buttons), `--color-accent-content` = link
(text links), so prose never goes red.

---

## Checkpoint 1: The look

**Touches:** the skin, the layouts, mail, the link preview. Leaves `Navigation.php`
alone, and in `bowl.blade.php` changes only `mount()`, to set the link preview.

- **`resources/css/skin.css`**: rewrite. Keep what works: unlayered, every
  selector gated on `:root[data-skin]`, tokens re-pointed on
  `body > :not([data-boot-splash])`, no `!important`. Remove the snowcap, sprig,
  evergreen chips and old lights.
- **`app/Support/Skin.php`**: `NAMES` becomes `['holiday']`, so production's
  current value keeps working. Drop `WINTER` and `ORNAMENTS`. Update `COLORS`
  (mail and `theme-color` read it) and add `berry` and `pine`. `SkinTest` holds
  `COLORS` and the stylesheet together.
- **New `resources/views/components/skin/scene.blade.php`**, sizes `hero` and
  `strip`: lift `scene()` from the mockup as static SVG. One 1440-wide drawing
  with the goalpost, both towers and the near pines inside the middle 390, so a
  phone and a desktop crop the same art (`xMidYMax slice`). The snowbank fill is
  the page color. Only the snowbank may touch the bottom edge, or a hairline of
  sky shows under it. Renders nothing without a skin.
- **Snowfall**: the skin's only animation. It falls between the copy and the
  snowbank and never crosses type. Still under reduced motion.
- **Header** (`components/layouts/app.blade.php`): a night bar painted full-bleed
  from the same element (`box-shadow: 0 0 0 100vmax` with
  `clip-path: inset(0 -100vmax)`), because the header sits inside the
  `max-w-7xl` wrapper and shows white gutters on wide screens today. Active item
  is gold type with no chip. The snowbank is drawn *inside* its bottom edge.
- **Full-bleed scenes** need `overflow-x: clip` on the layout root, never
  `hidden`: `hidden` breaks every sticky bar in the app.
- **Tab bar**: styled through the existing `data-skin-chrome="tabs"`.
- **Leave the pick cards alone here.** The snowy night on a picked team comes
  with the new card in checkpoint 4; today's stacked rows have no room for it.
- **`bowl-hero` and the current Home teaser** take the new band, so this PR looks
  finished on its own.
- **Auth layout**: the `strip` scene. Held-address players land there from the
  emailed link.
- **Mail** (`views/vendor/mail/html/{header,button,layout}.blade.php`): new
  colors, and a PNG of the scene in the header, because Gmail strips SVG. Export
  it from the same SVG to `public/brand/skin/`; no converter is installed here,
  so use headless Chrome. With no skin, mail is unchanged byte for byte.
- **Link preview**: a night-game 1200×630 for `/bowls` and `/bowls/{code}`, set
  through the third argument of `PageMeta::set()`. Group links travel by text, so
  this card is many people's first look.
- Keep `x-skin.ornament` as a component that renders nothing. Checkpoint 4
  deletes it with its last calls in `bowl.blade.php`.

**Done when:** every screen in the [screen list](#screens-to-check) looks right
with the skin on, nothing changes with it off, and contrast is at least 4.5:1 for
all type.

**Prompt:**

```text
Build checkpoint 1 ("The look") of docs/plans/bowl-season-refresh.md in this repo.

Read that file first, then open docs/plans/bowl-season-refresh-mockup.html in a browser: it is the approved look. Both files start out uncommitted: if they are missing from your checkout, move them, and the one-line change to bowl-pickem.md beside them, over from /Users/taylor/Development/Posidev/campus-football/docs/plans/ (move, so the main checkout can pull later). Commit them first. I approved the plan on Dec 13, including the test replacements it lists, so start building and don't re-plan it.

Work on branch bowl-refresh-1-look from an up-to-date main. Stay inside checkpoint 1's scope. Follow CLAUDE.md and the matching .ai/rules files, and do the plan's "Verification for every PR" steps. Show me phone screenshots in light and dark before you call it done.

When it's finished: update the Status table and "Notes between sessions" in the plan, commit, push, open the pull request, and don't merge it. Then give me the checkpoint 2 prompt from the plan to paste into a fresh session.
```

---

## Checkpoint 2: Tabs and Standings

**Needs:** checkpoint 1 merged.

- **`app/Support/Navigation.php`** while `Bowl::isOpen()`: add area `board`
  (label Standings, route `bowl.standings`) after Picks, and mark `league` as
  `hidden`. Add `Navigation::tabs()` (areas that are not hidden) and loop it in
  `bottom-nav` and `area-nav`. League **stays in `areas()`**: its pages keep their
  section strip, `Scope::areaOf()` keeps its memory, and `ActivityArea` keeps
  classifying its views.
- **`app/Enums/ActivityArea.php`**: `'board' => self::Picks` in `fromKey()`. No
  new bit and no migration. `ActivitySchemaTest` sweeps the nav keys.
- **`routes/web.php`**: `/bowls/standings` (`bowl.standings`), declared **before**
  `/bowls/{code}`. Codes are exactly 8 characters and "standings" is 9, so they
  cannot collide. Add its key to `Rail::MAP` as `[]`.
- **New `app/Livewire/Concerns/PlaysBowl.php`**: move from `bowl.blade.php` what
  three screens share: `available`, `house`, `slate` with `TEAM_COLUMNS`,
  `mySeat`, `counts`, `deadlineLabel`, `myPicks`, `myGroups`, `seat()`, `pick()`,
  `refusals`. `pick()` still writes only through `MakeBowlPick`.
- **New `app/Livewire/Concerns/OpensBowlDoor.php` and
  `resources/views/partials/bowl-door.blade.php`**: the three fields, `enter()`
  through `EnterBowlDoor`, and the "link sent" state.
- **New `resources/views/livewire/bowl-standings.blade.php`**, top to bottom:
  1. Your line: `x-you-strip` ("3rd of 24 · 11 of 14 · 36 pts").
  2. `x-filter-menu`: Everybody, or one of your groups (`?group=CODE`).
  3. The table from `BowlBoard::rows()`, with the existing Unconfirmed mark.
     Before the first final it says how many are in and when the first game kicks
     off, both read from the data.
  4. With a group selected, its `x-invite-panel`. With Everybody, "Start a group"
     through `CreateBowlGroup`.
  5. Regular-season groups, as today's link rows (`Seats::for()->privateGroups()`).
  - A guest sees the table and a button to the door.
- **`/bowls`** loses its inner tabs and is only the pick list. Old
  `?view=standings` and `?view=groups` links redirect to `/bowls/standings`.
  `createGroup` lands on the new group's standings.
- **`PickemPulse::needsAttention()`**: while the bowl is open, the Picks dot means
  "you have an unpicked game kicking off within 24 hours". Eligibility is
  `Bowl::entryCounts()`, not `hasVerifiedEmail()`. Same five-minute cache, cleared
  by a bowl pick.

**Done when:** the five tabs show on phone and desktop while open, League pages
still work by URL with their own strip, and a closed bowl shows the old tabs.

**Prompt:**

```text
Build checkpoint 2 ("Tabs and Standings") of docs/plans/bowl-season-refresh.md in this repo.

Read that file first, including "Notes between sessions" for what checkpoint 1 left you, then open docs/plans/bowl-season-refresh-mockup.html in a browser: it is the approved look. I approved the plan on Dec 13, including the test replacements it lists, so start building and don't re-plan it.

First confirm checkpoint 1's pull request is merged into main; if it isn't, stop and tell me. Work on branch bowl-refresh-2-tabs from an up-to-date main. Stay inside checkpoint 2's scope. Follow CLAUDE.md and the matching .ai/rules files, and do the plan's "Verification for every PR" steps. Show me phone screenshots in light and dark before you call it done.

When it's finished: update the Status table and "Notes between sessions" in the plan, commit, push, open the pull request, and don't merge it. Then give me the checkpoint 3 prompt from the plan to paste into a fresh session.
```

---

## Checkpoint 3: Home

**Needs:** checkpoints 1 and 2 merged.

- **`resources/views/livewire/home.blade.php`**: one branch. While the bowl is
  open it renders `<livewire:bowl-home />` and none of the blocks below.
  Otherwise it is today's markup, untouched. Remove the bowl-only branches this
  retires, including the bowl half of `x-pickem-teaser`.
- **New `resources/views/livewire/bowl-home.blade.php`** (uses `PlaysBowl` and
  `OpensBowlDoor`). Signed in, top to bottom:
  1. **Scene hero**: lockup, a search button that opens the existing search panel,
     the string of lights, one headline, one line under it, then **one** button on
     the snow.
  2. The confirm-email band or the "you're confirmed" row, only when they apply
     (existing `verify-callout` with the bowl body keys).
  3. **Up next**: up to three games you can pick right there, live ones first. The
     list is frozen per visit (`openedAt`), so a pick never moves it.
  4. **Standings**: the top three plus your row, linking to the tab.
  5. **Play your own people**: your group's invite, or "Start a group".
  6. One quiet row: News · Teams · League stats.

| State | Headline | Button |
| --- | --- | --- |
| No picks | "37 games. None picked." | Make your picks |
| Some picked | "12 lit. 25 to go." | Keep picking |
| All picked | "All 37 lit." | Invite your people |
| Games on now | "2 games on right now." | Follow along |
| Results in, picks open | "11-3. 3rd of 24." | Pick the next games |
| Nothing open | "11-3. 3rd of 24." | See the standings |

- **Guest Home**: a shorter scene with the pitch, then the door itself, with its
  button on a phone's first screen. Then three read-only games and "All 44
  games". This is the only sign-up on the page.
- **Header and login while open**: "Sign up" (`layouts/app.blade.php`) and login's
  "Create an account" go to the bowl door. `/register` keeps working by URL.
  Wallet chips leave the header and Home. The onboarding wizard and the guided
  tour are not mounted, so Account's "Replay the tour" link hides too.
- **`Rail::panels()`** returns `[]` for Home while open. At `lg`, Up next sits left
  and standings plus groups sit right.
- **New `resources/views/components/bowl-lights.blade.php`** with
  **`app/Support/BowlLights.php`** (slate plus your picks to
  `open|picked|won|lost|missed` per game). Flex bulbs on a wire, as in the
  mockup, so it fits any width. It is information, so it renders with no skin
  too. A game with no teams yet is a smaller hollow bulb. A missing result is
  never drawn as a loss.

**Done when:** every state in the table is tested and looks right, a guest can
join from Home, and Home is unchanged with the bowl closed.

**Prompt:**

```text
Build checkpoint 3 ("Home") of docs/plans/bowl-season-refresh.md in this repo.

Read that file first, including "Notes between sessions" for what checkpoints 1 and 2 left you, then open docs/plans/bowl-season-refresh-mockup.html in a browser: it is the approved look. I approved the plan on Dec 13, including the test replacements it lists, so start building and don't re-plan it.

First confirm the pull requests for checkpoints 1 and 2 are merged into main; if not, stop and tell me. Work on branch bowl-refresh-3-home from an up-to-date main. Stay inside checkpoint 3's scope. Follow CLAUDE.md and the matching .ai/rules files, and do the plan's "Verification for every PR" steps. Show me phone screenshots of Home as a guest, with no picks, with some picks and with results, in light and dark, before you call it done.

When it's finished: update the Status table and "Notes between sessions" in the plan, commit, push, open the pull request, and don't merge it. Then give me the checkpoint 4 prompt from the plan to paste into a fresh session.
```

---

## Checkpoint 4: Compact cards and live scores

**Needs:** checkpoints 1 to 3 merged. **Build live scores first.** If time runs
short, the compact card is the part to cut: the old card works, and scores must
refresh by Friday's kickoff.

- **Live scores**: `wire:poll.30s.visible` on Picks, Standings and Home, only while
  a slate game is live or kicks off within the hour. The scoreboard's poll is the
  pattern. It reads our own tables and adds no ESPN requests.
- **Standings reads**: `BowlBoard::rows()` is uncached and every poll would
  recount it. Read it through `Remember::orSource` for 30 seconds, as plain arrays
  with no models in the cache.
- **`resources/views/livewire/bowl.blade.php`**: the **sticky night bar** holds the
  lights and "12 of 37 picked", so a bulb comes on in view as you tap. A short
  scene strip sits under it and scrolls away.
- **Order**: On now, To pick, Picked, Played (folded). Live games are no longer at
  the bottom.
- **`resources/views/components/bowl-card.blade.php`**: the two teams side by side
  in one row. Bowl name and points on top, kickoff and line below. Target about
  120px, from about 218px. **Every team shows its real logo** through
  `x-team-logo`, as in the mockup; a team with none keeps that component's blank
  circle, never an initial. Light mode: a picked logo sits on a white puck over the
  team color. Dark mode un-brands as it does today: neutral tile, light border, the
  team's dark logo, no puck. Names wrap to two lines rather than clip. Keep
  `data-picked` as the one owner of the picked look, the optimistic tap, the
  refusal and failure rows, and the stated-line rules in the card's own header
  comment. "Lines move until kickoff" is said once over the list, not on 37 cards.
- **A picked team is a snowy night** (`NIGHT` in the mockup), in `skin.css`, keyed to
  `[data-skin]` and `data-picked="true"`. **Snow never touches type:**
  - Flakes live only in the space left between the words and the tile's edge, so a long
    name gets fewer or none. They go away once there is a score, because a flake beside
    "20" reads as a decimal point.
  - The drift sits under the last line and the score is centered above it. White digits
    on a white drift would vanish.
  - The front drift is slightly blue, so the tile keeps its corner on a white card.
  - It falls (founder, Dec 13; it held still at first). See ui-system.md.
- **A tap moves nothing.** Team names keep one weight, picked or not, because a bolder
  name can wrap and push the list down.
- Won and lost stay where they are today, beside the points in the card's header. The
  mockup's "Game card states" row shows upset picked, live, won and lost.
- On a picked tile "+2 upset" takes the tile's text color, because red on a team color
  can't be read. Beside a score it shortens to "+2".
- Delete `x-skin.ornament` and its last calls.

**Done when:** a tap lights a bulb without moving the list, live scores change
with no reload, and nothing polls on a day with no games.

**Prompt:**

```text
Build checkpoint 4 ("Compact cards and live scores") of docs/plans/bowl-season-refresh.md in this repo.

Read that file first, including "Notes between sessions" for what checkpoints 1 to 3 left you, then open docs/plans/bowl-season-refresh-mockup.html in a browser: it is the approved look. I approved the plan on Dec 13, including the test replacements it lists, so start building and don't re-plan it.

First confirm the pull requests for checkpoints 1 to 3 are merged into main; if not, stop and tell me. Work on branch bowl-refresh-4-picks from an up-to-date main. Build live scores before the compact card. Stay inside checkpoint 4's scope. Follow CLAUDE.md and the matching .ai/rules files, and do the plan's "Verification for every PR" steps. Show me phone screenshots of the pick list before, during and after a game, in light and dark, before you call it done.

When it's finished: update the Status table and "Notes between sessions" in the plan, commit, push, open the pull request, and don't merge it. Then give me the checkpoint 5 prompt from the plan to paste into a fresh session.
```

---

## Checkpoint 4b: Last-minute changes

Unplanned. The founder asked for these on Dec 13, after checkpoint 5's guest
check and before any mail.

- **One prize, one contest that pays it.** What everybody is in is now called the
  **Stocking Stuffer Bowl Challenge** (`Bowl::CHALLENGE`), and first place wins a **$25
  Amazon eGift card** (`Bowl::PRIZE`) that the founder sends to the winner's email
  address. `x-bowl-challenge` says so on Home, at the door, on Standings and in the
  welcome. A private group never wears that card: it wears its own name and a
  line saying the prize is not here.
  Since the first test mail, every line about a private group also says "no prize"
  outright, in the app and in both mails.
  It was the "Global Bowl Challenge" for a few hours, until that mail's first test.
- **The opening mail, after its first test.** The prize sits in a gold panel, the
  button says "Let's go bowling", and starting a group of your own has a title and
  a paragraph to itself.
- **`/bowl` became `/bowls`**, with `/bowls/standings` and `/bowls/{code}`. The old
  addresses redirect for good, because mail already sent carries them.
- **One set of picks counts everywhere**, in the Challenge and in every group. It
  always worked this way; Home now says so.
- **The regular season's groups are archived** while the bowl is open: no screen
  offers one, and their addresses land on `/bowls`. Nothing is deleted, and they
  come back when the bowl closes. This replaces the season rows of checkpoint 2.
- **Standings lost its menu and the Challenge got its own page**, after the first
  live invite showed a page that was mostly prize card and form. Standings is a
  gold summary, then Your groups; `/bowls/challenge` has the prize, the rules and
  everybody. The summary stayed so that nobody lands
  on one and never finds the other.
- **The prize is drawn as a gold gift card**, in the app and in both invite mails.
- **The founder invites from the admin Users list**: tick people, see who gets what,
  send. It runs `pickem:group-invite`.
- **The pale blur under the iPhone's clock is fixed on every page**, by giving iOS
  a solid bar to copy. Moving one page's title down had changed nothing.
- **Picks is one list in date order.** To pick and Picked are gone: picking a game no
  longer moves it, and a Next button in the bar finds the next one to pick.
- **The lights stick on Home**, as they do on Picks.
- **No swearing in any bowl line**, in any register. `BowlChallengeTest` sweeps them.
- **Bowl links preview as the bowl**: title, prize and, on a group's link, the
  group's name. They used to carry the regular season's line.

## Checkpoint 5: Production check, then the invite

**Needs:** all four and 4b merged and deployed. The founder does the taps on a real phone
and sends the mail.

1. A new address goes from a group link to the door to a first pick, with nothing
   in between.
2. A held address gets its sign-in link and lands back on the bowl.
3. A pick lights its bulb and survives a reload.
4. The test invite's header and the texted link's preview both look right.
5. Then the personal invites (`pickem:group-invite`), and after them the opening
   mail to everybody else. [bowl-pickem.md](bowl-pickem.md) has the decision.

**Prompt:**

```text
Walk me through checkpoint 5 ("Production check, then the invite") of docs/plans/bowl-season-refresh.md in this repo.

Read that file first, then the sections of docs/plans/bowl-pickem.md about the opening mail and the friends-and-family group. Confirm all four checkpoint pull requests are merged into main and deployed. Look at production yourself as a guest and report anything wrong. Then give me the phone checks one at a time, and the exact commands for the test send and the real one.

Don't send any mail or change anything in production yourself: I run those. Afterward, update the plan's Status table and docs/plans/bowl-pickem.md to match what happened.
```

---

## Copy

Every new line goes in `app/Support/Voice.php` in all three registers, with no
literal jokes in Blade. New keys:
`bowl.home.{none,some,all,live,results,idle}`, `bowl.home.groups`,
`bowl.standings.waiting`, `bowl.lines.move`. Tone for `bowl.home.some`:

- **pg** "12 lit. 25 to go."
- **pg13** "12 lit. 25 to go. It's awfully dark out here."
- **r** "12 lit. 25 to go. This string won't light itself."

Roast the pick, never the person. Georgia appears in no copy, fixture or example.

## Tests this replaces

The founder approved replacing these on Dec 13, each with a test for the new
behavior. No other test may be deleted without asking.

- **Checkpoint 1, `SkinTest`**: the `winter` cases, the snowcap, sprig, lights and
  ornament cases, and "keeps cranberry to the holiday's two ornaments". The
  gating, no-skin markup, contrast and one-animation tests stay, with new values.
- **Checkpoint 2, `BowlScreenTest`**: the Standings and Groups tab cases move to a
  new `BowlStandingsTest`. In `BowlGroupsTest`, only "starts a group from the
  screen and lands on its link" changes.
- **Checkpoint 3, `PicksParedDownTest`**: the Home cases for the bowl teaser and
  the foot door while open. Every "gate off" case stays as it is.

New: `BowlStandingsTest`, `BowlHomeTest` (every state, guest, unconfirmed),
`BowlLightsTest`, nav and dot tests, poll on and off, old-link redirects.

## Rules and docs

- Read every matching file in `.ai/rules/` before editing, through its `index.md`.
  Run Boost `search-docs` before writing code.
- Three recorded rules change. Re-record them with Boost `record-rule` in the
  checkpoint that changes them, then check `git diff .ai/`, because it has
  misfiled rules before:
  - `layouts.md` (1): the skin may now draw scenes, and there is one skin name.
  - `css-feature.md` (1): where snow may fall.
  - `components-views-components-views-livewire.md` (3): Home's order while open.
- Docs: `ui-system.md` (1), `screens.md` (2, 3 and 4), and `bowl-pickem.md` (1),
  where the Dec 27 `CFB_SKIN` change is removed. Jan 26 stays the day to unset it.

## Verification for every PR

1. `php artisan test --compact --filter=…` on the affected files, then the full
   suite before opening the PR.
2. `vendor/bin/pint --dirty --format agent`, then `npm run build`.
3. In a browser with `BOWL_OPEN=true` and `CFB_SKIN=holiday` in the local `.env`:
   `/__device?path=/&w=390,768&h=800`, then again with `&dark=1`. Also 1440 wide,
   with no sideways scroll. The local database already holds a bowl house with a
   published slate, and `/__device/act-as/{user}` signs in as a local user.
4. Both switches off: Home, nav and headers match `main`.
5. Break it back where the bug would be a wrong default. For `BowlLights`, count a
   missing result as a loss and confirm the test fails.

### Screens to check

Home, `/bowls`, `/bowls/standings` (from checkpoint 2), `/bowls/{code}`,
`/scoreboard`, a game, `/standings`, a team, `/account`, `/login`.

## Schedule

| When | What |
| --- | --- |
| Sun Dec 13, tonight | Checkpoints 1 and 2 |
| Mon Dec 14, day | Checkpoints 3 and 4 |
| Mon Dec 14, evening | Checkpoint 5, then the invite |
| By Thu Dec 17 | Pick reminders (slice 8 of [bowl-pickem.md](bowl-pickem.md)), separate from this work |

## In reserve

**Shaded snow resting on the picked tile** (`SNOW` in the mockup, last row): the tile
stays flat team color and a drift of snow sits on its top edge. The founder likes it and
may switch to it later. Don't build it unless asked, and don't delete it from the mockup.
It would replace the snowy night, not join it. If it comes back, keep its pale blue
underside and hairline shadow, and leave 13px under the card's header: on a white card,
plain white snow reads as torn paper.

## Not in this plan

XP or currency for bowl picks, other people's picks, a theme picker, changes to
the regular-season Home, and any change to League beyond its tab.

## Notes between sessions

Each session adds what the next one needs and could not guess. Newest first.

- **Checkpoint 5, Dec 13. The invite is out, a day ahead of the plan.**
  - The founder ran every send. The test mail came first and led to #286. Then one
    personal invite from the admin Users list as a live test, which worked from the
    mail to a first pick, then the rest. Then `pickem:bowl-invite` with no
    `--groups`: **9 queued (9 inbox, 9 mail, 1 push)**, and 12 skipped as already
    invited to a private group or in one. Nobody got both.
  - Queued is what the command reports. Nobody has checked deliveries or bounces.
  - The founder's iPhone confirmed the last open question, the blur under the clock
    (#289). The other phone checks were not ticked off one by one: a held address
    getting its sign-in link has not been reported either way.
  - Next is slice 8 of [bowl-pickem.md](bowl-pickem.md), due Thu Dec 17, then
    CFB-162 before Friday's 11:00am ET kickoff.
- **Checkpoint 4b, Dec 13.** What the phone checks need:
  - The guest check of production passed: every bowl screen loads with no errors
    and no sideways scroll, 44 games from Fri Dec 18, 11:00am ET.
  - New to check on the phone: Home's lights stay stuck while it scrolls, and the
    text preview of a group's link names the group.
  - A tie for first goes to the closest guess at the title game's total points, and
    the Standings card says so. The place to make that guess is not built (due
    Jan 15).
  - The season thank-you was never sent. If it ever is, its standings button lands
    on `/bowls` while the bowl is open.

- **Checkpoint 4, Dec 13.** Compact cards and live scores are built. What
  checkpoint 5 needs:
  - Check on a real phone: the lights bar stays put while the list scrolls under
    it, a tap lights a bulb in view, and "Played" opens the fold and scrolls to it.
  - Scores refresh every 30 seconds on Picks, Standings and Home while a game is on,
    from an hour before kickoff until its line closes. The first real one to watch is
    Fri Dec 18, 11:00am ET. A page opened earlier than that hour and never touched
    starts on its next tap or reload, the same as the scoreboard.
  - Standings can be up to 30 seconds old. Your own first pick and joining a group
    show at once.
  - Not in the plan: a game that ends while you watch stays on top under "Just
    finished", and moves to Played on the next visit.
  - Not in the plan: beside a score the logo is a little smaller and the rank sits
    on the record line, so "Tennessee" fits on one line at 390px.
  - The mockup draws the lights on Standings too. They are only on Home and Picks,
    as the text of the plan says.
  - "12 of 37 picked" counts games that can still be picked. A game that kicks off
    leaves both numbers; its bulb stays.
- **Checkpoint 3, Dec 13.** Home is built: `livewire/bowl-home`. What the next ones
  need:
  - `BowlLights::for($slate->games, $this->myPicks)` and `<x-bowl-lights :lights>`
    are ready for the sticky bar; `:sag="10"` is the mockup's shallower string. The
    string needs a dark band and its count in words beside it (4).
  - Home has no poll. Its cards are the ids locked in `upNextIds` at mount, so a
    poll can refresh scores and moves nothing (4).
  - Home draws today's `x-bowl-card` with `when="date"`. Restyle the card and Home
    follows; check Home's `lg` column, about 520px wide, as well as 390 (4).
  - "Follow along" goes to `/bowl#bowl-played`, and the Played fold opens on that
    hash. When "On now" moves to the top, change the link in `bowl-home` and drop
    the fold's hash check with it (4).
  - `ReadsBowlStandings` is the one reader of `BowlBoard::rows()` for both screens,
    so the 30-second cache goes there. It hands out plain arrays already (4).
  - Shared by the bowl screens now: `partials/bowl-row`, `bowl-start`,
    `bowl-group-invite`, `bowl-verified`.
  - Reading Home takes no seat; the first pick does. `/bowls` still seats on arrival.
  - The founder cut a headline because the swear was only filler. Make the line
    work without the word first.
  - Not in the plan: the tab bar climbed the page during a pull to refresh. Fixed
    in `bottom-nav`, proven with iOS's numbers but not on a phone: check it (5).
  - The blur over the top of the installed app was put down to an open iOS bug
    (WebKit 301994). It was ours to fix: see "The status bar on an iPhone" in
    [ui-system.md](../ui-system.md).
  - This Mac has no Xcode, so nothing can be checked in the iOS Simulator.
- **Checkpoint 2, Dec 13.** The tabs and the Standings screen are built. What the
  next ones need:
  - `PlaysBowl` brings a `#[Locked] refusals`. `SearchLockedPropertiesTest` checks
    which locked names signed-out Home carries, so `bowl-home` will trip it (3).
  - `OpensBowlDoor` has two hooks: `doorGroup()` (the group to seat them in) and
    `here()` (where the emailed link lands). Home overrides `here()` (3).
  - The row formatting ("You", "Pat S.") and the tally live in `bowl-standings`,
    not in the trait. Home's top three needs them shared, not copied (3).
  - Until checkpoint 3 lands, League is reached only by URL and Home's blocks. The
    tour steps over the missing League tab.
  - `x-bowl-bar` is the night row on a seated screen. The lights go in it, above
    the strip. It isn't sticky; the running count under it still is (4).
  - `x-skin.scene` takes `:pines`. The strip's pines stand taller than its 74px of
    room, so words right above one need them lowered (the bar uses 0.6).
  - Bar and header share one sky through `:has([data-bowl-hero], [data-bowl-bar])`.
    Home's new scene joins that list, unless it uses `x-bowl-hero` (3).
  - At a fractional screen scale the door's band and the sign-in screen can show a
    faint line under the snowbank. The bar avoids it: the lower half of its
    background is the page's color. The same line would fix those two.
  - `bowlScreen()` and `bowlScreenPlayer()` moved to `tests/PickemFixtures.php`.
  - The unconfirmed band is on Standings too, where it says why a row is marked.
    The list in checkpoint 2 left it out.
- **Checkpoint 1, Dec 13.** The look is built. What the next ones need:
  - The scene is `<x-skin.scene size="hero|strip">`. It goes in a positioned,
    `isolate` host whose bottom padding is the scene's room: 204px for `hero`,
    74px for `strip`. skin.css sets that per host; a new host needs its own rule.
    Home's card has an override (96px, art at three quarters, no towers), because
    the towers ran into its words. One scene of each size per page: the SVG ids
    carry the size.
  - `:has([data-bowl-hero])` turns the header into the top of that sky and drops
    its snowbank. A new full-bleed scene under the header needs the same (3).
  - A seated reader's `/bowls` on a phone still opens on its tabs with no night
    above them. Only the door states have the scene (2).
  - Home's phone bar is `data-skin-chrome="brand"` on `x-home-nav`, rendered only
    with a skin. Keep it if Home's bowl branch keeps the bar (3).
  - skin.css fills a bordered, rounded panel that says no fill
    (`border border-zinc-200`, inside `main` or `aside`). It skips a pick side by
    its `data-[picked=true]:bg-…` class; check that after rewriting the card (4).
  - `x-skin.ornament` renders nothing, and `x-bowl-hero`'s `sprig` prop does
    nothing. Their last callers are in `bowl.blade.php` (4).
  - `components-views-components-views-livewire.md` still says ornaments hang in
    the bowl band. That half is wrong already; checkpoint 3 re-records it.
  - `record-rule` appends. Delete the old section by hand.
  - The mail picture and the link preview are exports of the scene. Redraw it and
    they need exporting again: `/__skin-art`, steps in its view. Only the
    preview's image is set, so its title is still "Campus Football".
  - The local `.env` now has `BOWL_OPEN=true` and `CFB_SKIN=holiday`.
- **Planning, Dec 13.** Nothing is built. The mockup embeds its team logos, so it
  opens offline; don't copy them into the app. Production already has
  `BOWL_OPEN` on and `CFB_SKIN=holiday`, so each merge is visible to anyone who
  finds the site, though nobody has been invited yet.
