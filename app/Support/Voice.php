<?php

namespace App\Support;

use App\Enums\ContentRating;
use App\Models\User;

/**
 * Copy that changes register with the reader.
 *
 * One resolver rather than `match ($rating)` scattered through Blade: three
 * levels across a growing pile of strings does not survive inline ternaries in
 * views, and a single map is also the only place you can see all three variants
 * of a line side by side — which is how you catch PG being written as a
 * punishment.
 *
 * Resolution falls DOWN the ladder, never up. `ContentRating::includes()`
 * already encodes that an R reader may be shown PG copy while a PG reader must
 * never see PG-13, so a line that only defines `pg` is safe to add and a line
 * that only defines `r` simply never reaches the people who did not ask for it.
 *
 * What belongs here: subtext, empty states, limits, confirmations — anywhere
 * the app is talking TO somebody. What does not: format rules and field labels,
 * where a joke between the reader and the instruction is just friction, and
 * anything on Scores or League, which report facts rather than address a person.
 */
class Voice
{
    /**
     * @var array<string, array<string, string>>
     */
    private const LINES = [
        'teams.subheading' => [
            'pg' => 'Pin your favorite. Their news leads your home page.',
            'pg13' => "Pin your favorite. They'll headline your home page — good week or bad.",
            'r' => "Pin your favorite. You'll hear about them either way.",
        ],

        'teams.empty' => [
            'pg' => 'No teams yet. Search above to add your first.',
            'pg13' => 'Nobody yet. Pick a team — bandwagons welcome.',
            'r' => "Empty. Pick somebody, even if you'll regret it by November.",
        ],

        'teams.no_matches' => [
            'pg' => 'No FBS team matches ":query".',
            'pg13' => 'No FBS team called ":query". Check the spelling.',
            'r' => 'Nobody in FBS answers to ":query".',
        ],

        'teams.at_limit' => [
            'pg' => 'All :max spots used — unfollow one to add another',
            'pg13' => "Roster's full at :max. Cut somebody first.",
            'r' => "Bench is full at :max. Somebody's getting cut.",
        ],

        'follow.limit' => [
            'pg' => 'You can follow up to :max teams. Unfollow one to make room.',
            'pg13' => "That's :max teams, which is your limit. Drop one to add another.",
            'r' => "You're at :max. Something's gotta give.",
        ],

        'home.follow_prompt' => [
            'pg' => 'Follow a team and their games, news and trends lead this page.',
            'pg13' => 'Follow a team and this page starts working for you — games, news and trends, front and center.',
            'r' => 'This page is better with a team on it. Pick yours and their games, news and trends take over.',
        ],

        'home.first_team' => [
            'pg' => 'Pick your team and this page fills in — records, trends, next games.',
            'pg13' => 'Pick your team. Records, trends, next games — all of it lands right here.',
            'r' => 'Pick your team. Records, trends, and every upcoming disaster — right here.',
        ],

        'home.another_team' => [
            'pg' => 'Room for :remaining more. Add a rival, or a team you just like watching.',
            'pg13' => 'Room for :remaining more. Add a rival — someone has to lose.',
            'r' => 'Room for :remaining more. Add a rival you enjoy watching suffer.',
        ],

        /*
         * The front door speaks to two audiences with two different promises.
         * A GUEST is being sold the whole app — signup included — and has no
         * content rating, so `line()` falls back to PG-13, the right register
         * for a first impression anyway. A signed-in reader with no teams is
         * being sold one thing: putting their favorite up top.
         */
        'onboarding.guest.heading' => [
            'pg' => 'Your teams, your season',
            'pg13' => 'Your season starts here',
            'r' => 'Your season starts here. Yes, even yours.',
        ],

        'onboarding.guest.body' => [
            'pg' => "Follow your teams, watch every score live, and be first in line for Pick'em. Signing up takes about a minute.",
            'pg13' => "Live scores, your teams up top, and Pick'em on the way. A minute to sign up, a whole season to argue about it.",
            'r' => "Live scores, your teams up top, Pick'em on the way. One minute to sign up, a whole season to be wrong in public.",
        ],

        // The front door once the flag is OPEN — "on the way" is wrong on
        // day one, to exactly the person an invite link brought here.
        'onboarding.guest.body_live' => [
            'pg' => "Follow your teams, watch every score live, and play Pick'em with your friends. Signing up takes about a minute.",
            'pg13' => "Live scores, your teams up top, and Pick'em open for business. A minute to sign up, a whole season to argue about it.",
            'r' => "Live scores, your teams up top, Pick'em open now. One minute to sign up, a whole season to be wrong in public.",
        ],

        'onboarding.member.heading' => [
            'pg' => 'Add your favorite team',
            'pg13' => 'Put your team up top',
            'r' => 'Rep your team already',
        ],

        'onboarding.member.body' => [
            'pg' => 'Pick your favorite and they lead your home page — records, trends, next games.',
            'pg13' => 'Your favorite headlines this page — records, trends, next games, good week or bad.',
            'r' => 'Your favorite headlines this page — records, trends, next games, and nowhere to hide in November.',
        ],

        /*
         * The three counted headings — short, because the bar above them is
         * already saying "you're nearly done" and a long heading argues with
         * it. Rating keeps its full question: it is the one screen where the
         * question IS the personality.
         */
        'onboarding.name' => [
            'pg' => 'What should we call you?',
            'pg13' => 'Easy one first — your name.',
            'r' => 'Name first. The grief needs an addressee.',
        ],

        'onboarding.rating' => [
            'pg' => 'How much grief should this app give you?',
            'pg13' => 'How much grief can you take?',
            'r' => 'How much grief can you take? Be honest.',
        ],

        'onboarding.credentials' => [
            'pg' => 'Last step — email and a password.',
            'pg13' => 'Last one — email and a password.',
            'r' => 'Last one. Somewhere to file your terrible opinions.',
        ],

        /*
         * The signup splash — the branded beat between finishing the wizard
         * and landing on Home, wearing a fake to-do list while it holds the
         * screen. `:team` is the mascot ("Tar Heels"), `:place` the school
         * ("North Carolina") — and when the reader skipped the picker, both
         * resolve to Bandwagon State, which writes its own jokes.
         */
        'splash.warmup.greet' => [
            'pg' => 'High-fiving :team...',
            'pg13' => 'High-fiving :team...',
            'r' => 'Chest-bumping strangers in :team colors...',
        ],

        'splash.warmup.travel' => [
            'pg' => 'Road-tripping to :place...',
            'pg13' => 'Road-tripping to :place...',
            // Reads right whether :place is a stadium ("Neyland Stadium"),
            // a school ("Tennessee"), or the bandwagon's home field.
            'r' => 'Tailgating outside :place since dawn...',
        ],

        'splash.warmup.field' => [
            'pg' => 'Painting the end zones...',
            'pg13' => 'Painting the end zones...',
            'r' => 'Painting the end zones. Both of them.',
        ],

        'splash.warmup.song' => [
            'pg' => 'Practicing the fight song...',
            'pg13' => 'Learning your fight song...',
            'r' => 'Butchering your fight song...',
        ],

        /*
         * THE CLOSER, and it names the sink now. It held the screen longest
         * while promising a currency with nothing to buy — the loudest
         * promise in the app attached to the emptiest fact. Every register
         * says THE LOBBY, because that is where a Tallboy is worth
         * something, and the last thing read is the thing remembered.
         */
        'splash.warmup.tallboy' => [
            'pg' => 'Stocking the Lobby cooler with Tallboys...',
            'pg13' => 'Icing down Tallboys for the Lobby...',
            'r' => 'Hiding the good Tallboys from the Lobby regulars...',
        ],

        /*
         * The boot splash's deck — the cold-start beat every launch of the
         * installed app opens on. A different pool from the warmup arc on
         * purpose: warmup is ORDERED signup theater told once, this is a
         * SHUFFLED deck seen hundreds of times, so the lines are generic
         * gameday logistics (no :team, no :place — a guest cold start has
         * nobody to name) and none may echo a warmup line. Roast a score or
         * a program, never a person.
         */
        'splash.boot.gates' => [
            'pg' => 'Opening the gates...',
            'pg13' => 'Opening the gates early...',
            'r' => 'Opening the gates before security is ready...',
        ],

        'splash.boot.chains' => [
            'pg' => 'Moving the chains...',
            'pg13' => 'Moving the chains...',
            'r' => 'Moving the chains. The spot stands.',
        ],

        'splash.boot.headsets' => [
            'pg' => 'Untangling the headsets...',
            'pg13' => 'Untangling the headsets...',
            'r' => 'Untangling whatever the coordinator did to the headsets...',
        ],

        'splash.boot.scores' => [
            'pg' => 'Rounding up the scores...',
            'pg13' => 'Rounding up the scores...',
            'r' => 'Rounding up the scores. Some of them should be ashamed.',
        ],

        'splash.boot.turf' => [
            'pg' => 'Chalking the sidelines...',
            'pg13' => 'Chalking the sidelines...',
            'r' => 'Chalking the sidelines nobody stays behind...',
        ],

        'splash.boot.replay' => [
            'pg' => 'Warming up the replay booth...',
            'pg13' => 'Warming up the replay booth...',
            'r' => 'Warming up the replay booth. The call still stands...',
        ],

        'onboarding.favorite' => [
            'pg' => "Who's your team?",
            'pg13' => "Who's your team?",
            'r' => "Who's your team? Choose wisely.",
        ],

        /*
         * The moment's subheading, single-team era: one pick, one promise.
         * The five-slot education moved to the tour's glance stop — this
         * screen asks exactly one question and gets out of the way.
         */
        'onboarding.picker' => [
            'pg' => 'Your favorite leads your home page. You can add more later.',
            'pg13' => 'Your favorite headlines your home page — you can add more later.',
            'r' => 'Your favorite headlines your page all season. Add more later; this one matters.',
        ],

        /*
         * The guided tour. Coach-mark chrome frames factual screens, so it
         * may speak even while pointing at Scores — the facts underneath stay
         * untouched, and the controls (Back, Next, Skip) stay plain.
         */
        'tour.glance.heading' => [
            'pg' => 'Your teams, at a glance',
            'pg13' => 'Your teams live here',
            'r' => 'Your teams live here — all of them',
        ],

        /*
         * The glance body carries the five-slot education now — the moment
         * collects ONE team and promises "more later"; this is where "more"
         * gets its number.
         */
        'tour.glance.body' => [
            'pg' => 'One card per team you follow — records, trends, next games. You have five slots; swipe across to see them all.',
            'pg13' => 'One card per team, five slots to fill — records, trends, next games. Swipe the whole roster, even the rebuilding ones.',
            'r' => 'Five slots, one card each — records, trends, next games. Swipe the roster; what you did in the rankings stays between you and the card.',
        ],

        'tour.search.heading' => [
            'pg' => 'Search everything',
            'pg13' => 'Search anything',
            'r' => 'Search anything, settle everything',
        ],

        /*
         * The example team is the READER'S own first team, never a canned
         * school — a hardcoded example is somebody's rival, and the pilot
         * audience taught us which one. `body_team` carries the pick
         * (`:prefix` is its first three letters); the plain `body` is the
         * skipped-the-picker fallback, naming nobody.
         */
        'tour.search.body' => [
            'pg' => 'Teams, players, coaches, games — start typing and it finds them.',
            'pg13' => 'Teams, players, coaches, games. Start typing — three letters is usually enough.',
            'r' => 'Teams, players, coaches, games. Settle the argument before they finish making their point.',
        ],

        'tour.search.body_team' => [
            'pg' => 'Teams, players, coaches, games — ":prefix" is enough to find :team.',
            'pg13' => 'Teams, players, coaches, games. Start typing — ":prefix" is enough to find :team.',
            'r' => 'Teams, players, coaches, games. ":prefix" pulls up :team; the rest is for settling arguments.',
        ],

        /*
         * Scoreboard and league lines define pg + r only: the pg line is
         * already the right sentence for a PG-13 reader, and resolution
         * falls down the ladder to hand it to them.
         */
        'tour.scores.heading' => [
            'pg' => 'The Scoreboard',
            'r' => 'The Scoreboard never lies',
        ],

        'tour.scores.body' => [
            'pg' => 'Every game, every week, in real time. Your teams pin themselves to the top.',
            'r' => 'Every game, every week, in real time. Your teams pin to the top whether the score flatters them or not.',
        ],

        'tour.picks.heading' => [
            'pg' => 'Picks are coming',
            'pg13' => 'Your picks live here soon',
            'r' => 'The tab your record will haunt',
        ],

        'tour.picks.body' => [
            'pg' => "Weekly picks against your friends land right here. It's on the way — this tab is holding the seat.",
            'pg13' => 'Weekly picks, groups, and a running record of who called it. Not live yet — this tab is holding the seat.',
            'r' => 'Weekly picks, groups, and a permanent record of every game you called wrong. Not live yet, but the seat is saved.',
        ],

        /*
         * The same stop once the flag is OPEN. "Picks are coming" walked to
         * the center tab on launch day was the single worst copy defect the
         * audit found — the tour must never promise what is already there.
         */
        'tour.picks_live.heading' => [
            'pg' => 'Make your picks here',
            'pg13' => 'Your picks live here now',
            'r' => 'The tab your record will haunt',
        ],

        'tour.picks_live.body' => [
            'pg' => 'Weekly picks against your friends, right here. Join a group or grab a seat in the lobby and get your first card in.',
            'pg13' => "Weekly picks, groups, and a running record of who called it. It's live — grab a seat and get a card in.",
            'r' => 'Weekly picks, groups, and a permanent record of every game you call wrong. Live now — pull up a seat.',
        ],

        /*
         * The same stop a third time: while the bowl pick'em is open the
         * Picks tab opens the bowl screen and nothing else (bowl-pickem.md,
         * slice 9), so "grab a seat in the lobby" would be the tour pointing
         * at a door that is put away. No lobby, no room, no spread.
         */
        'tour.picks_bowl.heading' => [
            'pg' => 'Bowl picks live here',
            'pg13' => 'Bowl season lives here',
            'r' => 'Bowl season, on the record',
        ],

        'tour.picks_bowl.body' => [
            'pg' => 'Every bowl is on one slate behind this tab. Pick the winners and watch the standings.',
            'pg13' => 'Every bowl, one slate, pick the winner. This tab is where the standings sort everybody out.',
            'r' => 'Every bowl, one slate, straight up. This tab keeps the standings, and they are not gentle.',
        ],

        /*
         * The room beat — the stop that actually SEATS somebody. For an
         * in-season pilot the first-week retention hinge is being in a
         * contest, not having followed a team, and before this no stop,
         * CTA or nudge produced a room join. The stop's anchor renders
         * only while the flag is open, so pre-flip tours step over it.
         */
        'tour.room.heading' => [
            'pg' => 'Get in a room',
            'pg13' => 'Get yourself in a room',
            'r' => 'You need a room',
        ],

        'tour.room.body' => [
            'pg' => "Picks are better with company. This card is the door — join your group's room or grab an open seat in the lobby before Saturday.",
            'pg13' => "Picks mean nothing without witnesses. This card is the door — your group's room, or an open lobby seat before Saturday.",
            'r' => "Picks without witnesses are just opinions. Through this card: your group's room or an open lobby seat. Saturday won't wait.",
        ],

        /*
         * The currency is a TALLBOY, and drinking vocabulary is deliberately
         * ALLOWED here — the human waived the older no-slang rule for the
         * 2026 season (.ai/rules/actions.md). The name is the art's own name:
         * the mark was always a can, and only the label said latte.
         *
         * Slang varies freely by register in these lines; the canonical verbs
         * on buttons and rules text do not. See
         * components/wallet-chips.blade.php for the naming seam.
         */
        'tour.wallet.heading' => [
            'pg' => 'Tallboys and ranks',
            'pg13' => 'Get paid in Tallboys',
            'r' => 'Get paid in Tallboys',
        ],

        /*
         * EARNED EVERYWHERE, SPENT IN THE LOBBY — both halves, because
         * either one alone is a lie by omission. "The app runs on Tallboys"
         * over a balance with nowhere to go was the promise-debt this whole
         * economy exists to pay off, and a stop that still said only "earn
         * them" would leave a private-league player holding a number.
         *
         * The canonical verbs ride these lines (ice down, crush) so the
         * Lobby's buttons say the same words the tour did. PG keeps the
         * facts and skips the consumption slang — mild is a register, not a
         * punishment, and the plain version has to be as useful.
         */
        'tour.wallet.body' => [
            'pg' => 'The app runs on Tallboys. Earn them anywhere you play, and spend them in the Lobby — a marquee seat, or five points riding on one game.',
            'pg13' => 'The app runs on Tallboys. Earn them everywhere, spend them in the Lobby: ice one down for a Spotlight seat, or crush one on a game for five either way.',
            'r' => 'The app runs on Tallboys. Earn everywhere, spend in the Lobby — ice one down for a marquee seat, or crush one on a game and live with it.',
        ],

        /*
         * Appended to the wallet stop ONLY when the first-team seed grant
         * exists — a skipper tours too, and telling them they earned XP they
         * did not would be the app's first lie. `:xp` is
         * GrantWalletEntry::FIRST_TEAM_XP, so the copy can never drift from
         * the ledger.
         */
        'tour.wallet.seeded' => [
            'pg' => 'The :xp XP already in there? Picking your team earned that.',
            'pg13' => 'That :xp XP already sitting in there? Picking your team paid it.',
            'r' => "Already up :xp XP just for picking a team. Easiest money you'll make all season.",
        ],

        /*
         * THE PICKS WALK — the economy's own five stops, added when Tallboys
         * gained two sinks and a cooler. Its own keys rather than a reuse of
         * the Home walk's: this reader is standing on their own week, not
         * meeting the app, so "up here" and "coming soon" are the wrong
         * sentences even where the subject is the same.
         *
         * The `room` stop is deliberately SHARED with the Home walk — the
         * pitch is identical from either screen ("get in a room"), and two
         * copies of one idea is how the two screens start disagreeing about
         * what a room is.
         */
        'tour.week.heading' => [
            'pg' => 'This is your week',
            'pg13' => 'Your week, all of it',
            'r' => 'Your week. No hiding from it',
        ],

        'tour.week.body' => [
            'pg' => 'Every card you have to fill in, with the deadline on it. Picks lock game by game at kickoff.',
            'pg13' => "Everything still waiting on you, and the clock it's waiting under. Picks lock game by game at kickoff.",
            'r' => 'Everything waiting on you, with a clock. Picks lock game by game at kickoff, and an empty card is worth exactly nothing.',
        ],

        'tour.seats.heading' => [
            'pg' => 'Every seat you hold',
            'pg13' => 'Every seat you hold',
            'r' => 'Everywhere you can be beaten',
        ],

        'tour.seats.body' => [
            'pg' => 'Your private groups run all season; this Saturday\'s public rooms sit just below them. The switcher up top jumps to any of them.',
            'pg13' => 'Season-long groups here, this Saturday\'s rooms underneath — and the switcher up top jumps straight to whichever one you\'re playing.',
            'r' => 'The season-long grudges live here, this Saturday\'s flings underneath. The switcher up top gets you to whichever one is currently ruining your weekend.',
        ],

        'tour.balance.heading' => [
            'pg' => 'Your rank and your Tallboys',
            'pg13' => 'Rank, XP, Tallboys, wins',
            'r' => 'The receipts, in four numbers',
        ],

        'tour.balance.body' => [
            'pg' => 'XP climbs the ranks. Tallboys are the currency you spend in the Lobby — and the cooler tops you up every week.',
            'pg13' => 'XP climbs the ranks; Tallboys get spent in the Lobby. The cooler tops you up weekly, so running dry is temporary.',
            'r' => 'XP is the ladder, Tallboys are the money, and the cooler restocks weekly — so being broke is never the excuse.',
        ],

        'tour.how.heading' => [
            'pg' => 'The rules, when you want them',
            'pg13' => 'The rules, whenever you want them',
            'r' => 'The rules, for when somebody argues',
        ],

        'tour.how.body' => [
            'pg' => 'What every room costs, how the cooler works, and how each mode is scored — all on one page you can come back to.',
            'pg13' => "Room prices, the cooler, and how every mode scores. One page, and it's here whenever the argument starts.",
            'r' => "Every price, every rule, every mode. Bookmark it — you'll want it the week somebody claims they were robbed.",
        ],

        'tour.league.heading' => [
            'pg' => 'Around the league, go deep',
            'r' => 'Around the league, go deep — bring receipts',
        ],

        'tour.league.body' => [
            'pg' => 'Standings, rankings, teams, players, stats, recruiting — the straight sports-app half of the app, and it runs deep.',
            'r' => 'Standings, rankings, stats, rosters, recruiting — every number your rival pretends not to know, deep enough to get lost in.',
        ],

        'tour.account.heading' => [
            'pg' => 'Make it yours',
            'pg13' => 'Make it yours',
            'r' => 'Set your tolerance',
        ],

        'tour.account.body' => [
            'pg' => 'Account is where you manage your teams, catch up on your notifications, toggle dark mode, and set how much personality the app brings.',
            'pg13' => "Account is where you manage & reorder your teams, catch up on your inbox, toggle dark mode, and set how much grief we're allowed to give.",
            'r' => 'Account is where you manage and reorder your teams, read what the inbox has on you, toggle dark mode, and crank the grief dial as far as it goes.',
        ],

        /*
         * The tour's closer sells the install NOW — the steps for the
         * detected browser render right inside the card, so "right now" is
         * a thing the reader can literally do without leaving the spot.
         */
        'tour.install.heading' => [
            'pg' => 'One more thing — install it',
            'pg13' => 'Install it. Right now.',
            'r' => 'Install it. Now.',
        ],

        'tour.install.body' => [
            'pg' => 'Ten seconds and it lives on your home screen — full screen, no browser bars, one tap from kickoff.',
            'pg13' => "Ten seconds, right now, while you're thinking about it — full screen, no browser bars, one tap from kickoff.",
            'r' => "Ten seconds. Full screen, no browser bars, kickoff one tap away. You've spent longer deciding nothing.",
        ],

        /*
         * The install pitch — INSTALL language, not "bookmark it": this is a
         * real web-app install (Chromium's own UI says Install), and calling
         * it what it is outranks underselling it as a home-screen shortcut.
         * Chrome that frames the whole app rather than any one screen, so it
         * speaks — but the actual steps ("tap Share", "Add to Home Screen")
         * stay plain in the view: those are Apple's and Google's own labels,
         * and the user is hunting for them verbatim.
         */
        'install.banner.heading' => [
            'pg' => 'Install this app',
            'pg13' => 'Install the app',
            'r' => 'Install the app already',
        ],

        'install.banner.body' => [
            'pg' => 'The full-screen web app, one tap from your first game. About ten seconds.',
            'pg13' => 'Full screen, no browser bars, ten seconds to install.',
            'r' => "Full screen, zero clutter, ten seconds. You'll manage.",
        ],

        'install.screen.heading' => [
            'pg' => 'The best way to use this app is installed — full screen, fast, and one tap away on game day.',
            'pg13' => 'The best seat in the house is the installed app — full screen, instant, one tap from kickoff.',
            'r' => 'The best seat in the house is the installed app — full screen, instant, and no address bar between you and the damage.',
        ],

        /*
         * The case against the tab, made plainly: installed is not a nicer
         * option, it is the better one, and the copy is allowed to insist.
         * The claims stay factual — full screen, own icon, never buried —
         * so the insistence never outruns what the install actually does.
         */
        'install.screen.case' => [
            'pg' => 'Installed genuinely beats a browser tab: full screen with no address bar, its own icon on your home screen, and it never gets lost behind your other tabs.',
            'pg13' => "Installed is objectively better than a tab: full screen, no browser chrome, one tap from your home screen — and it can't get buried under forty other tabs by Saturday.",
            'r' => 'A tab is where apps go to get lost. Installed is full screen, no chrome, one tap from your home screen — and come kickoff it will not be hiding behind forty other tabs.',
        ],

        'install.screen.installed' => [
            'pg' => "You're all set — you're using the installed app right now.",
            'pg13' => "You're already in the app. Nothing left to install — go check a score.",
            'r' => "You're already in the app. Installing it twice won't fix your team's defense.",
        ],

        'home.pickem' => [
            'pg' => "Groups, weekly picks and bragging rights with your friends. It's on the way.",
            'pg13' => "Groups, weekly slates, and a season-long paper trail of everyone's bad calls. It's coming.",
            'r' => "Groups, weekly slates, and receipts on every terrible pick your friends swear they never made. It's coming.",
        ],

        // The same card the moment the flag opens: the promise becomes the
        // invitation, on the config mirror — never Feature::active().
        'home.pickem.live' => [
            'pg' => "Groups, weekly picks and bragging rights with your friends. It's live — get your picks in.",
            'pg13' => "Groups, weekly slates, and a season-long paper trail of everyone's bad calls. Live now.",
            'r' => 'Groups, weekly slates, and receipts on every terrible pick your friends swear they never made. Live now — no excuses.',
        ],

        /*
         * COLLEGE GAMEDAY, and the split the plan calls for: the LOCATION is
         * a fact and stays factual in the markup above these lines, while the
         * framing around it is loud — and louder still when the bus is
         * parked on a campus the reader follows, because that stops being a
         * league headline and becomes a personal event.
         *
         * The roast is aimed at the ritual and at the signs, never at the
         * people holding them. Nobody is the butt of a 6am camera.
         */
        'home.gameday' => [
            'pg' => 'The set, the signs and the headgear pick — all from :city this week.',
            'pg13' => 'Signs, sleeping bags and one very loud headgear pick. :city has it this week.',
            'r' => ':city spends Saturday morning on national television holding cardboard. Worth it.',
        ],

        'home.gameday.yours' => [
            'pg' => 'GameDay is coming to :team. Set an early alarm.',
            'pg13' => 'GameDay is at :team this week. Your people are getting up at 5am to hold a bedsheet on TV.',
            'r' => 'GameDay is at :team. Somebody you went to school with will be on television at 6am with a bedsheet and a grudge.',
        ],

        /*
         * The honest empty state. ESPN announces the next site about a week
         * ahead, usually Sunday or Monday, so an empty Monday is the system
         * working — which is exactly why it gets said out loud rather than
         * hidden behind a card that does not render.
         */
        'home.gameday.unknown' => [
            'pg' => 'ESPN has not announced this week\'s location yet. It usually lands Sunday.',
            'pg13' => 'No location yet. ESPN usually gives it up Sunday, once they know which game got good.',
            'r' => 'ESPN has not picked one yet. They are waiting to see which game stops being a blowout.',
        ],

        /*
         * The Bandwagon State card and its news panel — the placeholder that
         * fills a zero-team Home. The joke roasts the act of following
         * nobody, never the person, and the card's "Pick your real team"
         * affordance stays plain in the view: the joke never eats the
         * instruction.
         */
        'placeholder.body' => [
            'pg' => 'This is what following nobody looks like. Tap here and put your real team up top.',
            'pg13' => 'Following nobody gets you a front-row seat on the bandwagon. Tap and pick your real team.',
            'r' => 'No team? Then you ride the bandwagon with the rest of the tourists. Tap and pick a real one.',
        ],

        'placeholder.news' => [
            'pg' => ':name never plays, so there is never news. Pick your real team and this section fills in.',
            'pg13' => ':name has no news, no games, and no plan. Pick your real team and this section goes to work.',
            'r' => ':name has no news — nothing ever happens to a team that only exists to spite your indecision. Pick a real one.',
        ],

        /*
         * The Picks screen's pitch — Pick'em is a LOUD surface, and this is
         * its front door before there is anything behind it. The feature
         * cards below it stay plain: they are promises about what ships,
         * and a joke between a reader and a promise reads as hedging.
         */
        'picks.screen.pitch' => [
            'pg' => "Weekly picks against your friends, live scoring on Saturdays, and a leaderboard to settle who saw it coming. It's on the way.",
            'pg13' => "Weekly picks against your group, live scoring while the games run, and a leaderboard nobody can argue with. It's coming.",
            'r' => "Weekly picks against your group, live scoring while it all goes sideways, and a leaderboard that remembers what everyone said. It's coming.",
        ],

        // The example school is Tennessee, not Georgia, on purpose — the
        // pilot audience wears orange, and a rival in the empty state reads
        // as the app picking a side against them.
        'search.empty' => [
            'pg' => 'No matches for ":query". Try the start of a name — "Ten" finds Tennessee.',
            'pg13' => 'Swing and a miss on ":query". Try the start of a name — "Ten" finds Tennessee.',
            'r' => '":query"? Never heard of them. Try the start of a name — "Ten" finds Tennessee.',
        ],

        /*
         * Search is a PURE surface and the ANSWER is a fact, printed plainly.
         * What speaks is the chrome around it — the offer, the shrug and the
         * cap — which is the same licence the empty state above already has.
         */
        /*
         * The idle screen, which is where anybody ever finds out this exists.
         * Nobody types a question into a search box unless something told them
         * they could — so this line is an invitation and the examples under it
         * are the instruction, kept plain the way every affordance here is.
         */
        'search.ask.idle' => [
            'pg' => 'Ask a question and we will look it up. Tap one to see how.',
            'pg13' => 'Ask a question and we will look it up. Tap one and see what comes back.',
            'r' => 'Ask a question and we will go get the number. Tap one — it comes from the box score, not a hunch.',
        ],

        // Deliberately does NOT repeat "nothing matched" — the empty-state
        // callout directly underneath already says it, and reading the same
        // sentence twice makes the offer look like an error message.
        'search.ask' => [
            'pg' => 'That reads like a question. We can look the number up.',
            'pg13' => 'That reads like a question. We can go find the number.',
            'r' => 'That reads like a question. Say the word and we will go dig the number out.',
        ],

        /*
         * The DATA miss: we understood the question and our own tables hold
         * no such number. That is a real answer and reads like one, which is
         * why it can afford to say what would work better next time.
         */
        'search.ask.none' => [
            'pg' => 'We could not answer that one. The results below might still help.',
            'pg13' => "Couldn't answer that one. Try naming the player and the stat.",
            'r' => "No idea. Name the player and the stat and we'll try again.",
        ],

        /*
         * The OPERATIONAL miss, and it must never read like the one above.
         * Telling somebody we hold no number when the truth is that our call
         * fell over is a lie about our own data, and the reader spends the
         * next minute rewording a question that was fine. Search is FACTUAL,
         * so this owns the failure and stops — no roast, and nothing about
         * the reader, whose question was not the problem.
         */
        'search.ask.unavailable' => [
            'pg' => 'We could not look that up just now. That one is on us — try again in a minute.',
            'pg13' => 'That one did not go through on our end. Nothing wrong with the question — try it again shortly.',
            'r' => 'That one died on our end, not yours. The question was fine. Give it a minute and ask again.',
        ],

        'search.ask.capped' => [
            'pg' => "That's all the questions for today. They reset tomorrow.",
            'pg13' => "You're out of questions for today. They come back tomorrow.",
            'r' => "You've asked enough for one day. Come back tomorrow.",
        ],

        'profile.subheading' => [
            'pg' => 'Your handle is how everyone else sees you.',
            'pg13' => 'Your handle is what everyone else will be yelling.',
            'r' => "Your handle is what you'll be called. Choose accordingly.",
        ],

        /*
         * The claim affordance for the handleless — registration stopped
         * asking, so Account is where a handle begins. Future seam: the same
         * claim rides the first Pick'em entry or chat message, the two
         * features that actually need one.
         */
        'profile.claim_handle' => [
            'pg' => 'Claim your handle',
            'pg13' => 'Claim your handle before someone else does',
            'r' => 'Claim your handle — the good ones go first',
        ],

        'profile.rating_description' => [
            'pg' => "We'll have opinions about your picks, your team and your record — never about you. This sets how many.",
            'pg13' => 'We roast your picks, your team and your record — never you. This sets how hot it runs.',
            'r' => 'We roast your picks, your team and your record — never you. This sets how hot it runs, and you went straight to the top of the scale.',
        ],

        /*
         * The verify-your-email nudge — LOUD, and ONE sentence: it rides a
         * single slim row on Home and Account. It says what confirming DOES:
         * it keeps the account, and picks need it. The picks variant explains
         * the one gate verification actually holds.
         *
         * NO CONFIRMATION LINE NAMES A TALLBOY OR XP (2026-12-12, bowl slice
         * 10). The grant still lands on the tap (GrantVerificationReward);
         * the copy stopped advertising it, because the first thing a bowl
         * player read was a reward that is no part of Bowl Pick'em. That
         * covers this line, the landing and celebration below, and the mail
         * pairs (mail.verify.*, mail.reminder.outro); ConfirmationCopyTest
         * sweeps every one, in every register.
         *
         * Somebody seated in the bowl house never reads this line. The row
         * says the bowl screen's own band instead (bowl.confirm.window or
         * bowl.confirm.lapsed, through Bowl::confirmationLine).
         */
        'verify.callout.body' => [
            'pg' => 'Confirm your email to keep your account and make picks.',
            'pg13' => 'Confirm your email. It keeps your account, and picks need it.',
            'r' => 'Confirm your email. The account deletes itself without it, and the clock is running.',
        ],

        'verify.picks.body' => [
            'pg' => "Confirm your email to make picks when Pick'em opens.",
            'pg13' => 'Confirm your email to get in the game — picks need a real address behind them.',
            'r' => 'No confirmed email, no picks. Sort it before the season starts without you.',
        ],

        /*
         * The post-verify moment, in its three homes: the landing screen a
         * mail click opens (title + reward + a body per context) and Home's
         * one-row celebration behind the `verify.moment` flash. The landing
         * body's INSTRUCTION — open it from your home screen — must survive
         * legibly in every register; the joke rides around it, never through
         * it. `body_app` is the Android link-capture case, where the click
         * lands inside the installed app and coaching would be nonsense.
         *
         * `reward` kept its key and lost its reward: it says what the tap
         * just did (the account is kept, picks are open), and names no
         * Tallboy and no XP. Somebody seated in the bowl house reads
         * `verify.landing.bowl` in its place, and `verify.celebration.bowl`
         * on Home: the standings line, because their picks are what the tap
         * was for.
         */
        'verify.landing.title' => [
            'pg' => "You're verified.",
            'pg13' => "Verified. You're official.",
            'r' => "Verified. Now you're dangerous.",
        ],

        'verify.landing.reward' => [
            'pg' => 'Your account is confirmed and here to stay.',
            'pg13' => "Account confirmed. It's yours for keeps, and you're clear to make picks.",
            'r' => "Account confirmed. It's yours for keeps, and so is every pick you make from here.",
        ],

        'verify.landing.bowl' => [
            'pg' => 'Your picks are on the standings to stay.',
            'pg13' => "Your picks are on the standings, and they're staying there.",
            'r' => "Your picks are on the standings for good. Whether that's good is up to the picks.",
        ],

        'verify.landing.body' => [
            'pg' => 'This tab did its job. Open the app from your home screen and everything will be waiting.',
            'pg13' => "This tab's work here is done. Open the app from your home screen and pick up where you left off.",
            'r' => 'This tab was a means to an end. The real thing is on your home screen — go open it.',
        ],

        'verify.landing.body_app' => [
            'pg' => "And you're already in the right place.",
            'pg13' => "And look at that — you're already in the app. Efficient.",
            'r' => "And you're already in the app. Some people just know shortcuts.",
        ],

        'verify.celebration.body' => [
            'pg' => 'Email confirmed. Your account is here to stay.',
            'pg13' => "Email confirmed. The account's yours for keeps.",
            'r' => "Email confirmed. The account's safe. Your picks are on their own.",
        ],

        'verify.celebration.bowl' => [
            'pg' => 'Email confirmed. Your picks stay on the standings.',
            'pg13' => 'Email confirmed. Your picks are on the standings to stay.',
            'r' => 'Email confirmed. Your picks stay on the standings, for better or worse.',
        ],

        /*
         * Push. Every push key is rendered from a QUEUED notification, so
         * every caller passes `for:` — the mail lesson, same stakes. Titles
         * carry the FACT and stay factual where the fact matters (a kickoff
         * title names the game, plainly); bodies carry the voice. The
         * banner pair is the one-tap nudge row on Home; its instruction
         * ("turn them on") survives every register.
         */
        'push.welcome.title' => [
            'pg' => 'Notifications: on',
            'pg13' => 'Notifications: on',
            'r' => 'Notifications: armed',
        ],

        'push.welcome.body' => [
            'pg' => "This is what they'll look like. Kickoff alerts for your teams are live.",
            'pg13' => "First of many. Kickoff alerts for your teams are live — you'll hear it here first.",
            'r' => "First of many, and the rest won't knock this politely. Kickoffs for your teams: covered.",
        ],

        'push.banner.heading' => [
            'pg' => 'Never miss a kickoff',
            'pg13' => 'Never miss a kickoff',
            'r' => 'Miss a kickoff once, never again',
        ],

        // Sells BOTH jobs: kickoff alerts, and the Phase 6 retention
        // feature — the nudge before a card locks with picks still owed.
        'push.banner.body' => [
            'pg' => 'Turn on alerts: your teams find you at kickoff, and your picks get a nudge before they lock.',
            'pg13' => 'Turn them on — your teams find you at kickoff, and your picks get a warning before they lock.',
            'r' => 'Turn them on. Kickoffs find you, and your picks get exactly one warning before they lock without you.',
        ],

        'push.banner.confirmed' => [
            'pg' => 'On. The first one is already on the way.',
            'pg13' => "On. First one's already on the way.",
            'r' => 'Armed. The first one is already in the air.',
        ],

        'push.kickoff.body' => [
            'pg' => ':team kicks off soon — get to a screen.',
            'pg13' => ':team kicks off soon. Drop what you were pretending to do.',
            'r' => ':team kicks off soon. Whatever this is, it can lose to football.',
        ],

        /*
         * Mail.
         *
         * Every one of these is rendered from a QUEUED job, where there is no
         * authenticated user for `line()` to fall back to — so every caller
         * must pass `for: $user` or the reader silently gets the PG-13 line.
         *
         * Verification is the one transactional email allowed a personality:
         * it is the first thing a new account ever receives. A password reset
         * is not on this list on purpose — somebody locked out of their account
         * is not in the mood, and the reset mail stays plain.
         */
        'mail.verify.intro' => [
            'pg' => 'One tap and your account is ready to go.',
            'pg13' => "One tap and you're in. Then we can start arguing about your team.",
            'r' => "One tap and you're in. Then we can talk about whatever it is you call a team.",
        ],

        /*
         * What confirming DOES, for a reader with no seat in the bowl house:
         * it keeps the account (an unconfirmed one deletes itself at
         * User::VERIFICATION_GRACE_DAYS) and picks need it. The key kept its
         * name and lost its reward: no Tallboy, no XP, and no "when it
         * opens" — the weekly game is dark, so that sentence promised a door
         * with nothing behind it. See verify.callout.body for the rule.
         */
        'mail.verify.reward' => [
            'pg' => 'Confirming keeps your account, and you need a confirmed email to make picks.',
            'pg13' => 'Confirming keeps your account, and picks need a confirmed email behind them.',
            'r' => "Confirming keeps your account from deleting itself, and nobody's picks count without it. Not even yours.",
        ],

        /*
         * The same mail for somebody seated in the bowl house, who came in
         * through the bowl door and is in ALREADY: this line replaces
         * mail.verify.intro, and the standings line (bowl.confirm.window or
         * bowl.confirm.lapsed, through Bowl::confirmationLine) replaces
         * mail.verify.reward. It has to be true in both states, so it never
         * says the picks count or that a game can be picked right now: a
         * resend can go out after the window has closed.
         */
        'mail.verify.bowl' => [
            'pg' => "You're already in Bowl Pick'em. This email is the one thing left to do.",
            'pg13' => "You're already in Bowl Pick'em. One loose end left, and you're looking at it.",
            'r' => "You're already in Bowl Pick'em. All that's left is the paperwork, and it's shorter than most bowl names.",
        ],

        /*
         * The self-destruct warning, sent three days before a never-verified
         * account is pruned. `:days` is User::VERIFICATION_REMINDER_LEAD_DAYS —
         * the same constant the prune query enforces, so the mail can never
         * promise a window the query does not honor. LOUD, because it is about
         * the reader's own account — but the stakes stay truthful: this is the
         * one email where over-joking reads as not meaning it.
         */
        'mail.reminder.subject' => [
            'pg' => 'Your account expires in :days days',
            'pg13' => 'This account self-destructs in :days days',
            'r' => ':days days until this account deletes itself',
        ],

        'mail.reminder.intro' => [
            'pg' => 'You signed up but never confirmed your email, so this account is scheduled to be removed in :days days.',
            'pg13' => 'You never confirmed your email, so in :days days this account quietly deletes itself — teams, name, everything.',
            'r' => 'You ghosted your own signup. In :days days this account deletes itself — teams, name, the works.',
        ],

        // Somebody seated in the bowl house reads the standings line here
        // instead (Bowl::confirmationLine): what the tap does for their picks.
        'mail.reminder.outro' => [
            'pg' => 'One tap below keeps it, along with everything you set up.',
            'pg13' => 'One tap below keeps it. That is the whole job.',
            'r' => 'One tap keeps it. Ignoring it is choosing the void.',
        ],

        /*
         * THE EMAILED SIGN-IN LINK (App\Support\SignInLink). `mail.link.intro`
         * is rendered in a queued job, so it takes `for:` like the lines above.
         *
         * `auth.link.sent` is the ONE answer the login screen gives, whether
         * or not the address has an account — it must never read as a
         * confirmation that somebody is a member, in any register.
         */
        'mail.link.intro' => [
            'pg' => "Here's the sign-in link you asked for. No password needed.",
            'pg13' => "Here's your way back in. No password, no reset, no drama.",
            'r' => "Here's your way back in. No password to forget, no reset to sit through.",
        ],

        'auth.link.sent' => [
            'pg' => 'If that address has an account, a sign-in link is on its way. It works once, for :minutes minutes.',
            'pg13' => 'If that address is one of ours, a sign-in link just left the building. One use, good for :minutes minutes.',
            'r' => "If that address is on the roster, a sign-in link is already in the mail. One use, :minutes minutes, and it won't wait around.",
        ],

        'auth.link.expired' => [
            'pg' => 'That sign-in link has expired. Send yourself a fresh one below.',
            'pg13' => 'That link went stale. Send yourself a fresh one below.',
            'r' => "That link is past its expiration date. A fresh one's a tap away below.",
        ],

        'auth.link.confirm' => [
            'pg' => "Signing in as :name. One tap and you're in.",
            'pg13' => "Signing in as :name. One tap and you're back on the clock.",
            'r' => 'Signing in as :name. One tap, no password, no excuses.',
        ],

        'mail.newsletter.subject' => [
            'pg' => 'Your week in college football',
            'pg13' => 'Your week, and how your teams did',
            'r' => 'Your week, and the damage report',
        ],

        'mail.newsletter.intro' => [
            'pg' => "Here's how your teams got on this week.",
            'pg13' => "Here's how your teams got on. No editorializing. Much.",
            'r' => "Here's the damage. Read it standing up.",
        ],

        'mail.newsletter.empty' => [
            'pg' => 'Nothing on the schedule for your teams this week — back soon.',
            'pg13' => 'Your teams had the week off. Enjoy the break from the stress.',
            'r' => 'Nobody played. Nothing to yell about. Savor it.',
        ],

        'mail.unsubscribed' => [
            'pg' => "You're unsubscribed. We won't email you about the week anymore.",
            'pg13' => 'Done — no more weekly emails. Your scores will have to find you some other way.',
            'r' => "Done. No more weekly emails. You're on your own out there.",
        ],

        /*
         * Groups — Pick'em's social half, and a LOUD surface. The register
         * rises with the reader, the roast stays on picks and records, and
         * the one hard instruction (the code format) lives in the view as
         * plain text, not here.
         */
        'groups.mine.empty' => [
            'pg' => 'No groups yet. Start one and invite your people.',
            'pg13' => 'No groups yet. Start one — somebody in the chat has to be the commissioner.',
            'r' => 'No groups yet. Start one, or keep talking with nothing on the line.',
        ],

        'groups.lobbies.subheading' => [
            'pg' => 'Open to everyone. Jump into a public lobby and start picking.',
            'pg13' => 'No invite? Public lobbies take walk-ons. Jump in and pick this week.',
            'r' => 'No invite? Public lobbies take anybody. Jump in and prove something.',
        ],

        /*
         * THE UPLOAD THAT DID NOT LAND. The storage side refused (R2
         * answering NotImplemented to an ACL was months of exactly this),
         * and the reader needs to know it was not their picture. Plain
         * about what to do, loud about whose fault it is.
         */
        'groups.icon.failed' => [
            'pg' => "The icon didn't upload. Try again in a minute — if it keeps failing, the storage side is the problem, not your picture.",
            'pg13' => "The icon didn't make it to the shelf. Try again in a minute — if it keeps failing, the storage side is the problem, not your picture.",
            'r' => "The icon didn't make it to the shelf, and that's on the storage, not your picture. Try again in a minute; if it keeps failing, somebody owes you an apology.",
        ],

        'account.photo.failed' => [
            'pg' => "The photo didn't upload. Try again in a minute — if it keeps failing, the storage side is the problem, not your picture.",
            'pg13' => "The photo didn't make it to the shelf. Try again in a minute — if it keeps failing, the storage side is the problem, not your face.",
            'r' => "The photo didn't make it to the shelf, and that's on the storage, not your face. Try again in a minute; if it keeps failing, somebody owes you an apology.",
        ],

        /*
         * THE UPLOAD THAT NEVER LANDED AT ALL. The one above is the server
         * catching a refused write and knowing what refused it; this is the
         * BROWSER, whose upload did not complete and which has no idea why.
         * So it names no cause — inventing one ("check your connection")
         * would be a default written where there is no data, and the reader
         * cannot act on a guess anyway. What it can act on is the file
         * picker, which is the whole instruction.
         */
        'uploads.refused' => [
            'pg' => "That upload didn't save. Nothing changed — pick the file again to retry.",
            'pg13' => "That upload didn't make it. Nothing saved, so pick the file again.",
            'r' => 'That upload went nowhere and nothing saved. Pick the file again and see if it sticks.',
        ],

        'groups.join.bad_code' => [
            'pg' => "That code doesn't match any group. Check it and try again.",
            'pg13' => 'No group answers to that code. Check it with whoever sent it.',
            'r' => "That code opens nothing. Somebody fat-fingered it, and it wasn't us.",
        ],

        'groups.joined' => [
            'pg' => "You're in :group. Welcome.",
            'pg13' => "You're in :group. Picks open when the slate drops.",
            'r' => "You're in :group. Fresh meat.",
        ],

        'groups.created' => [
            'pg' => ':group is live. Share the code and get your people in.',
            'pg13' => ':group is live. Share the code — a league of one is just a diary.',
            'r' => ':group is live. Share the code and start collecting victims.',
        ],

        'groups.verify_first' => [
            'pg' => 'Verify your email first — then you can create a group or take a public seat.',
            'pg13' => "Verify your email first. The league needs to know you're real.",
            'r' => 'Verify your email first. No ghosts in this league.',
        ],

        'groups.invite.hint' => [
            'pg' => 'Share this link to invite people to :group.',
            'pg13' => 'This link is the invite. Send it to your people.',
            'r' => 'This link is the key to the door. Hand it out on purpose.',
        ],

        // Rides the share sheet BESIDE the URL — the url field carries the
        // link, so the text sells the tap.
        'groups.invite.share_text' => [
            'pg' => 'Join :group — we pick college football games against the spread every week.',
            'pg13' => 'Join :group. One slate a week, everyone on the record.',
            'r' => 'Join :group. Every pick on the record, every excuse in writing.',
        ],

        // Beneath the QR square. The instruction has to survive the joke:
        // somebody is holding a phone up to a monitor and needs to know
        // that is the whole gesture.
        'groups.invite.qr_hint' => [
            'pg' => 'Point a phone camera at this to join.',
            'pg13' => 'Point a phone at it. That is the whole process.',
            'r' => 'Point a phone at it. No excuses left.',
        ],

        /*
         * THE DIRECT INVITE, from the sender's side — under the picker of
         * people they already play with. The hint has to carry the fact
         * that this one does NOT leave the app: nothing is mailed, nothing
         * is texted, it arrives in a notification. Everything plainer than
         * this line — the heading, the search placeholder, the button —
         * stays plain, because a reader must be able to tell what the
         * control does.
         */
        'groups.invite.direct.hint' => [
            'pg' => 'Invite someone you already play with — it arrives in their notifications.',
            'pg13' => 'People you already play with. One tap and it lands in their notifications, no link to chase.',
            'r' => "People you've already beaten, or lost to. One tap, straight to their notifications, no excuses about a lost link.",
        ],

        'groups.invite.direct.empty' => [
            'pg' => "You haven't played with anyone yet. Share the link above instead.",
            'pg13' => 'Nobody to name yet — you have not played with anyone. The link above works on strangers.',
            'r' => 'Nobody to name yet. Go take a public seat, make some enemies, then come back and draft them.',
        ],

        'groups.invite.direct.sent' => [
            'pg' => 'Invite sent to :name.',
            'pg13' => 'Sent. :name has been asked, and the excuses start now.',
            'r' => ':name has been asked. Whatever they say next is on the record.',
        ],

        // Under the ready-to-send messages. Says plainly that these go out
        // from the SENDER's own number and inbox — the app never mails a
        // stranger, and a commissioner should not think it did.
        'groups.invite.templates_hint' => [
            'pg' => 'Copy one and send it yourself — it goes from your number or inbox, not ours.',
            'pg13' => 'Copy, paste, send. It comes from you, which is why anyone will believe it.',
            'r' => 'Copy, paste, send. Coming from you is the only reason anyone will open it.',
        ],

        // The handoff confirm. A commissioner is about to give away the
        // only seat that can publish a slate, so the funny version still
        // has to say exactly what happens.
        'groups.handoff.confirm' => [
            'pg' => 'Make :name the commissioner of :group? They take over the slate, and you become a regular member.',
            'pg13' => 'Hand :group to :name? They run the slate from here, and you go back to being just another entrant.',
            'r' => 'Hand :group to :name? They take the keys, you take your seat with everyone else.',
        ],

        'groups.handoff.done' => [
            'pg' => ':name is now the commissioner of :group.',
            'pg13' => ':name has the keys to :group. Blame them now.',
            'r' => ':name runs :group now. Their mess.',
        ],

        'groups.leave.commissioner' => [
            'pg' => "Commissioners can't leave while the group has members.",
            'pg13' => "You're the commissioner — the last one out. Everyone else leaves first.",
            'r' => "You're the commissioner. Captains go down with the ship.",
        ],

        'groups.left' => [
            'pg' => 'You left :group.',
            'pg13' => "You're out of :group.",
            'r' => "You're out of :group. They'll cope.",
        ],

        'groups.member.removed' => [
            'pg' => ':name was removed from the group.',
            'pg13' => ':name is out of the group.',
            'r' => ':name got cut.',
        ],

        /*
         * The publish violations — the engine's validateForPublish() keys
         * rendered as feedback: each one keeps its instruction intact and
         * wears only as much personality as fits beside it. The key names
         * are the engine's contract and never change; the prose speaks
         * THE SLATE like everything else.
         */
        'picks.publish.count' => [
            'pg' => 'This slate needs exactly :size games. Add or trim until it\'s right.',
            'pg13' => 'The slate takes exactly :size games — no more, no less. Fill it out.',
            'r' => ':size games. Not :size-ish. Fix the slate.',
        ],

        'picks.publish.line_missing' => [
            'pg' => 'Every game needs a posted spread before publishing. Swap out any game still waiting on a line.',
            'pg13' => 'No line, no game. Swap out anything still waiting on a spread.',
            'r' => 'No spread, no seat. Cut the games the books won\'t touch.',
        ],

        'picks.publish.whole_line' => [
            'pg' => 'Every line must sit on a half point — no whole numbers, so no ties.',
            'pg13' => 'Half-point lines only. Nobody drives home on a push in this league.',
            'r' => 'Half points only. Pushes are for leagues without the nerve to pick a side.',
        ],

        'picks.publish.not_saturday' => [
            'pg' => 'Only Saturday games from noon Eastern on can go on the slate.',
            'pg13' => 'Saturday, noon to midnight Eastern — that\'s the whole window, and the whole religion.',
            'r' => 'Saturday, noon Eastern onward. No breakfast kickoffs, no Tuesday-night specials.',
        ],

        /*
         * Replaces the old `wrong_week` 2026-08-20. A slate is ONE SATURDAY,
         * not one ESPN week: 2026's Week 1 holds two of them, so the week
         * comparison passed for games a fortnight apart.
         */
        'picks.publish.wrong_saturday' => [
            'pg' => 'One of these games isn\'t on this slate\'s Saturday. Remove it.',
            'pg13' => 'There\'s a game from another Saturday on here. Off it goes.',
            'r' => 'One of these escaped from another Saturday. Round it up.',
        ],

        'picks.publish.started' => [
            'pg' => 'A game on the slate has already kicked off. Swap it out.',
            'pg13' => 'One of these already kicked off. You can\'t pick a game that\'s playing.',
            'r' => 'One of these already kicked. Even this league has rules.',
        ],

        'picks.publish.tiebreaker' => [
            'pg' => 'Pick a tiebreaker game before publishing.',
            'pg13' => 'The slate needs a tiebreaker game. Old league law.',
            'r' => 'No tiebreaker, no slate. The founders would riot.',
        ],

        'picks.publish.tiers' => [
            'pg' => 'Each tier needs exactly five games.',
            'pg13' => 'Five games per tier, three tiers, no freelancing.',
            'r' => 'Five per tier. This is a slate, not a suggestion box.',
        ],

        'picks.publish.featured_metric' => [
            'pg' => "Woodshed's tiebreaker is always the featured game's combined points. Switch the question back.",
            'pg13' => "In Woodshed the question is the featured game's over/under — founders' law. Switch it back.",
            'r' => "Woodshed asks ONE question: the featured game's total. The founders wrote it; you don't get to edit it.",
        ],

        /*
         * Bowl Pick'em's own two (BowlMode::validateCadence). Its slate is
         * every bowl day, not one Saturday, and it holds postseason games
         * only — the rest of the weekly keys above never reach it.
         */
        'picks.publish.bowl_saturday' => [
            'pg' => 'The bowl slate covers every bowl day, not one Saturday. Clear the date off it.',
            'pg13' => 'Bowl season doesn\'t keep a Saturday schedule. Clear the date off the slate.',
            'r' => 'Bowls kick on a Tuesday if TV says so. A Saturday on this slate is a lie — clear it.',
        ],

        'picks.publish.not_postseason' => [
            'pg' => 'Only bowl and playoff games go on the bowl slate. Remove the regular-season game.',
            'pg13' => 'A regular-season game snuck onto the bowl slate. Walk it out.',
            'r' => 'That game already had its season. Bowls and playoff only — out.',
        ],

        /*
         * The clubhouse — one group's home, rebuilt around THE SLATE (the
         * word "board" is retired product-wide, including internals; these
         * are the first keys written for the new vocabulary).
         */
        'group.slate.waiting' => [
            'pg' => 'No slate yet. Your commissioner sets the week\'s games — picks open here the moment it lands.',
            'pg13' => 'No slate yet. The commissioner is on the clock — picks open the second it drops.',
            'r' => 'No slate yet. The commissioner is sitting on the week. Go rattle their cage.',
        ],

        'group.slate.build_prompt' => [
            'pg' => 'This week\'s slate isn\'t set yet — that\'s the commissioner\'s job, and that\'s you.',
            'pg13' => 'No slate, no picks. The week is waiting on you, commissioner.',
            'r' => 'The week doesn\'t exist until you set the slate. That gavel isn\'t decorative.',
        ],

        /*
         * A SATURDAY TOO THIN TO SLATE. The clubhouse takes the build
         * door away and states both numbers plainly above this line —
         * the mode's size and the card's — so this stays mood only. No
         * count and no date rides in here: a register line that carries
         * the facts is a second place for them to go wrong.
         */
        'group.slate.thin' => [
            'pg' => 'There is not enough football on this Saturday to fill your slate. The card fills out next week.',
            'pg13' => 'Not enough football this Saturday to make a real slate. Next week the whole sport clocks in.',
            'r' => 'This Saturday is a warmup with a TV deal. Next week the whole sport clocks in and you can deal a real card.',
        ],

        /*
         * The card holds enough football and only the lines are missing —
         * a wait, not a verdict. Never "next week": the build door comes
         * back on its own the moment the books post.
         */
        'group.slate.lines_pending' => [
            'pg' => 'The games are on the schedule — the sportsbooks just have not priced most of them yet. The build button comes back once they do.',
            'pg13' => 'The games are here. The lines are not. Vegas is still doing its homework — the button comes back when it turns it in.',
            'r' => 'Plenty of football, zero spreads. The books are still hungover from last Saturday. The button comes back when they sober up and post the numbers.',
        ],

        'group.season.empty' => [
            'pg' => 'No weeks in the books yet. Season standings start counting when the first slate goes final.',
            'pg13' => 'Nothing on the ledger yet. Standings start counting the first time a week goes official.',
            'r' => 'Zero weeks settled. Nobody\'s earned a thing here yet — change that Saturday.',
        ],

        /*
         * WHAT A PRIVATE GROUP IS, said under the clubhouse hero — the
         * symmetric half of the room's flavor blurb. The facts (mode,
         * slate size) are the mode's own blurb above this line; this is
         * the one thing the mode cannot say, which is that the container
         * around it is yours and runs to the bowls.
         */
        /*
         * The clubhouse's "not yet" block while the weekly pick'em is dark
         * for the postseason (SlateFeasibility's postseason gate). Under a
         * plain fact line; it must not point at a next Saturday.
         */
        'group.slate.postseason' => [
            'pg' => 'The weekly slates are done until next season. Your standings stay right where you left them.',
            'pg13' => 'The weekly grind is off for bowl season. The season stands exactly as it finished.',
            'r' => 'No weekly slate until next fall. The season is in the books, and so is every bad pick in it.',
        ],

        /*
         * The clubhouse's one card while the bowl pick'em is open
         * (App\Support\Bowl). The group keeps its season; this only says
         * where the game went. The title beside it stays plain.
         */
        /*
         * THE BOWL SCREEN, slice 5's door half (bowl-pickem.md). Pick'em is a
         * LOUD surface. `bowl.door.sent` is said only to an address that has
         * an account; the door's design cannot hide that, the limits bound it.
         */
        'bowl.closed' => [
            'pg' => "Bowl Pick'em isn't open yet. Check back when bowl season kicks off.",
            'pg13' => "Bowl Pick'em isn't open yet. The bowls are coming; the door opens before they do.",
            'r' => "Bowl Pick'em isn't open yet. Patience. The bowls aren't going anywhere, and neither is this door.",
        ],

        'bowl.pitch' => [
            'pg' => 'Every bowl, one slate. Pick the winners. Name and email, and you are in.',
            'pg13' => 'Every bowl, one slate, pick the winner. No spread to sweat. Name and email gets you in.',
            'r' => 'Every bowl, one slate, straight up. No spread to hide behind. Name, email, go.',
        ],

        'bowl.pitch_group' => [
            'pg' => ':group is picking every bowl. Name and email, and you are in with them.',
            'pg13' => ':group is picking every bowl straight up. Name and email puts you in with them.',
            'r' => ':group is picking every bowl straight up and keeping score. Name, email, get in there.',
        ],

        /*
         * Under the door's one button (slice 10): what it costs and what
         * happens next, for somebody who followed a friend's link and has
         * never seen the app. Every register says the same three facts — it
         * is free, there is no password, one email follows — because a
         * stranger deciding whether to type an address is owed all three.
         */
        'bowl.door.promise' => [
            'pg' => 'Free to play, and no password to remember. We send one email to confirm it is you.',
            'pg13' => "Free, and no password. One email to confirm it's you, and that's all the paperwork.",
            'r' => "Free. No password. One email to confirm you're real, and then it's all trash talk.",
        ],

        'bowl.door.sent' => [
            'pg' => 'That email already has an account. We sent a sign-in link to it — tap it and you are in.',
            'pg13' => 'That email is already one of ours. A sign-in link is on its way — tap it and you are seated.',
            'r' => 'That email is already on the roster. Your sign-in link is in the mail — tap it and take your seat.',
        ],

        'bowl.door.dead' => [
            'pg' => "That group link doesn't work anymore. You can still play: every bowl is on the slate.",
            'pg13' => "That group link is a dud. Ask for a fresh one — or just play, every bowl's on the slate.",
            'r' => "That group link is dead. Get a new one from whoever sent it, or play anyway — the bowls don't care.",
        ],

        /*
         * Over the read-only slate a guest sees under the door: the cards
         * look like the ones a player taps, and these do nothing, so the line
         * says where the taps start.
         */
        'bowl.preview' => [
            'pg' => 'Every game you would be picking. Sign up above and these cards take your picks.',
            'pg13' => "Here's everything you'd be picking. Get in above and these cards go live.",
            'r' => "Here's everything you'd be picking. Get in above; these cards don't take picks from the sidelines.",
        ],

        'bowl.seated' => [
            'pg' => "You're in. Every bowl is yours to pick.",
            'pg13' => "You're in. Every bowl, straight up. Make them count.",
            'r' => "You're in. Every bowl, straight up, no excuses.",
        ],

        'bowl.seated_group' => [
            'pg' => "You're in, and you're with :group. Every bowl is yours to pick.",
            'pg13' => "You're in with :group. Every bowl, straight up. Make them count.",
            'r' => "You're in with :group. Every bowl, straight up. Now beat them.",
        ],

        /*
         * How a pick is made, said once, on the visit that takes the seat
         * (slice 10): there is no submit button to imply it. The instruction
         * comes first in every register: tap, it saves, it can change until
         * kickoff. Shown only to a reader whose taps count.
         */
        'bowl.how' => [
            'pg' => 'Tap a team to pick it. Every pick saves on its own, and you can change it until that game kicks off.',
            'pg13' => "Tap a team and it's picked. It saves itself, and you can change your mind until that game kicks off.",
            'r' => "Tap a team and it's picked. It saves itself. Flip-flop all you want until that game kicks off.",
        ],

        /*
         * Once over the pick list, never on a card (bowl-season-refresh.md,
         * checkpoint 4). The fact is first in every register, and both halves
         * of it: the line can move, and who earns the bonus goes by where it
         * closes. :line is BowlMode::UPSET_LINE.
         */
        'bowl.lines.move' => [
            'pg' => 'Lines move until kickoff. An underdog of :line or more at the close pays :bonus if it wins.',
            'pg13' => 'Lines move until kickoff. An underdog of :line or more at the close pays :bonus if it wins. Underdogs are fickle.',
            'r' => 'Lines move until kickoff. An underdog of :line or more at the close pays :bonus if it wins. Take it up with Vegas, not us.',
        ],

        /*
         * Under the pick list's quick filters, one line per filter. The tabs
         * are plain (Playoff, Top 25, The rest) because a joke cannot say
         * what a control does; this is where the joke lives. "Blue Ribbon" is
         * the founder's: a prize in PG, a cold one in the other two.
         */
        'bowl.view.playoff' => [
            'pg' => 'Win or go home. These pay the most.',
            'pg13' => 'Win or go home. These pay the most, so pick like it.',
            'r' => 'Win or go home. These pay the most, so sober up first.',
        ],

        'bowl.view.ranked' => [
            'pg' => 'Blue ribbon bowls. Worth staying up for.',
            'pg13' => 'Blue Ribbon bowls. Beverage-worthy in every sense.',
            'r' => 'Blue Ribbon bowls. Pick first, pour second. The other order is how bad picks happen.',
        ],

        'bowl.view.rest' => [
            'pg' => 'The quiet ones. They all count.',
            'pg13' => 'Certified snoozers, until one of them decides your season.',
            'r' => 'Certified snoozers. Sleep on them and lose the whole thing by two.',
        ],

        /*
         * THE STOCKING STUFFER BOWL CHALLENGE (Bowl::CHALLENGE): everybody who plays,
         * and the only standings with a prize. These lines and the ones
         * about a private group have to name which is which in every
         * register: a reader who thinks their family group pays out has
         * been misled, not teased. `rules` is fact and reads the same on
         * every rung.
         */
        'bowl.challenge.prize' => [
            'pg' => 'First place wins a :prize. Everybody who plays is in it, and it is free.',
            'pg13' => "First place wins a :prize. Everybody who plays is in it, and it's free.",
            'r' => 'First place wins a :prize. Everybody who plays is in it, and second place wins nothing.',
        ],

        /*
         * HOW THE CHALLENGE IS WON, one fact a line on its own page. The same
         * words in every register from `win` on: they decide who is paid.
         */
        'bowl.challenge.who' => [
            'pg' => 'Everybody who plays is in it, and it is free.',
            'pg13' => "Everybody who plays is in it, and it's free.",
            'r' => "Everybody who plays is in it, it's free, and second place wins nothing.",
        ],

        'bowl.challenge.win' => [
            'pg' => 'Most points after the national title game wins.',
            'pg13' => 'Most points after the national title game wins.',
            'r' => 'Most points after the national title game wins.',
        ],

        'bowl.challenge.tie' => [
            'pg' => "A tie goes to the closest guess at that game's total points. We'll ask for yours before it kicks off.",
            'pg13' => "A tie goes to the closest guess at that game's total points. We'll ask for yours before it kicks off.",
            'r' => "A tie goes to the closest guess at that game's total points. We'll ask for yours before it kicks off.",
        ],

        'bowl.challenge.still' => [
            'pg' => 'If the guesses are equally close, whoever picked more winners takes it, then whoever saved their final guess first.',
            'pg13' => 'If the guesses are equally close, whoever picked more winners takes it, then whoever saved their final guess first.',
            'r' => 'If the guesses are equally close, whoever picked more winners takes it, then whoever saved their final guess first.',
        ],

        'bowl.challenge.delivery' => [
            'pg' => "The gift card is digital and goes to the winner's email address, so confirm yours.",
            'pg13' => "The gift card is digital and goes to the winner's email address, so confirm yours.",
            'r' => "The gift card is digital and goes to the winner's email address, so confirm yours.",
        ],

        'bowl.challenge.meta' => [
            'pg' => 'Every bowl, one slate, pick the winners. Free to play, and first place in the :challenge wins a :prize.',
            'pg13' => 'Every bowl, one slate, pick the winners. Free to play, and first place in the :challenge wins a :prize.',
            'r' => 'Every bowl, one slate, pick the winners. Free to play, and first place in the :challenge wins a :prize.',
        ],

        'bowl.challenge.meta_group' => [
            'pg' => ':group is picking every bowl. Join them, and the same picks enter you in the :challenge, where first place wins a :prize.',
            'pg13' => ':group is picking every bowl. Join them, and the same picks enter you in the :challenge, where first place wins a :prize.',
            'r' => ':group is picking every bowl and keeping score. Get in there, and the same picks enter you in the :challenge, where first place wins a :prize.',
        ],

        'bowl.groups.same' => [
            'pg' => 'There is no prize in a group, only in the :challenge. One set of picks counts in both.',
            'pg13' => 'No prize in a group, only in the :challenge. One set of picks counts in both.',
            'r' => 'No prize in a group, only in the :challenge. One set of picks counts in both, so a bad one follows you everywhere.',
        ],

        'bowl.groups.private' => [
            'pg' => 'Private group. No prize, just for fun.',
            'pg13' => 'Private group. No prize, only bragging.',
            'r' => 'Private group. No prize, only gloating.',
        ],

        'bowl.groups.start' => [
            'pg' => 'The same picks, with your own standings. There is no prize.',
            'pg13' => 'Same picks, your own standings. No prize, only bragging.',
            'r' => 'Find out which of your friends knows ball. No prize, only proof.',
        ],

        'bowl.groups.created' => [
            'pg' => ':group is ready. Share the link to fill it.',
            'pg13' => ':group is live. Send the link and fill it up.',
            'r' => ':group is live. Send the link and start the trash talk.',
        ],

        /*
         * One line under a Bowl Group's name on the Standings screen, on the
         * row that opens its invite. It leads with the plain word in every
         * register and has to fit one line at 390px: the row truncates.
         */
        'bowl.groups.invite' => [
            'pg' => 'Invite with the link or the code.',
            'pg13' => 'Invite with the link, or read out the code.',
            'r' => 'Invite with the link, or shout the code.',
        ],

        /*
         * THE TIEBREAKER (GuessTitleTotal). `ask` says both halves in every
         * register: it is both teams added together, and it settles a tie.
         */
        'bowl.guess.ask' => [
            'pg' => 'How many points will both teams score, added together? The closest guess wins a tie.',
            'pg13' => 'How many points will both teams score, added together? Closest guess wins a tie.',
            'r' => 'How many points will both teams score, added together? Closest guess wins a tie, and second place wins nothing.',
        ],

        'bowl.guess.invalid' => [
            'pg' => 'Enter a whole number from :min to :max.',
            'pg13' => 'Enter a whole number from :min to :max.',
            'r' => 'Enter a whole number from :min to :max. Be serious.',
        ],

        'bowl.guess.locked' => [
            'pg' => 'The title game kicked off, and guesses lock at kickoff. Nothing changed.',
            'pg13' => 'The title game kicked. Guesses lock at kickoff, so nothing changed.',
            'r' => 'Too late, it kicked. Nothing changed.',
        ],

        'bowl.guess.unconfirmed' => [
            'pg' => 'That guess was not saved. Confirm your email and you can guess again.',
            'pg13' => 'That guess did not save. Your email is unconfirmed, so your entry is on hold.',
            'r' => 'That guess did not save. No confirmed email, no entry. Fix it and come back.',
        ],

        'bowl.guess.no_entry' => [
            'pg' => 'Pick a game first. A guess only breaks a tie between people who are picking.',
            'pg13' => 'Pick a game first. There is no tie to break until you have picks in.',
            'r' => 'Pick a game first. You cannot tie anybody with no picks.',
        ],

        'bowl.guess.changed' => [
            'pg' => 'That guess was not saved. Reload the page and try again.',
            'pg13' => 'That guess did not save. Reload the page and try again.',
            'r' => 'That guess went nowhere. Reload the page and try again.',
        ],

        /*
         * THE BOWL SCREEN's cards. Every line a card says
         * after a tap states what happened to the pick first, plainly, in
         * every register: the reader has to know whether it saved before
         * they are owed a joke. `bowl.pick.failed` is the one the BROWSER
         * shows, when the request never came back, so it cannot name a
         * cause; the rest are MakeBowlPick's refusals.
         */
        'bowl.pick.locked' => [
            'pg' => 'That game kicked off, and picks lock at kickoff. Nothing changed.',
            'pg13' => 'That game kicked. Picks lock at kickoff, so nothing changed.',
            'r' => 'Too late, that one kicked. Nothing changed.',
        ],

        'bowl.pick.unconfirmed' => [
            'pg' => 'That pick was not saved. Confirm your email and you can pick again.',
            'pg13' => 'That pick did not save. Your email is unconfirmed, so your entry is on hold.',
            'r' => 'That pick did not save. No confirmed email, no entry. Fix it and come back.',
        ],

        'bowl.pick.no_seat' => [
            'pg' => 'That pick was not saved. Reload the page to get back in.',
            'pg13' => 'That pick did not save. Your seat went missing; reload the page to get it back.',
            'r' => 'That pick did not save. You lost your seat somewhere. Reload and take it back.',
        ],

        'bowl.pick.changed' => [
            'pg' => 'That pick was not saved. This game changed while you were looking; take another look.',
            'pg13' => 'That pick did not save. The game changed under you. Look again, then pick.',
            'r' => 'That pick did not save. The game moved on without you. Look again.',
        ],

        'bowl.pick.failed' => [
            'pg' => 'That pick did not save. Tap again, and reload the page if it keeps happening.',
            'pg13' => 'That pick did not go through. Tap again, and reload if it keeps ghosting you.',
            'r' => 'That pick went nowhere. Tap again, and reload if it keeps ghosting you.',
        ],

        /*
         * A TBD game. It never says WHEN: the app holds no fact about when a
         * matchup is decided, and a guessed date is a promise nobody made.
         */
        'bowl.tbd' => [
            'pg' => 'Teams not set yet. You can pick this one when they are.',
            'pg13' => 'Teams not set yet. Picks open the moment they are.',
            'r' => 'Teams not set yet. Nobody to pick, nobody to blame.',
        ],

        /*
         * The unconfirmed band (bowl-pickem.md, "The confirmation rule").
         * Inside the window it names the deadline; past it the screen says
         * one thing. Both are about the EMAIL: neither may read as the
         * contest closing or a game locking.
         *
         * THE STANDINGS LINE. Bowl::confirmationLine() hands this same pair
         * to every other confirmation surface a bowl-house reader meets: the
         * nudge on Home and Account, the confirmation mail and the day-11
         * warning. The two mails are queued, so they pass `for:`.
         */
        'bowl.confirm.window' => [
            'pg' => 'Confirm your email by :deadline to keep your picks on the standings.',
            'pg13' => 'Confirm your email by :deadline, or your picks come off the standings.',
            'r' => 'Confirm your email by :deadline or your picks get benched.',
        ],

        'bowl.confirm.lapsed' => [
            'pg' => 'Confirm your email to get back on the standings. Your picks are saved and waiting.',
            'pg13' => 'Confirm your email to get back on. Your picks are saved; they just do not count until you do.',
            'r' => 'Confirm your email to get back on. Your picks are benched until you do.',
        ],

        'bowl.standings.empty' => [
            'pg' => 'Nobody is on the standings yet. Make a pick and be the first.',
            'pg13' => 'Nobody on the standings yet. First pick in gets the top spot, for now.',
            'r' => 'The standings are empty. Make a pick and enjoy first place while it lasts.',
        ],

        /*
         * Over the list of who is in, until the first bowl is final. The
         * count and the kickoff are printed beside it as plain facts read
         * off the slate, so no register repeats either one; every register
         * says what starts the table.
         */
        'bowl.standings.waiting' => [
            'pg' => 'The standings start with the first final score.',
            'pg13' => "The standings start with the first final. Until then, everybody's undefeated.",
            'r' => "The standings start with the first final. Until then you're all undefeated. Enjoy the lie.",
        ],

        /*
         * HOME WHILE THE BOWL PICK'EM IS OPEN (bowl-season-refresh.md,
         * checkpoint 3): the one headline over the snow, under the string of
         * lights. Every register opens with the same plain fact, because the
         * string is hidden from a screen reader and these are its words.
         * Two lines of a phone at most, so the cards under it never move.
         *
         * `:standing` is whole sentences from the screen: "11-3. 3rd of 24."
         */
        'bowl.home.none' => [
            'pg' => ':games. None picked.',
            'pg13' => ':games. None picked. Bold strategy.',
            'r' => ':games. None picked. What exactly are you waiting for?',
        ],

        'bowl.home.some' => [
            'pg' => ':lit lit. :left to go.',
            'pg13' => ":lit lit. :left to go. It's awfully dark out here.",
            'r' => ":lit lit. :left to go. This string won't light itself.",
        ],

        'bowl.home.all' => [
            'pg' => ':all lit.',
            'pg13' => ":all lit. Now that's a sight.",
            'r' => ':all lit. Shame if the picks were bad.',
        ],

        'bowl.home.live' => [
            'pg' => ':games on right now.',
            'pg13' => ':games on right now. Get in here.',
            'r' => ':games on right now. Your picks are out there unsupervised.',
        ],

        'bowl.home.results' => [
            'pg' => ':standing',
            'pg13' => ':standing Plenty left to get wrong.',
            'r' => ':standing Plenty of time to blow it.',
        ],

        'bowl.home.guess' => [
            'pg' => ':standing One guess left to make.',
            'pg13' => ':standing One guess left to make.',
            'r' => ':standing One guess left. Make it.',
        ],

        'bowl.home.idle' => [
            'pg' => ':standing',
            'pg13' => ':standing Nothing to do but wait.',
            'r' => ':standing Nothing to do but sit there and sweat.',
        ],

        // On the pine card, above a group's name field.
        'bowl.home.groups' => [
            'pg' => 'Start a group, send the link, get your own standings.',
            'pg13' => 'Start a group, send the link, and find out who actually knows ball.',
            'r' => 'Start a group, send the link, and talk trash with standings to back it up.',
        ],

        'group.bowl.door' => [
            'pg' => 'The weekly slates are done for the year. Every bowl is on one slate now: pick the winners.',
            'pg13' => 'The weekly grind is over. Every bowl, one slate, pick the winner. Your season stays right here.',
            'r' => 'Season\'s in the books. Every bowl, one slate, straight up. No spread to hide behind this time.',
        ],

        'group.private.frame' => [
            'pg' => 'A private group: invite-only, one mode, and the standings run all season.',
            'pg13' => 'Yours, invite-only, all season. Nobody walks in off the street and nobody walks out clean.',
            'r' => 'Invite-only and season-long. Every week goes on the ledger, and the ledger has a long memory.',
        ],

        /*
         * A PUBLIC ROOM WHOSE SATURDAY IS GONE. A room has no
         * commissioner and no next week, so the waiting line — "the
         * commissioner is on the clock" — is a lie on a card like this.
         * The room keeps its URL forever, so the card still travels.
         */
        'group.room.past' => [
            'pg' => 'This room\'s Saturday is done. Your picks are still in there.',
            'pg13' => 'That Saturday is in the books. The receipts are still inside.',
            'r' => 'This room already happened. The evidence is still in there if you\'re brave.',
        ],

        /*
         * A ROOM WITH NO CARD THIS WEEK. Same lie as group.room.past and
         * a different week: a room has no commissioner, so "the
         * commissioner is sitting on the week" names somebody who does
         * not exist. The past line cannot cover it either — that one
         * promises picks are still in there, and a room whose slate never
         * landed has none.
         */
        'group.room.no_card' => [
            'pg' => 'This room has no card this week. The Lobby has rooms with games in them.',
            'pg13' => 'No card in this room. The Lobby is full of ones that have games.',
            'r' => 'This room has nothing on it. Go find one that does.',
        ],

        /*
         * The creation wizard: name, THE GAME, the invite moment. The
         * one-season rule rides create.mode.hint — fine print that must
         * stay legible in every register, because it is the rule the
         * pivot modal later holds people to.
         */
        'create.subheading' => [
            'pg' => 'Give your group a name — the one your people will see all season.',
            'pg13' => 'Name the group. Choose wisely — it\'s on the standings all season.',
            'r' => 'Name the group. This is what somebody loses to every week, so make it hurt.',
        ],

        'create.mode.hint' => [
            'pg' => 'Your group plays one game for the whole season. You can change it once, and everyone in the group is told.',
            'pg13' => 'One game, all season. You get a single mid-season change, and the whole group hears about it.',
            'r' => 'One game, all season. You get exactly one change of heart, and the group gets a note about it — no quiet rewrites.',
        ],

        'create.share.text' => [
            'pg' => 'Join my :group pick\'em group — use code :code.',
            'pg13' => 'Join :group. Code :code. Bring your best calls.',
            'r' => 'Join :group. Code :code. Bring picks or bring excuses.',
        ],

        /*
         * The mode pivot — one per season, announced. The blocked lines
         * carry the WHY, because a refused lever with no reason reads as
         * a bug.
         */
        'mode.change.warning' => [
            'pg' => 'One change per season — this is it. The group\'s slates switch to the new mode from the next published week.',
            'pg13' => 'This is your one change this season. Once you pull it, the lever\'s gone until next year.',
            'r' => 'One lever, one pull, one season. After this the league office stops taking your calls.',
        ],

        'mode.change.note' => [
            'pg' => 'Everyone in the group gets a note about the change.',
            'pg13' => 'Everyone gets a note — nobody finds out from the standings.',
            'r' => 'Everyone gets a note. Rule changes in the dark are how leagues die.',
        ],

        'mode.change.done' => [
            'pg' => 'Done — your group plays :mode now.',
            'pg13' => ':mode it is. The group\'s been told.',
            'r' => ':mode it is. The note\'s out — brace for the group chat.',
        ],

        'mode.change.blocked.used' => [
            'pg' => 'Your group already changed its mode this season — one change is the limit.',
            'pg13' => 'That was the one change. The league runs on this rule; see you next season.',
            'r' => 'You already pulled the lever this season. It doesn\'t grow back.',
        ],

        'mode.change.pick_one' => [
            'pg' => 'Pick the new mode first.',
            'pg13' => 'Pick the new mode first — the lever needs a target.',
            'r' => "Pick a mode before pulling the lever. It's not a slot machine.",
        ],

        'mode.change.blocked.inflight' => [
            'pg' => 'A week is still being played. The game can change after it goes official.',
            'pg13' => 'There\'s a live week on the table. Let it settle, then change the game.',
            'r' => 'Mid-hand rule changes? No. Let the week settle first.',
        ],

        /*
         * The commissioner's wizard — five stations, one ritual. The
         * whole-point-law line rides wizard.lines.hint; the half-point
         * grid is the league's own physics and gets said plainly in every
         * register.
         */
        'wizard.games.hint' => [
            'pg' => 'The suggestions are a starting point — every slot is yours to change.',
            'pg13' => 'Suggestions get you started; the commissioner gets the last word.',
            'r' => 'The suggestions are advice. You were elected for a reason.',
        ],

        'wizard.games.empty' => [
            'pg' => 'No games on the slate yet. Add from the list below, or fill it from suggestions.',
            'pg13' => 'Blank slate. Fill it from suggestions, or hand-pick like a purist.',
            'r' => 'Blank slate. Auto-fill it, or do it the hard way and own the results.',
        ],

        'wizard.no_candidates' => [
            'pg' => 'No eligible games for this week yet — lines are still being posted.',
            'pg13' => 'Nothing eligible yet. The books haven\'t posted this week\'s lines.',
            'r' => 'Nothing to slate yet. Even the books are still thinking.',
        ],

        'wizard.tiers.hint' => [
            'pg' => 'Sort the slate into tiers — tier 1 games pay the most. Five in each.',
            'pg13' => 'Tier 1 is where the points live. Five per tier — spend them wisely.',
            'r' => 'The big points live up top. Put the real games there and own the fallout.',
        ],

        'wizard.lines.hint' => [
            'pg' => 'Nudge a line one whole point at a time, up to 3 off the book — every line stays on a half point, so every pick wins or loses, never ties.',
            'pg13' => 'One whole point per tap, up to 3 off the book. Lines live on half points — no pushes in this league, ever.',
            'r' => 'Whole-point nudges, half-point lines, 3 off the book at most. Ties are a failure of leadership.',
        ],

        'wizard.tiebreaker.hint' => [
            'pg' => 'Pick the tiebreaker game and its question — the closest call settles tied weeks.',
            'pg13' => 'Choose the week\'s question. When the top of the room ties, the closest call takes it.',
            'r' => 'Pick the question that settles the arguments. Somebody\'s going to lose by one yard of it.',
        ],

        'wizard.preview.hint' => [
            'pg' => 'This is exactly what your group will see. Look it over, then publish.',
            'pg13' => 'What you see here is what they get. Look it over, then send it.',
            'r' => 'This is the week you\'re about to hang on the wall. Look hard, then publish.',
        ],

        'wizard.deadline' => [
            'pg' => 'Publish by :due, or the standard slate publishes itself so your group never misses a week.',
            'pg13' => 'The clock says :due. Miss it and the standard slate ships without you.',
            'r' => ':due, commissioner. Miss it and the league office publishes for you — and takes the credit.',
        ],

        'wizard.published' => [
            'pg' => 'The slate is published — your group can start picking.',
            'pg13' => 'Slate\'s up. Let the second-guessing begin.',
            'r' => 'Slate\'s up. May God have mercy on their picks.',
        ],

        'wizard.already_published' => [
            'pg' => 'This week\'s slate is already out. Your group is picking against it right now.',
            'pg13' => 'The week is out the door — the clubhouse owns it now.',
            'r' => 'Published means published. Go watch them wrestle with your lines.',
        ],

        'leaderboard.empty' => [
            'pg' => 'Nothing on the ledger for this window yet. XP lands as picks land.',
            'pg13' => 'Nobody\'s earned a thing in this window. First pick plants the flag.',
            'r' => 'An empty leaderboard is a dare. Go make some picks.',
        ],

        'history.empty' => [
            'pg' => 'No settled weeks yet. Your results collect here after each week goes official.',
            'pg13' => 'Nothing in the books yet. Every settled week files itself here — wins and otherwise.',
            'r' => 'No history yet. Play a week and this page starts keeping receipts.',
        ],

        /*
         * THE MARQUEE PRICE, refused. A Spotlight seat costs a Tallboy and
         * this wallet is short — so the line has to do two jobs: say WHY the
         * tap did nothing, and point at the shelves that are free, because
         * the Lobby is the front door for anybody without a private group
         * and nobody may read this as "the Lobby is closed to me".
         */
        /*
         * THE WAGER, refused for money. Distinct from the marquee's refusal
         * because the reader is standing on a pick sheet rather than in the
         * store: nothing to redirect them to, so it says what the cooler
         * costs and where the next one comes from.
         */
        /*
         * THE EXPLAINER's three subheadings. Register copy AROUND the rules,
         * never instead of them: the numbers on that screen come from the
         * constants that pay them, and these lines only frame what the
         * reader is about to read. The cooler line is the one a reader plans
         * a week with, so all three registers say the SAME rule — only the
         * attitude moves.
         */
        'picks.how.currency' => [
            'pg' => 'Earned everywhere you play. Spent in the Lobby, and only there.',
            'pg13' => 'You earn them everywhere. You spend them in the Lobby — nowhere else takes them.',
            'r' => 'Earned everywhere, spent in the Lobby. Your private league does not take them and never will.',
        ],

        'picks.how.cooler' => [
            'pg' => 'A weekly top-off that depends on what you are holding — so running low is temporary, and hoarding stops paying.',
            'pg13' => 'The weekly top-off reads your balance: broke gets restocked, comfortable gets a splash, stocked gets nothing.',
            'r' => 'The cooler reads your balance before it pours. Broke? Restocked. Sitting on a pile? Enjoy the pile — it stops growing.',
        ],

        'picks.how.rooms' => [
            'pg' => 'Only the Spotlight shelf charges. Everything else is free to enter.',
            'pg13' => 'One shelf charges. The rest are free — nobody is priced out of the Lobby.',
            'r' => 'One shelf costs a Tallboy. The rest are free, so being broke is never the reason you did not play.',
        ],

        'picks.tallboy.too_light' => [
            'pg' => 'A Tallboy costs one credit and your cooler is empty. Play the week out — the cooler restocks.',
            'pg13' => "You're out of Tallboys. Keep playing: the cooler restocks every week, and wins pour their own.",
            'r' => 'Empty cooler, no wager. Go win something — the cooler restocks weekly and it does not care how you feel about it.',
        ],

        'contest.room.too_light' => [
            'pg' => 'That one costs a Tallboy and your cooler is empty. The Conference and Quick hits rooms are free — play one and earn some.',
            'pg13' => "Spotlight seats cost a Tallboy, and you're short. Conference and Quick hits are free — go win some back.",
            'r' => "You cannot afford this room. Conference and Quick hits don't charge — start there and stop being broke.",
        ],

        'contest.room.full' => [
            'pg' => 'That room just filled up. A fresh one should be open right below it.',
            'pg13' => 'Too slow — that room\'s full. The next one\'s already open.',
            'r' => 'Room\'s full. The next one\'s open — move faster this time.',
        ],

        'contest.room.winner' => [
            'pg' => ':name wins the week.',
            'pg13' => ':name takes the week.',
            'r' => ':name ran this room. Everyone else, form an orderly line to complain.',
        ],

        /*
         * The collapsed closed-shelf line — one muted sentence where a
         * gray wall of dashed rows used to stand. :list is the shapes the
         * Saturday could not seat, already ·-joined.
         */
        'lobby.shelf.also' => [
            'pg' => 'Also on this shelf when the schedule allows: :list.',
            'pg13' => 'When the schedule allows, this shelf also stocks :list.',
            'r' => 'This shelf also stocks :list — when the Saturday earns it.',
        ],

        'lobby.publics.empty' => [
            'pg' => 'Public rooms open when the week\'s slate posts. Check back — there\'s always a seat.',
            'pg13' => 'Rooms open when the week\'s slate drops. Come back and grab a seat before they fill.',
            'r' => 'No rooms open. When the slate drops, seats go fast — don\'t be the one refreshing at kickoff.',
        ],

        'lobby.first_run.body' => [
            'pg' => 'Three ways to play, all against the spread. Start a group and bring your people.',
            'pg13' => 'Three games, one league office, zero pushes. Pick your poison and drag your group in.',
            'r' => 'Three games, no pushes, nowhere to hide. Pick one and go recruit somebody to beat.',
        ],

        /*
         * THE TWO PRODUCTS, told apart — one definition line under each
         * of My Picks' two section headings, the same two the group
         * switcher's menu shows (2026-09-01). The DEFINITION is the
         * instruction, so every register keeps its load-bearing facts
         * intact (invite-only + all season / open to anyone + one
         * Saturday). The joke rides the end of the line, never the
         * middle of it.
         *
         * `picks.groups.subheading` came back with the "My Groups"
         * heading; `picks.whereplay.subheading` retired with the one
         * "Where you play" stack it sat under. `picks.rooms.subheading`
         * survives because the FIRST RUN still names the public product
         * over the lobby door, where there are no cards to say it.
         */
        /*
         * THE OVERVIEW'S ONE DEFINITION (pass 2, 2026-09-01). The screen
         * used to carry a Voice line under every heading — five on the
         * seated tab, 60px each over an 87px card. It keeps ONE, here,
         * spent on the noun a day-one reader lacks: a public room is a
         * one-Saturday thing, and the groups above it are not. The
         * contrast is the whole line. A played room leaves this section
         * (History holds it), and the Lobby door under the cards is where
         * the rest are joined.
         */
        'picks.contests.subheading' => [
            'pg' => 'Public rooms, one Saturday each. Your groups up there run all season.',
            'pg13' => 'Public rooms, one Saturday each — win it or wait for next week. Your groups up there run all season.',
            'r' => 'Public rooms: one Saturday, one verdict, then they\'re gone. Your groups up there are stuck with you all season.',
        ],

        'picks.rooms.subheading' => [
            'pg' => 'Public rooms, open to anyone. Each one plays a single Saturday.',
            'pg13' => 'Public and open to anyone. One Saturday each — win it or wait for the next.',
            'r' => 'Open to anybody with a thumb. One Saturday, one verdict, no rematch.',
        ],

        /*
         * The first run's group path, over the three mode doors. The
         * doors say what each MODE is; this says what the thing you are
         * about to create is — a season-long room of your own people.
         */
        'picks.first_run.group' => [
            'pg' => 'Your own private group: invite your people, pick one mode, and play every week this season.',
            'pg13' => 'Your group, your people, one mode all season. Somebody has to be the commissioner.',
            'r' => 'Your group, your people, one mode all season. Build it and start collecting victims.',
        ],

        /*
         * THE HERO'S LINE — the one card closest to locking, on My Picks.
         * Kickoff stakes, said once; the button under it stays plain
         * ("Make your picks"), because an affordance you cannot read is
         * a joke that ate its instruction. Roast the SLATE and the blank
         * pick, never the reader.
         */
        /*
         * THE ENTRY IS IN — the one line the pick surface says of its own
         * accord, on the act that completes the entry and never again.
         * Roast the SLATE, never the reader: this fires the moment
         * somebody has done everything the app asked of them, which is
         * the worst possible moment to be clever at their expense.
         */
        'picks.entry.celebration' => [
            'pg' => 'Your entry is in — every game picked, tiebreaker called. Good luck Saturday.',
            'pg13' => "Entry's in. Every game picked, tiebreaker called — now go let this slate embarrass itself.",
            'r' => "Entry's in. Every game picked, tiebreaker called, and the slate can go do its worst.",
        ],

        'picks.hero.zinger' => [
            'pg' => 'Kickoff is the deadline. Get your calls in while they still count.',
            'pg13' => 'Every game you leave blank grades as a zero. Kickoff does not wait for you.',
            'r' => 'A blank pick is a zero with your name on it. Go be wrong on purpose instead.',
        ],

        /*
         * ALL IN — every entry the reader holds is complete, said on the
         * week tab where the ask used to be. The lead-in ("All in.")
         * stays plain in every register because it is the STATE; this
         * line is the part that gets to have a voice. Roast the picks
         * once they are out of the reader's hands, never the reader who
         * just did everything the app asked.
         */
        'picks.allin.body' => [
            'pg' => 'Every entry is in. Nothing left to do but watch.',
            'pg13' => 'Every entry is in. The picks are on their own now.',
            'r' => 'Every entry is in. Your picks are out there alone, and a couple of them already look nervous.',
        ],

        /*
         * YOU WON A WEEK — the payoff banner atop Results, and the only
         * celebration in the house that is not on the pick surface. It
         * ARRIVES rather than firing on an act, so the line has to carry
         * the whole moment on its own: what you won, where, and what it
         * paid. Roast the field and the recount, never the reader — this
         * is the one screen where the reader has already won.
         */
        'picks.payoff.banner' => [
            'pg' => 'You won the week in :group — :points points. Take a bow.',
            'pg13' => 'You took the week in :group. :points points, and the standings agree.',
            'r' => 'You won the whole week in :group. :points points, and somebody in there is still demanding a recount.',
        ],

        'picks.payoff.banner_many' => [
            'pg' => 'You won the week in :count groups. Take the victory lap.',
            'pg13' => 'Winner in :count groups this week. Act like you expected it.',
            'r' => ':count groups, :count wins. Go collect your receipts everywhere at once.',
        ],

        /*
         * THE RESULTS TAB, before anything has settled. Not an apology —
         * a Saturday that has not happened yet, said plainly enough that
         * nobody reads the empty tab as a broken one.
         */
        'picks.results.empty' => [
            'pg' => 'Nothing settled yet — results land after Saturday.',
            'pg13' => 'Nothing settled yet. Results land after Saturday, and so does the arguing.',
            'r' => 'Nothing settled yet. Saturday pays out, and then somebody has some explaining to do.',
        ],

        /*
         * THE NEXT-UP SLOT — Home's one prioritized nudge, resolved by
         * PickemPulse's ladder. The line carries the count or the stakes;
         * the CTA under it stays plain in every register (never let the
         * joke eat the instruction). Roast the empty slate, the blank
         * box, the quiet group — never the reader.
         */
        'picks.next.due' => [
            'pg' => ':picks still open. The games will not wait.',
            'pg13' => ':picks sitting there blank. Kickoff does not care about your weekend plans.',
            'r' => ':picks left and the clock has zero chill. Half-finished slates lose whole weeks.',
        ],

        'picks.next.fresh' => [
            'pg' => 'The new slate is up in :group.',
            'pg13' => "Fresh slate just dropped in :group. The spreads aren't getting any friendlier.",
            'r' => 'New slate in :group, and every game on it is ready to embarrass somebody.',
        ],

        'picks.next.tiebreaker' => [
            'pg' => 'One number between you and a finished entry.',
            'pg13' => "Everything's picked but the tiebreaker. Don't lose a week to a blank box.",
            'r' => 'A full slate of picks and a blank tiebreaker — half-point weeks die on that box. Type the number.',
        ],

        'picks.next.build' => [
            'pg' => ':group is waiting on this week\'s slate.',
            'pg13' => 'Commissioner, :group has nothing to pick. The slate will not build itself.',
            'r' => ':group is staring at an empty week. Build the slate before somebody starts a committee.',
        ],

        'picks.next.invite' => [
            'pg' => ':group is quiet. Invite your people.',
            'pg13' => 'Right now :group is a group chat with extra steps. Send the link.',
            'r' => 'A trash-talk group with nobody in it is a diary with standings. :group needs bodies — send the link.',
        ],

        'picks.next.live' => [
            'pg' => 'Games are live. See where your picks stand.',
            'pg13' => 'The scores are moving and your picks are out there fending for themselves.',
            'r' => 'Your picks are live and a couple of them are already letting you down. Go look.',
        ],

        'picks.next.won' => [
            'pg' => 'You won the week in :group. Take a bow.',
            'pg13' => 'You won the week in :group. Modesty is optional and not recommended.',
            'r' => 'You won the whole damn week in :group. Somebody in there needs to hear about it.',
        ],

        'picks.next.settled' => [
            'pg' => 'The week is official. See where you landed.',
            'pg13' => "The week's official, and the standings don't lie.",
            'r' => 'Results are in and the receipts are on the table. Go collect, or go quiet.',
        ],

        'picks.next.locked' => [
            'pg' => "Entry's in. First kickoff :time.",
            'pg13' => "Entry's in. Nothing left to do but doubt every pick until :time.",
            'r' => "Entry's in. Sit there and marinate in those picks until :time.",
        ],

        'picks.next.join' => [
            'pg' => ':rooms open this Saturday. Grab a seat.',
            'pg13' => ":rooms open and your name's on none of them. Saturday is coming either way.",
            'r' => ":rooms open and you're loitering in the parking lot. Get in there and pick some games.",
        ],

        'lobby.rules.subheading' => [
            'pg' => 'Every mode in plain words — points, the Lock, and the Bear.',
            'pg13' => 'The rules, straight: what pays what, and what the Bear is doing here.',
            'r' => "Read the rules once, argue about them forever. That's the sport.",
        ],

        /*
         * WHAT THE STORE SELLS, at the top of it. The plain sentence
         * above this one carries the two facts (public, one Saturday);
         * this is the mood, and it is where the reader is told the other
         * half of the product lives somewhere else.
         */
        'lobby.intro.zinger' => [
            'pg' => 'No invite needed — and your season-long groups live over on My Picks.',
            'pg13' => 'No invite, no waiting. Season-long groups are a different door — this one is walk-ons.',
            'r' => 'Walk in, take a seat, ruin somebody\'s Saturday. Season-long grudges live on My Picks.',
        ],

        /*
         * THE LOBBY'S SHELVES — one optional line under each plain
         * heading. The HEADING is the navigation ("House rooms", "Quick
         * hits"), so the joke rides underneath it and never in place of
         * it: a shelf whose name is a punchline is a shelf nobody can
         * find. All render-guarded — an unwritten register is a quieter
         * shelf, never a hole.
         */
        /*
         * A SHELF TAB WITH NOTHING ON IT. The tab set is fixed — five
         * tabs that do not appear and vanish with the Saturday's stock —
         * so a shelf this week could not seat is still a tab, and this
         * is what stands where its rooms would be. The way back out ("the
         * All tab") is the INSTRUCTION and survives every register; only
         * the shrug around it changes.
         */
        'lobby.shelf.empty' => [
            'pg' => 'Nothing on this shelf this Saturday. The All tab has every room that is open.',
            'pg13' => 'This shelf came up empty this Saturday. Tap All — that is every room with a seat in it.',
            'r' => 'Bare shelf. This Saturday did not earn one — tap All, where the rooms actually are.',
        ],

        'lobby.shelf.house' => [
            'pg' => 'The three standard games, every Saturday.',
            'pg13' => 'The house games. No gimmicks, no excuses afterward.',
            'r' => 'The house games. Nowhere to hide behind a theme when you go 3-7.',
        ],

        'lobby.shelf.quick_hits' => [
            'pg' => 'Short cards and small tables.',
            'pg13' => 'Short cards, small tables, quick verdicts.',
            'r' => 'Short cards, small tables. Fewer picks to blow, and everyone watching you blow them.',
        ],

        /*
         * The one shelf that charges, and the line that says so — in three
         * registers, around the CONSTANT verb the button wears. The price
         * itself is a fact on the row and stays the same words everywhere;
         * the slang lives here.
         */
        'lobby.shelf.spotlight' => [
            'pg' => 'Themed rooms — one idea per card. A seat here costs one Tallboy.',
            'pg13' => 'Themed rooms: ranked chaos, night games, dogs that bite. Ice one down to get in.',
            'r' => 'Themed rooms for people who think they have a specialty. Costs a Tallboy — crack it open and prove it.',
        ],

        'lobby.shelf.conference' => [
            'pg' => 'One league, all Saturday. Play your own.',
            'pg13' => 'Your league, every game of it. Pretend you watch the road ones.',
            'r' => 'Your whole league on one card. Time to find out if you actually watch it or just yell about it.',
        ],

        /*
         * The lobby teaser on My Picks, under the plain room count. The
         * COUNT is the information; this is the nudge to walk over.
         */
        'lobby.teaser.zinger' => [
            'pg' => 'Open to anyone — grab a seat and play this Saturday.',
            'pg13' => 'No group? No problem. Take a seat with strangers and beat them instead.',
            'r' => 'Seats are open. Go take somebody else\'s Saturday personally.',
        ],

        /*
         * THE SPECIALTY SHELF — one zinger per flavored room, rendered
         * under the card's factual blurb: LobbyFlavor::blurb() sizes and
         * prices the card, these are the mood. The conference family
         * shares one key with a :conference replacement.
         */
        'lobby.flavor.zinger.ranked_action' => [
            'pg' => 'Every ranked team, one card. Bring a pencil.',
            'pg13' => 'All the ranked teams at once. Your poll takes are about to be graded.',
            'r' => "Every ranked team on one card. Somebody's poll darling is getting exposed by 4pm.",
        ],

        'lobby.flavor.zinger.under_lights' => [
            'pg' => 'Night games only — the good stuff.',
            'pg13' => 'Nothing before 7. Chaos keeps late hours.',
            'r' => 'After dark is when the bad beats come out. Daylight is for cowards.',
        ],

        'lobby.flavor.zinger.two_minute' => [
            'pg' => 'Five picks, in and out.',
            'pg13' => "Five picks. Blow this one and it's fully on you.",
            'r' => 'Five picks. Tank a five-game card and the room will remember.',
        ],

        'lobby.flavor.zinger.upset_alley' => [
            'pg' => 'Back a dog that wins outright and collect the bonus.',
            'pg13' => 'Dogs that bite pay extra here.',
            'r' => 'Chalk is for cowards. Dogs that win outright get paid.',
        ],

        'lobby.flavor.zinger.back_porch' => [
            'pg' => "The founders' game at a small table — no hiding.",
            'pg13' => 'Ten seats. Small table, long memories.',
            'r' => 'Ten seats, nowhere to hide, and the Bear smells fear at close range.',
        ],

        'lobby.flavor.zinger.conference' => [
            'pg' => ':conference pride, settled on Saturday.',
            'pg13' => ':conference Saturdays are a family argument with kickoff times.',
            'r' => "A full :conference Saturday: twelve grudges and somebody's coach on the hot seat by midnight.",
        ],

        /*
         * The upset kicker's house rule, said plainly over the slate — an
         * instruction first, so every register keeps the mechanics
         * (cover AND win outright, +:points) intact.
         */
        'picks.kicker.underdog_note' => [
            'pg' => 'Upset kicker: a dog pick that covers AND wins outright pays :points extra.',
            'pg13' => 'Upset kicker: your dog covers and wins the game, you bank +:points on top.',
            'r' => 'Upset kicker: dog covers, dog wins outright — +:points and permanent bragging rights.',
        ],

        /*
         * The invite landing — /join/{CODE}, the URL a group travels by.
         * The preview card's facts stay plain; these lines are the mood
         * around the one decision on the screen.
         */
        'join.pitch' => [
            'pg' => 'Pick against the spread with :group every week — one slate, everyone in.',
            'pg13' => 'One slate a week, everyone on the record. :group is waiting on you.',
            'r' => ':group wants you on the record. Scared money picks nothing.',
        ],

        'join.miss' => [
            'pg' => "That invite doesn't match a group. Ask your friend for a fresh link — or start your own.",
            'pg13' => 'This link opens nothing. Get a fresh one from whoever sent it — or start your own group and send the links yourself.',
            'r' => 'Dead link. Shake down whoever sent it for a real one — or start your own group and do it right.',
        ],

        'join.room.played' => [
            'pg' => "This week's games are underway. Catch the next room when the new slate posts.",
            'pg13' => "This room's week already kicked. Fresh rooms open when the next slate drops.",
            'r' => 'You missed kickoff — this room is playing without you. Next slate, be early.',
        ],

        /*
         * THE APP INVITE — /join?by=handle, a link with no code behind
         * it. Nothing to preview, so these lines ARE the screen: a group
         * code sells one group, and this sells the thing itself to
         * somebody who has never heard of it. The card's two facts stay
         * plain; the mood is here.
         */
        'join.app.heading' => [
            'pg' => "You're invited to play Pick'em",
            'pg13' => "You're invited. Bring picks.",
            'r' => "You're invited. Bring picks, not excuses.",
        ],

        'join.app.body' => [
            'pg' => 'Every Saturday, one slate of college football games picked against the spread. Take a seat in a public room, or run a private group all season.',
            'pg13' => 'One slate of college football every Saturday, against the spread, everyone on the record. Take a seat in a public room, or start a private group and keep the receipts all season.',
            'r' => 'One slate of college football every Saturday, against the spread, every pick on the record. Sit down with strangers in a public room, or start a private group where every bad pick has a name on it.',
        ],

        // Beside the share buttons in the Lobby — the sharer is reading
        // this one, so it says what the link does, not what the app is.
        'join.app.hint' => [
            'pg' => 'Share this link to invite a friend to play.',
            'pg13' => 'No code, no group — just your link. Send it to whoever needs their picks tested.',
            'r' => 'No code, no group — just your link. Send it to whoever has been talking about their picks all week.',
        ],

        // Rides the share sheet BESIDE the URL, and carries the whole
        // reason the message is credible: the sharer's own name, from the
        // sharer's own number. Rendered in the SHARER's register — they
        // are composing it, not receiving it.
        'join.app.share_text' => [
            'pg' => ":inviter is inviting you to play college football Pick'em — one slate every Saturday.",
            'pg13' => ':inviter wants your picks on the record. One slate of college football every Saturday.',
            'r' => ':inviter is daring you to pick better. One slate every Saturday, and every pick on the record.',
        ],

        /*
         * THE BEAR SPEAKS — one taunt per weekly theme, rendered under his
         * factual theme line (BearPicks::themeLine says WHO he rides; these
         * say it in his voice). He roasts picks and teams, never people —
         * the house's creature keeps the house's rules.
         */
        'picks.bear.tagline.favorites' => [
            'pg' => "I'll take the good teams. You take your chances.",
            'pg13' => 'Chalk never apologizes. Neither do I.',
            'r' => 'Riding every favorite and sleeping like a cub. Fade me, cowards.',
        ],

        'picks.bear.tagline.dogs' => [
            'pg' => 'Every underdog has his day. This week they all do.',
            'pg13' => 'All dogs, all week. Bite me.',
            'r' => 'All dogs this week. When they hit, I want to hear every excuse.',
        ],

        'picks.bear.tagline.home' => [
            'pg' => 'Home cooking all week. The crowd counts for something.',
            'pg13' => "Every home team. 100,000 screaming reasons I'm right.",
            'r' => 'Home teams only. A road favorite is just a point total waiting to die.',
        ],

        'picks.bear.tagline.road' => [
            'pg' => 'Road teams all week. Silence is my favorite sound.',
            'pg13' => 'All road teams. Nothing sweeter than a quiet stadium.',
            'r' => 'Every road team. I live to hear a home crowd shut all the way up.',
        ],

        'picks.bear.tagline.alternating' => [
            'pg' => 'A little chalk, a little chaos — I like balance.',
            'pg13' => 'Chalk, dog, chalk, dog. Balance is a weapon.',
            'r' => 'Half chalk, half chaos, zero mercy. Good luck reading me.',
        ],

        'group.mode_changed' => [
            'pg' => 'Your commissioner changed the group\'s game to :mode. New slates play by its rules.',
            'pg13' => 'The commissioner switched the group to :mode. New week, new rules.',
            'r' => 'Commissioner\'s decree: :mode from here on. Adapt or donate points.',
        ],

        'notify.mode_changed.subject' => [
            'pg' => ':group plays :mode now',
            'pg13' => ':group plays :mode now',
            'r' => ':group plays :mode now',
        ],

        'notify.mode_changed.body' => [
            'pg' => 'Your commissioner changed :group\'s game to :mode. From the next slate, that\'s what you\'re picking.',
            'pg13' => 'The commissioner moved :group to :mode. New rules from the next slate — check the group before you pick.',
            'r' => 'The commissioner moved :group to :mode. New rules, same trash talk. Check the group before you pick.',
        ],

        /*
         * THE MERGE — private groups folded into one survivor by the house
         * (MergeGroups). Two readers: whoever MOVED, whose group is gone,
         * and whoever STAYED, whose group just filled up. Both are thanked
         * first, because nobody asked either of them.
         *
         * The roast stays on the picks, never on the people and never on
         * the groups that folded. `retired` is the one line that is FACT —
         * what left History and what did not — so it barely moves between
         * registers. The rules themselves come from ContestMode::ruleLines(),
         * never from here, so the game is never described two ways.
         */
        'notify.groups_merged.subject.moved' => [
            'pg' => ':former is now part of :group',
            'pg13' => ':former is now part of :group',
            'r' => ':former is now part of :group',
        ],

        'notify.groups_merged.subject.stayed' => [
            'pg' => ':group just got bigger',
            'pg13' => ':group just got bigger',
            'r' => ':group just got bigger',
        ],

        'notify.groups_merged.moved.body' => [
            'pg' => 'Thank you for playing in :former this season — it meant a lot to have you picking with us. To give everyone more people to pick against, the private groups are now one group, :group, and your seat there is already saved, so there is nothing you need to do.',
            'pg13' => 'Thanks for playing in :former this season — every pick and every argument counted. Small groups make for quiet Saturdays, so the private groups are now one: :group, where your seat is already saved. Bigger field, louder group chat.',
            'r' => 'Thanks for playing in :former this season. The picks were questionable; the loyalty never was. Small groups make for quiet Saturdays, so every private group just got poured into one: :group, where your seat is already waiting. More rivals, more picks to laugh at.',
        ],

        'notify.groups_merged.stayed.body' => [
            'pg' => 'Thank you for playing in :group this season — it meant a lot to have you picking with us. To give everyone more people to pick against, the other :count private groups are joining you there.',
            'pg13' => 'Thanks for keeping :group going this season — every pick and every argument counted. Small groups make for quiet Saturdays, so the other :count private groups are moving in. Same clubhouse, a lot more company.',
            'r' => 'Thanks for keeping :group alive this season. The picks were questionable; the loyalty never was. Small groups make for quiet Saturdays, so the other :count private groups just moved in. Same clubhouse, more people to beat.',
        ],

        'notify.groups_merged.ran' => [
            'pg' => 'And a special thank-you for running :former — building a slate every week is real work, and it did not go unnoticed.',
            'pg13' => 'Extra thanks for running :former — building a slate every week is real work, and you did it.',
            'r' => 'Extra thanks for running :former — building a slate every week is thankless work, so here, have a thank-you.',
        ],

        'notify.groups_merged.retired' => [
            'pg' => ':former has been retired along with its slates and standings, so those weeks no longer appear in your History, and its old invite links no longer work. Your XP and Tallboys are yours to keep.',
            'pg13' => ':former is retired, and its slates and standings go with it — those weeks leave your History, and its old invite links stop working. Your XP and Tallboys stay yours.',
            'r' => ':former is retired, and its slates and standings go with it — those weeks leave your History, and its old invite links stop working. Your XP and Tallboys stay yours.',
        ],

        'notify.groups_merged.pivot' => [
            'pg' => 'Starting with the next slate, :group plays :mode.',
            'pg13' => 'Starting with the next slate, :group plays :mode. New week, new rules.',
            'r' => 'Starting with the next slate, :group plays :mode, and it does not grade on a curve.',
        ],

        'notify.groups_merged.rules' => [
            'pg' => 'Here is how :mode works:',
            'pg13' => 'How :mode works:',
            'r' => 'The rules of :mode, so nobody can plead ignorance later:',
        ],

        'notify.groups_merged.fresh_start' => [
            'pg' => 'The season standings start over with the next slate, so everyone begins even.',
            'pg13' => 'The season table resets with the next slate. Everybody starts 0–0.',
            'r' => 'The season table resets with the next slate. Everybody starts 0–0, and nobody gets to live off an early lead.',
        ],

        'notify.groups_merged.runs_it' => [
            'pg' => 'The next slate is yours to build — :size games. Publish it by :deadline, or the standard slate publishes itself so the group never misses a week.',
            'pg13' => 'Your move, commissioner: the next slate is :size games. Publish it by :deadline, or the standard slate ships without you.',
            'r' => 'Your move, commissioner. :size games, due :deadline — sleep through it and the standard slate ships without you.',
        ],

        'notify.groups_merged.inbox.moved' => [
            'pg' => ':former is now part of :group, which plays :mode from the next slate.',
            'pg13' => ':former moved into :group — :mode from the next slate.',
            'r' => ':former folded into :group — :mode from the next slate, so bring better picks.',
        ],

        'notify.groups_merged.inbox.stayed' => [
            'pg' => 'The other private groups joined :group, which plays :mode from the next slate.',
            'pg13' => 'Every private group moved into :group — :mode from the next slate.',
            'r' => 'Everybody moved into :group, and it plays :mode from the next slate. More people, fewer excuses.',
        ],

        /*
         * THE TWO MEMBER MESSAGES (bowl-pickem.md, slice 7) — the season's
         * thank-you (pickem:season-wrap) and the bowl opening
         * (pickem:bowl-invite). Each is sent once, by a person, from a
         * queued job, so every caller passes `for:`.
         *
         * Subjects are the fact and read the same on every rung. `owed` is
         * ONE PLAIN SENTENCE owning that championship week never got a
         * slate: it does not joke in any register, and it is a key of its
         * own so it can be DELETED — the mail skips a line that resolves
         * empty, and nothing else changes.
         *
         * `notify.member.yours_alone` sits under every button that signs
         * the reader in, and `notify.bowl_invite.share` over every plain
         * link. Whatever else they say, the first always says the button is
         * the reader's alone and the second always says this is the link to
         * share: members forward mail, and a forwarded button is an account.
         *
         * The inbox lines carry no day of the week. A mail is read the week
         * it lands; an inbox row is read whenever, and "opens Sunday" is
         * wrong from Monday on.
         */
        'notify.season_wrap.subject' => [
            'pg' => 'Thanks for the season. Bowls are next.',
            'pg13' => 'Thanks for the season. Bowls are next.',
            'r' => 'Thanks for the season. Bowls are next.',
        ],

        'notify.season_wrap.thanks' => [
            'pg' => 'Thank you for playing this season. Every week you made your picks, and the whole thing was better for having you in it.',
            'pg13' => 'Thanks for playing this year. Every pick, every sweat, every Saturday you were sure you had figured out: it all counted.',
            'r' => 'Thanks for playing this year. The picks were not always good, but you kept making them, and that is the whole job.',
        ],

        'notify.season_wrap.bowl' => [
            'pg' => "Bowl Pick'em opens Sunday. Every bowl is on one slate, and all you do is pick the winner.",
            'pg13' => "Bowl Pick'em opens Sunday: every bowl, one slate, pick the winner. No spreads to sweat.",
            'r' => "Bowl Pick'em opens Sunday: every bowl, one slate, straight up. No spread to blame this time.",
        ],

        'notify.season_wrap.owed' => [
            'pg' => 'Championship week never got a slate, and that was on us.',
            'pg13' => 'Championship week never got a slate, and that was on us.',
            'r' => 'Championship week never got a slate, and that was on us.',
        ],

        'notify.season_wrap.sign_in' => [
            'pg' => 'One change you will like: you do not need a password anymore. A button in a message from us signs you in. Your password still works if you would rather use it.',
            'pg13' => 'One change you will like: no more passwords. A button in a message from us signs you in. Your old password still works, if you two are still speaking.',
            'r' => 'One change you will like: no more passwords. A button in a message from us signs you in. Your old password still works, if you can find it.',
        ],

        'notify.season_wrap.inbox' => [
            'pg' => "Thank you for playing this season. Bowl Pick'em is next: every bowl, one slate, pick the winner.",
            'pg13' => "Thanks for the season. Bowl Pick'em is next: every bowl, one slate, pick the winner.",
            'r' => "Thanks for the season. Bowl Pick'em is next, and it is straight up, so there is no spread to blame.",
        ],

        'notify.member.yours_alone' => [
            'pg' => 'That button signs you in as :name, so please do not forward this email.',
            'pg13' => "That button signs you in as :name, so don't forward this email.",
            'r' => "That button signs you in as :name. Forward this email and you've handed somebody your picks.",
        ],

        /*
         * THE PERSONAL INVITE into one private Bowl Group, sent by
         * pickem:group-invite to people its owner picked by name. It leads
         * with who is asking and which group; the Challenge comes second. It
         * offers no link to share: a private group's owner picks who is in it.
         */
        'notify.bowl_group_invite.subject' => [
            'pg' => ':inviter invited you to :group',
            'pg13' => ':inviter invited you to :group',
            'r' => ':inviter invited you to :group',
        ],

        'notify.bowl_group_invite.body' => [
            'pg' => ':inviter would like you in :group, a private group picking every bowl game. Pick the winner of each one, and see how you stack up against people you know. Each game locks at its own kickoff.',
            'pg13' => ":inviter wants you in :group, a private group picking every bowl game. Pick the winners, no spreads, and find out who actually knows football. Each game locks at its own kickoff, so don't sit on it.",
            'r' => ':inviter wants you in :group, a private group picking every bowl game. Pick the winners, no spreads, and lose to people who will bring it up at dinner. Each game locks at its own kickoff, busy or not.',
        ],

        'notify.bowl_group_invite.challenge' => [
            'pg' => 'Site-wide, and separate from :group. Your same picks enter you. There is no prize in the private group, only here:',
            'pg13' => 'Site-wide, and separate from :group. Your same picks enter you. No prize in the private group, only here:',
            'r' => 'Site-wide, and separate from :group. Your same picks enter you. No prize in the private group, only here:',
        ],

        'notify.bowl_group_invite.prize' => [
            'pg' => 'First place wins a :prize.',
            'pg13' => 'First place wins a :prize.',
            'r' => 'First place wins a :prize. Second place wins nothing.',
        ],

        'notify.bowl_group_invite.inbox' => [
            'pg' => ':inviter invited you to :group, a private group picking every bowl game. Tap to join.',
            'pg13' => ':inviter wants you in :group, a private group picking every bowl game. Tap to join.',
            'r' => ':inviter wants you in :group, a private group picking every bowl game. Tap to join, if you can take losing to them.',
        ],

        'notify.bowl_invite.subject' => [
            'pg' => "Bowl Pick'em is open",
            'pg13' => "Bowl Pick'em is open",
            'r' => "Bowl Pick'em is open",
        ],

        'notify.bowl_invite.body' => [
            'pg' => "Bowl Pick'em is open. Every bowl is on one slate, and all you do is pick the winner. Each game locks at its own kickoff, so the early bowls are the ones to pick first.",
            'pg13' => "Bowl Pick'em is open: every bowl, one slate, pick the winner. No spreads to sweat. Each game locks at its own kickoff, and the early bowls will not wait for you.",
            'r' => "Bowl Pick'em is open: every bowl, one slate, straight up. No spread to hide behind. Each game locks at its own kickoff, and the early bowls do not care that you were busy.",
        ],

        /*
         * The prize, a line of its own under the opening. It stays OUT of
         * the subject: a gift card in a subject line is what a scam looks
         * like, to a reader and to a spam filter.
         */
        'notify.bowl_invite.prize' => [
            'pg' => 'Everybody is in. First place wins a :prize.',
            'pg13' => "Everybody's in. First place wins a :prize.",
            'r' => "Everybody's in. First place wins a :prize. Second place wins nothing.",
        ],

        'notify.bowl_invite.start' => [
            'pg' => 'Your people, the same picks, your own standings. There is no prize, only bragging rights. Start one on the Standings tab.',
            'pg13' => 'Your people, same picks, your own standings. No prize, only bragging rights. Start one on the Standings tab.',
            'r' => 'Your people, same picks, smaller room to be wrong in. No prize, only bragging rights. Start one on the Standings tab.',
        ],

        'notify.bowl_invite.groups' => [
            'pg' => 'Picking with a group? Join yours below. You make one set of picks, and it counts in every group you are in.',
            'pg13' => 'Picking with a group? Join yours below. One set of picks counts in every group you are in.',
            'r' => 'Picking with a group? Join yours below. One set of picks counts in every group you are in, so a bad one follows you everywhere.',
        ],

        'notify.bowl_invite.share' => [
            'pg' => 'Bringing somebody along? This link is safe to forward:',
            'pg13' => 'Bringing somebody along? This link is safe to forward:',
            'r' => 'Recruiting? This link is safe to forward:',
        ],

        'notify.bowl_invite.inbox' => [
            'pg' => "Bowl Pick'em is open. Every bowl is on one slate, and all you do is pick the winner.",
            'pg13' => "Bowl Pick'em is open: every bowl, one slate, pick the winner. No spreads to sweat.",
            'r' => "Bowl Pick'em is open: every bowl, one slate, straight up. No spread to hide behind.",
        ],

        /*
         * THE GAME-DAY REMINDER (pickem:bowl-remind) and THE CONFIRMATION
         * NUDGE (pickem:bowl-nudge), bowl-pickem.md slice 8. Subjects are
         * the fact, the same on every rung.
         *
         * `:day` is the weekday and only the mail and the push title say it;
         * the inbox line says `:date`, because it is read whenever. The
         * nudge's one line is the bowl screen's own band,
         * bowl.confirm.window, so it needs nothing here but a subject.
         */
        'notify.bowl_reminder.subject' => [
            'pg' => 'Your :day picks are due',
            'pg13' => 'Your :day picks are due',
            'r' => 'Your :day picks are due',
        ],

        'notify.bowl_reminder.body' => [
            'pg' => 'You have :games left to pick for :day. Each game locks at its own kickoff, and the first is at :when.',
            'pg13' => 'You have :games left to pick for :day. Each game locks at its own kickoff, the first is at :when, and nobody gets points for meaning to.',
            'r' => "You have :games left to pick for :day. Each game locks at its own kickoff, the first is at :when, and you can't blame a bad beat on a pick you never made.",
        ],

        'notify.bowl_reminder.inbox' => [
            'pg' => ':date: :games left to pick. First kickoff is :when.',
            'pg13' => ':date: :games left to pick. First kickoff is :when, and it will not wait for you.',
            'r' => ':date: :games left to pick. First kickoff is :when, and "I forgot" is worth zero points.',
        ],

        'notify.bowl_nudge.subject' => [
            'pg' => 'Confirm your email to keep your picks',
            'pg13' => 'Confirm your email to keep your picks',
            'r' => 'Confirm your email to keep your picks',
        ],

        /*
         * THE WEEKLY LOOP — picks are due, and here is how you did.
         *
         * Every one of these renders from a QUEUED job, so every caller
         * passes `for:` or the reader silently gets the PG-13 line. Subjects
         * carry the FACT and may read the same in all three registers; the
         * body is where the register lives. The instruction survives every
         * rung: a reminder that does not say what is owed and when it locks
         * is a joke wearing a reminder's clothes.
         */
        'notify.reminder.subject' => [
            'pg' => ':owed picks due in :group',
            'pg13' => ':owed picks due in :group',
            'r' => ':owed picks due in :group',
        ],

        'notify.reminder.multi' => [
            'pg' => ':owed picks due across :count cards',
            'pg13' => ':owed picks due across :count cards',
            'r' => ':owed picks due across :count cards',
        ],

        'notify.reminder.body' => [
            'pg' => 'You have :owed of :total picks left in :group. First kickoff is :when, and picks lock game by game from there.',
            'pg13' => ':owed picks still open in :group. First kick is :when, and every game locks the second it starts — there are no extensions.',
            'r' => ':owed picks sitting open in :group. First kick :when. Anything unpicked grades as a zero, which is a decision you are making on purpose.',
        ],

        'notify.reminder.push' => [
            'pg' => ':owed picks left in :group.',
            'pg13' => ':owed picks still open in :group. The clock is running.',
            'r' => ':owed picks open in :group. Zeros are forever.',
        ],

        /* One line, no greeting: an SMS is read from a lock screen. */
        'notify.reminder.sms' => [
            'pg' => ':owed picks due in :group. First kick :when.',
            'pg13' => ':owed picks open in :group, first kick :when. Unpicked games score nothing.',
            'r' => ':owed picks open in :group, first kick :when. Unpicked is a zero, every time.',
        ],

        'notify.last_call.subject' => [
            'pg' => 'Last call — :owed picks in :group',
            'pg13' => 'Last call — :owed picks in :group',
            'r' => 'Last call — :owed picks in :group',
        ],

        'notify.last_call.body' => [
            'pg' => 'First kickoff is :when and you still have :owed picks open in :group.',
            'pg13' => 'Last call: :owed picks open in :group, first kick :when. After that they are zeros.',
            'r' => 'Last call. :owed picks open in :group, kickoff :when, and nobody is going to make them for you.',
        ],

        'notify.last_call.push' => [
            'pg' => 'Last call — :owed picks in :group.',
            'pg13' => 'Last call: :owed picks open in :group, kick at :when.',
            'r' => 'Last call. :owed unpicked in :group, :when.',
        ],

        /*
         * THE DIRECT INVITE, landing in the inbox. Somebody who plays with
         * the reader is asking them into a private group, so the roast is
         * aimed at the picks waiting for them, never at the sender and
         * never at whoever they are about to sit down against.
         *
         * Two bodies: one crediting a handle, one for a sender who never
         * claimed one. The anonymous line names the GROUP rather than
         * substituting a stand-in for a person — an unclaimed handle is
         * missing data, not a blank to fill.
         */
        'notify.invite.subject' => [
            'pg' => 'You have an invite — :group',
            'pg13' => 'You have an invite — :group',
            'r' => 'You have an invite — :group',
        ],

        'notify.invite.body' => [
            'pg' => ':inviter invited you to join :group.',
            'pg13' => ':inviter wants your picks in :group. Season-long, everyone on the record.',
            'r' => ':inviter wants you in :group, where every pick you make is filed under your name until January.',
        ],

        'notify.invite.body.anon' => [
            'pg' => 'You have been invited to join :group.',
            'pg13' => "You're invited to :group — season-long, everyone on the record.",
            'r' => "You're invited to :group, where every pick gets filed under your name until January.",
        ],

        'notify.results.subject' => [
            'pg' => ':week is official — :group',
            'pg13' => ':week is official — :group',
            'r' => ':week is official — :group',
        ],

        'notify.results.won.body' => [
            'pg' => 'You won :week in :group with :points points — :xp XP and a Tallboy.',
            'pg13' => 'You took :week in :group. :points points, :xp XP, and a Tallboy with your name on it.',
            'r' => ':points points, and :week belongs to you. :xp XP, one Tallboy, and a group chat that has to sit with it.',
        ],

        'notify.results.won.shared' => [
            'pg' => 'You tied with :others for the win, and everyone who tied gets paid in full.',
            'pg13' => 'You and :others tied it. Split week, full payout each.',
            'r' => 'You and :others tied. Both paid, and neither of you gets to gloat cleanly.',
        ],

        'notify.results.lost.body' => [
            'pg' => ':week is official in :group. You finished :place of :field with :points points.',
            'pg13' => ':week is in the books: :place of :field in :group, :points points.',
            'r' => ':week is official. :place of :field in :group on :points points. Somebody had to be.',
        ],

        'notify.results.missed.body' => [
            'pg' => ':group finished :week without you. :winner won it.',
            'pg13' => ':group played :week without you. :winner won, and will be telling people.',
            'r' => ':week happened without you. :winner took it, and you have no receipts to argue with.',
        ],

        'notify.results.exhibition' => [
            'pg' => 'This was a practice week — it does not count toward the season.',
            'pg13' => 'Practice week. It pays, but the season does not remember it.',
            'r' => 'Practice week. Pays the same, counts for nothing, and every brag comes with an asterisk.',
        ],

        /*
         * The nemesis: whoever finished one place away. Not a stored
         * relationship — a weekly pick'em rivalry genuinely IS week to week,
         * and this is the adjacency the settled field already knows. It
         * roasts the RESULT, never the person, which is what keeps it inside
         * the age rating.
         */
        'notify.results.nemesis' => [
            'pg' => ':rival finished one spot ahead of you, by :margin points.',
            'pg13' => ':rival finished one spot ahead — :margin points, and that is the whole gap.',
            'r' => ':rival beat you by :margin points and one place. Remember it next Saturday.',
        ],

        'notify.results.nemesis.won' => [
            'pg' => ':rival finished :margin points behind you.',
            'pg13' => ':rival came up :margin points short. They will mention it.',
            'r' => ':rival missed you by :margin. Enjoy it, briefly.',
        ],

        'notify.results.bear.beat' => [
            'pg' => 'You beat the Bear by :margin, and that is the bonus.',
            'pg13' => 'You beat the Bear by :margin. He does not take it well.',
            'r' => 'Beat the Bear by :margin. He is going to remember your name.',
        ],

        'notify.results.bear.lost' => [
            'pg' => 'The Bear finished :margin points ahead of you this week.',
            'pg13' => 'The Bear got you by :margin. He is insufferable about it.',
            'r' => 'The Bear beat you by :margin without watching a single snap.',
        ],

        'notify.inbox.empty' => [
            'pg' => 'Nothing here yet. Kickoff alerts and your weekly results land here.',
            'pg13' => 'Empty for now. Kickoff alerts, pick reminders and Saturday\'s damage all land here.',
            'r' => 'Nothing yet. Give it one Saturday and this fills with things you would rather not reread.',
        ],

        /*
         * The pick surface — the control the whole product exists for.
         * The lock label itself stays plain ("Locked") because it is a
         * state a reader scans for; everything around it speaks.
         */
        'picks.claim.heading' => [
            'pg' => 'Claim your handle',
            'pg13' => 'Claim your handle',
            'r' => 'Claim your handle',
        ],

        'picks.claim.body' => [
            'pg' => 'Picks need a name on them. Pick a handle so your group knows whose calls are whose.',
            'pg13' => 'Picks need a name on them. Claim your handle — it\'s what the group sees when you\'re right, and when you\'re not.',
            'r' => 'Picks need a name on them. Claim your handle — it\'s what the group screenshots when your calls age badly.',
        ],

        'picks.claim.done' => [
            'pg' => '@:handle it is. Make your picks.',
            'pg13' => '@:handle it is. Now get your picks in.',
            'r' => '@:handle. No hiding now.',
        ],

        'picks.tiebreaker.hint' => [
            'pg' => 'Answer the week\'s tiebreaker question — the closest call wins the ties.',
            'pg13' => 'Call the week\'s tiebreaker number. Closest settles the arguments.',
            'r' => 'Call the number. Closest settles every argument this slate starts.',
        ],

        'picks.tiebreaker.saved' => [
            'pg' => 'Tiebreaker saved: :total points.',
            'pg13' => ':total points, on the record.',
            'r' => ':total points. Bold. It\'s on the record.',
        ],

        // The refusal when an answer is outside what the question could
        // produce. The bounds stay in the line — the instruction survives
        // every register.
        'picks.tiebreaker.invalid' => [
            'pg' => 'Keep it between 0 and :max.',
            'pg13' => 'Between 0 and :max — a number a football game could actually produce.',
            'r' => 'Between 0 and :max. This is football, not pinball.',
        ],

        /*
         * The race a countdown cannot hide: a reader sitting on the slate
         * at kickoff taps a card the very second it locks. Silence there
         * reads as a dead button; this is the honest answer. Roasts the
         * pick that never happened, never the person.
         */
        'picks.locked.notice' => [
            'pg' => 'That game just kicked off — picks lock at kickoff.',
            'pg13' => 'That game kicked. Whatever you were about to pick stays unpicked.',
            'r' => 'Kicked. The line closed while that pick was still a thought.',
        ],

        // The sticky chrome's reason line for the handleless — the claim
        // box below is the action; this names why the cards render locked.
        'picks.claim.reason' => [
            'pg' => 'Claim a handle to make your picks.',
            'pg13' => 'Claim a handle to pick — the group needs a name to argue with.',
            'r' => 'No handle, no picks. Claim one below.',
        ],

        /*
         * The Conversation. A LOUD surface everywhere it appears — including
         * on Game and Team, whose FACTS stay pure: the chrome around the
         * thread speaks, the box score above it never does.
         *
         * The composer's placeholder is deliberately NOT here. It is an
         * affordance, and a joke standing between a writer and the box they
         * type in is friction, not voice.
         */
        /*
         * THE TALK DOORS — the link-row into a contest's own thread.
         * Kind-free on purpose: one line serves groups and rooms both.
         */
        'talk.house_rule' => [
            'pg' => 'Roast the pick, the team, the record. Never the person.',
            'pg13' => 'Roast the pick, the team, the record — never the person.',
            'r' => 'Roast the pick, the team, the record. Never the person. That one isn\'t negotiable.',
        ],

        'talk.subheading.game' => [
            'pg' => 'Talk about the game — the call, the clock, the coaching.',
            'pg13' => 'The call, the clock, the coaching. All fair game.',
            'r' => 'Say what you want about this game. The people reading are off limits.',
        ],

        'talk.subheading.team' => [
            'pg' => 'Talk about this team — the season, the schedule, the record.',
            'pg13' => 'The season, the schedule, the record. Say your piece.',
            'r' => 'Season, schedule, record — all of it is fair. Everybody reading is not.',
        ],

        /*
         * Kind-free on purpose: this renders for private groups AND
         * public rooms through the shared conversation component, and
         * ROOM is the vocabulary law's word for a public one-Saturday
         * contest — a private group's thread may not borrow it.
         */
        'talk.subheading.group' => [
            'pg' => 'Your people\'s thread. Talk about the slate.',
            'pg13' => 'Your people\'s thread. Where the bad picks get remembered.',
            'r' => 'Your people\'s thread. Nothing said here gets forgotten by November.',
        ],

        'talk.empty.game' => [
            'pg' => 'Nobody has said anything yet. Go first.',
            'pg13' => 'Dead quiet. Somebody has to go first.',
            'r' => 'Nothing here yet. Be the one who starts it.',
        ],

        'talk.empty.team' => [
            'pg' => 'Nobody is talking about this team yet.',
            'pg13' => 'Nobody is talking about this team. Fix that.',
            'r' => 'Silence. Depending on the season, that might be mercy.',
        ],

        'talk.empty.group' => [
            'pg' => 'Your group hasn\'t said anything yet.',
            'pg13' => 'Your group is quiet. Suspiciously quiet.',
            'r' => 'Nobody\'s talking. Everybody\'s sitting on a bad week.',
        ],

        'talk.claim.body' => [
            'pg' => 'Posts need a name on them. Claim a handle and you can join in.',
            'pg13' => 'Posts need a name on them. Claim your handle — anonymous takes are worth what they cost.',
            'r' => 'Posts need a name on them. Claim your handle and own what you say.',
        ],

        'talk.claim.done' => [
            'pg' => '@:handle it is. Say something.',
            'pg13' => '@:handle it is. Start talking.',
            'r' => '@:handle. Now everyone knows who to blame.',
        ],

        'talk.verify_first' => [
            'pg' => 'Verify your email first — then you can join the conversation.',
            'pg13' => 'Verify your email first. The room likes to know who\'s talking.',
            'r' => 'Verify your email first. Nobody mouths off from behind a curtain here.',
        ],

        'talk.not_member' => [
            'pg' => 'Join the group to talk in it.',
            'pg13' => 'You\'re reading someone else\'s room. Join it to say anything.',
            'r' => 'Reading is free. Talking costs a membership.',
        ],

        'talk.guest' => [
            'pg' => 'Sign in to join the conversation.',
            'pg13' => 'Sign in if you want a say in this.',
            'r' => 'Sign in. Lurking is free; talking isn\'t.',
        ],

        'talk.too_fast' => [
            'pg' => 'Give it a moment — :seconds seconds before your next post.',
            'pg13' => 'Easy. :seconds seconds before you go again.',
            'r' => 'Slow down. :seconds seconds before the next one.',
        ],

        'talk.deleted' => [
            'pg' => 'Post removed.',
            'pg13' => 'Gone. Like it never happened.',
            'r' => 'Deleted. We\'ll all pretend we didn\'t read it.',
        ],

        /*
         * The ladder. Rung NAMES are not here on purpose — a rank is a label
         * the reader scans for and compares with somebody else's, so it says
         * the same word in every register. What speaks is the copy around it.
         */
        'rank.to_next' => [
            'pg' => ':remaining XP to :next.',
            'pg13' => ':remaining XP and you\'re a :next.',
            'r' => ':remaining XP from :next. Nobody\'s handing it to you.',
        ],

        'rank.topped_out' => [
            'pg' => 'Top of the ladder. Nothing left to climb.',
            'pg13' => 'Top of the ladder. There is nothing above this.',
            'r' => 'Top of the ladder. Everyone else is still climbing.',
        ],

        /*
         * FEEDBACK — the sheet a reader opens from Account, the foot of My
         * Picks, the rules page or the desktop menu. The chips, the buttons
         * and the placeholder stay plain; these four lines are the only voice
         * in the modal. `too_fast` takes `:wait`, already pluralized ("1
         * minute", "12 minutes"), because the window is an hour and a count
         * of seconds reads like a countdown to nothing.
         */
        'feedback.subheading' => [
            'pg' => 'Found a bug, have an idea, or feeling lost? Tell us. A real person reads every note.',
            'pg13' => 'Something broken, something missing, or something that made no sense? Say it here. A human reads every one of these.',
            'r' => 'Something broke, something is dumb, or something made no sense? Let it rip. A human reads every note, the mean ones included.',
        ],

        'feedback.sent' => [
            'pg' => 'Got it. Thanks for taking the time.',
            'pg13' => 'Got it. Filed with the humans, who will read it before Saturday.',
            'r' => 'Got it. Filed with the humans, who will read it and possibly wince.',
        ],

        'feedback.too_fast' => [
            'pg' => 'That is a lot of notes for one hour. Try again in :wait.',
            'pg13' => 'Five notes an hour is the limit. Back in :wait.',
            'r' => 'Five an hour, and you have spent them. Back in :wait — put it all in one note this time.',
        ],

        'feedback.failed' => [
            'pg' => "That didn't send. Try again in a minute — it's on our side, not yours.",
            'pg13' => "That didn't send, and it's our fault, not yours. Try again in a minute.",
            'r' => "That didn't send, which is exactly the kind of thing you'd want to send feedback about. Ours, not yours. Try again in a minute.",
        ],

        /*
         * HELP — the Ask tab on the same sheet. Four chrome lines, then one
         * body per topic in App\Support\HelpTopics, keyed `help.{topic}`.
         * A body is the whole answer a reader sees, so the INSTRUCTION in it
         * stays plain and the attitude sits around it; every body ends by
         * pointing at the link under it. The numbers are :tokens filled from
         * the code the screens read (HelpTopics::fills) — never a literal that
         * a rebalance would strand. `capped` takes `:cap`.
         */
        'help.subheading' => [
            'pg' => 'Stuck on something? Ask in a sentence and we will point you to the right place.',
            'pg13' => 'Stuck? Ask it the way you would ask a friend who has read the rules. We point you at the right screen.',
            'r' => "Stuck? Ask it plainly. We have read the rules so you don't have to, and we will point you at the right screen.",
        ],

        'help.idle' => [
            'pg' => 'Ask a question about the app, or tap one of these to see how it works.',
            'pg13' => 'Ask about the app in your own words, or tap one of these and see what comes back.',
            'r' => 'Ask about the app in your own words. Or tap one of these and let somebody else do the typing.',
        ],

        'help.none' => [
            'pg' => "We don't have an answer for that one yet. Send it as feedback and a person will read it.",
            'pg13' => "That one isn't in the playbook yet. Send it as feedback and a human will pick it up.",
            'r' => "That one isn't in the playbook yet, which is our problem, not yours. Send it as feedback and a human will pick it up.",
        ],

        'help.capped' => [
            'pg' => 'That is all :cap questions for today. Anything else can go in as feedback.',
            'pg13' => ':cap questions a day is the limit, and you have used them. Anything else goes in as feedback.',
            'r' => ':cap a day, and you have burned through them. Impressive. Anything else goes in as feedback.',
        ],

        'help.picks.make' => [
            'pg' => "Open a game card and tap the team you think wins. The card fills with that team's color, and that is your pick. Tap the other side to change it. This week's cards are on My Picks.",
            'pg13' => "Tap a team on a game card. That's it — the card fills with their color and the pick is in. Second thoughts? Tap the other side. Your week's cards are on My Picks.",
            'r' => 'Tap a team on the card. The card fills with their color and the pick is in — no confirm button, no ceremony. Second thoughts? Tap the other side and nobody has to know. Your week is on My Picks.',
        ],

        'help.picks.lock' => [
            'pg' => 'Each pick locks when its own game kicks off, not all at once. Until kickoff you can change it as often as you like by tapping the other team. A game with no pick at kickoff scores zero. Your open cards are on My Picks.',
            'pg13' => "Picks lock game by game, at kickoff. Until then, tap the other team as many times as your nerves need. A card you leave blank at kickoff is a zero, so don't. Your open cards are on My Picks.",
            'r' => 'Every pick locks at its own kickoff, not on some deadline you have to memorize. Until then flip it as often as your nerves demand. Leave a card blank at kickoff and it scores zero, and the group will notice. Your open cards are on My Picks.',
        ],

        'help.picks.privacy' => [
            'pg' => 'Your picks stay private until each game kicks off. After kickoff, everyone in the group can see them. The one exception is the Bear, whose picks are always public. Your week is on My Picks.',
            'pg13' => 'Nobody sees a pick until that game kicks off — not your group, not your rival. After kickoff it is on the slate for all to see. The Bear is the exception; the Bear hides nothing. Your week is on My Picks.',
            'r' => 'Your picks are sealed until kickoff. Nobody in the group can peek, so pick with your gut and not with theirs. Once the game starts it is public record, and so is the ribbing. The Bear is the exception; the Bear hides nothing. Your week is on My Picks.',
        ],

        'help.picks.lock_wager' => [
            'pg' => 'The Lock is a Woodshed rule. Once a week you can lock the featured game: get it right and you earn :bonus extra points, get it wrong and you lose :penalty. It costs nothing to place. The full rules are on How this works.',
            'pg13' => 'The Lock is Woodshed only. Once a week, lock the featured game: right is +:bonus, wrong is -:penalty, and it costs nothing but nerve. The full rules are on How this works.',
            'r' => 'The Lock is Woodshed only. Once a week you lock the featured game: right is +:bonus, wrong is -:penalty, and it costs nothing but your dignity. The full rules are on How this works.',
        ],

        'help.picks.tallboy' => [
            'pg' => 'Crushing a Tallboy puts one on a single game: :swing extra points if you are right, :swing off if you are wrong. It costs one Tallboy and you get one crush per slate. Move it to another game for free before kickoff. How this works has the details.',
            'pg13' => 'Crush a Tallboy on one game and it swings :swing points either way — up if you are right, down if you are not. One Tallboy, one crush per slate, and you can move it to another game for free before kickoff. Details are on How this works.',
            'r' => 'Crush a Tallboy on a game and it swings :swing points either way. Right, and you are a genius. Wrong, and it is :swing off the top and a long Sunday. One Tallboy, one crush per slate, movable for free before kickoff. Details are on How this works.',
        ],

        'help.picks.scoring' => [
            'pg' => 'Every mode scores a little differently: Shotgun gives the same points for every game, Triple Option weights games by tier, and Woodshed adds the Lock. A perfect week is about 100 points in every mode. The exact rules are on How this works.',
            'pg13' => 'Each mode keeps score its own way — Shotgun pays the same per game, Triple Option pays by tier, Woodshed adds the Lock — but a perfect week is about 100 points in all of them. The exact numbers are on How this works.',
            'r' => 'Each mode keeps score its own way: Shotgun pays flat per game, Triple Option pays by tier, Woodshed adds the Lock. A perfect week is about 100 in all of them, which is the number to chase. The exact numbers are on How this works.',
        ],

        'help.picks.tiebreaker' => [
            'pg' => 'Each slate has one tiebreaker question about one game, such as the combined points. Enter your best guess before that game kicks off. If two entries tie on points, the closer guess wins. The question is on your slate in My Picks.',
            'pg13' => "Every slate has one tiebreaker question about one game — combined points, one team's points, or a yardage number. Answer it before that game kicks off; it decides a tie on points. Your slate on My Picks has the question.",
            'r' => "Every slate has one tiebreaker question about one game — combined points, one team's points, or a yardage number. Answer it before that game kicks off. Skip it, tie on points, and you lose to somebody who guessed. Your slate on My Picks has the question.",
        ],

        'help.picks.settle' => [
            'pg' => 'Once the games are final the week is scored right away and marked Preliminary. It becomes official at :official, when the winner is paid :win_xp XP and :prize. Past weeks are in History.',
            'pg13' => 'When the games go final your week is scored on the spot and stamped Preliminary. At :official it becomes official and the winner collects :win_xp XP and :prize. Past weeks live in History.',
            'r' => 'The week is scored the moment the games go final and stamped Preliminary — close enough to celebrate, not close enough to bank. At :official it goes official and the winner gets :win_xp XP and :prize. Past weeks live in History.',
        ],

        'help.groups.create' => [
            'pg' => 'Start a group from the Picks tab: pick a mode, name it, and you get an invite code and a link to share. You need a verified email first. Tap through to start one.',
            'pg13' => 'Start a group from Picks: choose a mode, name it, and you walk out with an invite code and a link. Verified email required — that is the one bit of paperwork. Tap through to start one.',
            'r' => 'Start a group from Picks: choose a mode, name it, and you walk out with an invite code and a link, which makes you the commissioner and the person everyone blames. Verified email required. Tap through to start one.',
        ],

        'help.groups.join' => [
            'pg' => 'Ask the commissioner for the invite link or the eight-character code, then open Join and enter it. You are in right away. Public rooms in the Lobby need a verified email and an open seat. Tap through to Join.',
            'pg13' => 'Get the invite link or the eight-character code from whoever runs the group, open Join, and you are in. Public rooms in the Lobby are different: verified email and an open seat. Tap through to Join.',
            'r' => 'Get the link or the eight-character code from whoever runs the group, open Join, enter it, done. Public rooms in the Lobby want a verified email and an open seat, because the house runs those and the house has rules. Tap through to Join.',
        ],

        'help.groups.invite' => [
            'pg' => 'Open your group and go to the Invite tab. It has the code, the link, and ready-made messages for text, email or a group chat. Your groups are on My Picks.',
            'pg13' => 'Open the group, tap Invite. The code, the link and a message you can paste into any chat are all there. Your groups are on My Picks.',
            'r' => 'Open the group, tap Invite. Code, link, and a message you can paste into any chat so nobody can claim they were not asked. Your groups are on My Picks.',
        ],

        'help.groups.mode' => [
            'pg' => "A group plays one mode all season. The commissioner can change it once, from the group's standings, and only while no slate is in play. Everyone in the group is told when it changes. Your groups are on My Picks.",
            'pg13' => "One mode per group per season, and the commissioner gets one change — from the group's standings, never mid-slate. Everyone gets a notification when it happens. Your groups are on My Picks.",
            'r' => 'One mode per season, one change, commissioner only, never mid-slate, and the whole group gets told — so it is a decision, not a mood. Your groups are on My Picks.',
        ],

        'help.groups.slate' => [
            'pg' => "The commissioner builds the week's slate, with a suggested set of games to start from. It is due by :deadline. If it is not published by then, the standard slate is published automatically so the week goes ahead. Your groups are on My Picks.",
            'pg13' => 'The commissioner builds the slate — the wizard suggests the games, they adjust. Deadline is :deadline; miss it and the standard slate publishes itself, because the week does not wait. Your groups are on My Picks.',
            'r' => 'The commissioner builds the slate, or the wizard does most of it for them. Deadline is :deadline; sleep through it and the standard slate publishes itself, because the week does not wait for anyone. Your groups are on My Picks.',
        ],

        'help.lobby.rooms' => [
            'pg' => 'A room is a public contest run by the house, open to anyone with a seat. Rooms fill up, and a new one opens when they do. Browse them in the Lobby and take a seat.',
            'pg13' => 'Rooms are public contests the house runs — no commissioner, a fixed number of seats, and a new room opens when one fills. The Lobby is where you browse them and grab a seat.',
            'r' => 'Rooms are public contests the house runs: no commissioner, a fixed number of seats, strangers who will absolutely talk about your picks. A new one opens when one fills. Browse them in the Lobby and grab a seat.',
        ],

        'help.lobby.cost' => [
            'pg' => 'Most rooms are free to enter. The Spotlight rooms cost :spotlight to sit down. What every room costs, and which allow a Tallboy wager, is on How this works.',
            'pg13' => "Most rooms are free. The Spotlight rooms charge :spotlight for the seat, and that is the whole price list. Every room's cost and wager rule is on How this works.",
            'r' => "Most rooms are free. The Spotlight charges :spotlight for the seat, which is the whole price list, so nobody is getting rich. Every room's cost and wager rule is on How this works.",
        ],

        'help.wallet.tallboys' => [
            'pg' => 'XP is your score for the season and it only goes up. Tallboys are the currency: they buy seats in Spotlight rooms and wagers on games. Your cooler holds :capacity and is topped off once a week when you open Picks; winning a week pays :win_xp XP and :prize, and every point you score is worth :points_xp XP. How this works has the full list.',
            'pg13' => 'XP is the season score and never goes down. Tallboys are the currency — a seat in a Spotlight room, a wager on a game. The cooler holds :capacity, gets topped off once a week when you open Picks, and a won week pays :win_xp XP and :prize on top of :points_xp XP a point. The full ledger is on How this works.',
            'r' => 'XP is the season score and it never goes down, so relax. Tallboys are the currency: a seat in a Spotlight room, a wager on a game you are too sure about. The cooler holds :capacity, tops off once a week when you open Picks, and a won week pays :win_xp XP and :prize on top of :points_xp XP a point. The full ledger is on How this works.',
        ],

        'help.wallet.ranks' => [
            'pg' => 'The ranks are :rungs. Each one is a total XP milestone, and XP comes from picking, winning and taking part. Your rank and the points to the next one are on My Picks.',
            'pg13' => 'The ladder runs :rungs. Each rung is an XP total; picking, winning and showing up all move you along. Your rung and the distance to the next one are on My Picks.',
            'r' => 'The ladder runs :rungs. Each rung is an XP total, and picking, winning and simply showing up all move you along it, so there is no excuse. Your rung and the distance to the next one are on My Picks.',
        ],

        'help.wallet.verify' => [
            'pg' => 'Verifying your email proves the account is yours and unlocks playing: picks, wagers, groups and the chat all need it. It also pays :xp XP and :reward the moment you do. Tap through to verify, or to check your status.',
            'pg13' => 'A verified email is the ticket: picks, wagers, groups and Talk all need it. It pays :xp XP and :reward on the spot, which is the friendliest paperwork you will do this season. Tap through to sort it.',
            'r' => 'A verified email is the ticket: picks, wagers, groups and Talk all need it, because nobody wants a room full of ghosts. It pays :xp XP and :reward on the spot. Tap through and get it done.',
        ],

        'help.account.rating' => [
            'pg' => 'The content rating sets how much trash talk you see: :mild, :medium or :spicy. It changes the jokes, never the facts or the rules. Change it from your profile on Account.',
            'pg13' => 'Your content rating is the heat dial — :mild, :medium or :spicy. It changes the attitude, not the rules. Turn it up or down from your profile on Account.',
            'r' => 'Your content rating is the heat dial: :mild, :medium or :spicy. It changes the attitude, never the rules, so nobody can blame it for a loss. Turn it up or down from your profile on Account.',
        ],

        'help.account.handle' => [
            'pg' => "Your handle is the name you go by in pick'em and in the chat: lowercase letters, numbers and underscores, 3 to 20 characters. Claim or change it from your profile on Account.",
            'pg13' => 'Your handle is what the group sees on the slate and in Talk. Lowercase letters, numbers and underscores, 3 to 20 characters. Claim or change it from your profile on Account.',
            'r' => 'Your handle is what the group sees on the slate and in Talk, so choose one you can defend. Lowercase letters, numbers and underscores, 3 to 20 characters. Claim or change it from your profile on Account.',
        ],

        'help.account.teams' => [
            'pg' => "Follow up to :max teams, from Account or from a team's page. The order matters: your first team leads Home and Scores. Drag to reorder, or unfollow, on Account.",
            'pg13' => 'Follow up to :max teams, from Account or any team page. First in the list leads Home and Scores, so put the one you actually care about on top. Reorder or unfollow on Account.',
            'r' => 'Follow up to :max teams, from Account or any team page. First in the list leads Home and Scores, so put the one you actually care about on top and stop pretending about the others. Reorder or unfollow on Account.',
        ],

        'help.account.data' => [
            'pg' => 'The app records which screens get opened — by name, never the address — plus how wide your screen is and whether you added the app to your home screen. The detailed log is deleted after :days days; the day-by-day counts are kept, and all of it goes when your account does. Tap through for the whole of it.',
            'pg13' => 'The app counts which screens get opened — the screen\'s name, never the address, so nothing about which group you were in rides along. It also notes your screen width and whether you installed the app. The detailed log dies after :days days, the daily counts stay, and everything goes when your account does. Tap through for the whole of it.',
            'r' => 'The app counts which screens get opened — the name, never the address, so nothing about which room you were in comes with it. It clocks your screen width and whether you installed the app, and that is the lot: no ad networks, nobody buying it. The detailed log dies after :days days, the daily counts stay, and it all goes when your account does. Tap through and read it yourself.',
        ],

        'help.account.tours' => [
            'pg' => 'The guided tour walks through the app screen by screen, and the Picks tour covers the week, the cooler and the rooms. Replay either any time from Account, or start the app tour now.',
            'pg13' => 'Two tours: the app walk from Home and the Picks walk for the week, the cooler and the rooms. Replay either from Account whenever you like, or start the app tour now.',
            'r' => 'Two tours: the app walk from Home and the Picks walk for the week, the cooler and the rooms. Replay either from Account as many times as it takes, no judgment. Or start the app tour now.',
        ],

        'help.league.where' => [
            'pg' => 'Scores are on the Scores tab. Rankings, standings, team and player stats are under League. Tap through to Scores.',
            'pg13' => 'Scores live on the Scores tab; rankings, standings and stats live under League. No jokes over there, just numbers. Tap through to Scores.',
            'r' => 'Scores are on the Scores tab; rankings, standings and stats are under League, where the app keeps a straight face. Tap through to Scores.',
        ],
    ];

    /**
     * The lines a model is shown so a generated recap sounds like the app
     * rather than like a model being funny.
     *
     * Curated by hand and ORDERED, never sampled. A prompt that changes shape
     * between two readers is a prompt nobody can debug, and one reader's email
     * should not swing register week to week because a shuffle came up
     * differently.
     *
     * Every key is a LOUD surface. Nothing from Scores or League is here —
     * those report facts and have no voice to imitate.
     *
     * @var list<string>
     */
    private const EXEMPLARS = [
        'mail.newsletter.intro',
        'mail.newsletter.empty',
        'teams.subheading',
        'home.first_team',
        'home.pickem',
        'picks.screen.pitch',
        'leaderboard.empty',
        'history.empty',
        'talk.empty.team',
        'groups.mine.empty',
    ];

    /**
     * A line at the reader's level, or the closest one below it.
     *
     * @param  array<string, string|int>  $replace
     */
    public static function line(string $key, array $replace = [], ?User $for = null): string
    {
        $rating = ($for ?? auth()->user())?->content_rating ?? ContentRating::Pg13;

        $line = self::variant($key, $rating);

        return $line === '' ? '' : self::fill($line, $replace);
    }

    /**
     * Six to ten lines already written in this register, as few-shot examples.
     *
     * Reads the SAME map the screens read, deliberately: the register is
     * defined in exactly one place, so a line reworded on a screen reworks the
     * model's example with it and the two can never drift into two voices.
     *
     * A line carrying a `:placeholder` is SKIPPED rather than filled. Filling
     * it would need values that do not exist here, and showing it raw teaches
     * the model that emitting `:points` is a thing this app does.
     *
     * @return list<string>
     */
    public static function exemplars(ContentRating $rating, int $limit = 8): array
    {
        $lines = [];

        foreach (self::EXEMPLARS as $key) {
            if (count($lines) >= $limit) {
                break;
            }

            $line = self::variant($key, $rating);

            if ($line === '' || preg_match('/(?<!\\w):[a-z_]{2,}/', $line) === 1) {
                continue;
            }

            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * The raw line for a rating, unfilled — the resolution both readers share.
     *
     * `includes()` runs mildest-first, so the reader's own level is last: walk
     * back from there and take the first line that exists. That is the ladder
     * falling DOWN and never up, which is why a key defining only `pg` is safe
     * to add while one defining only `r` never reaches anybody who did not ask
     * for it.
     */
    private static function variant(string $key, ContentRating $rating): string
    {
        $variants = self::LINES[$key] ?? [];

        if ($variants === []) {
            return '';
        }

        foreach (array_reverse($rating->includes()) as $level) {
            if (isset($variants[$level->value])) {
                return $variants[$level->value];
            }
        }

        return '';
    }

    /**
     * @param  array<string, string|int>  $replace
     */
    private static function fill(string $line, array $replace): string
    {
        foreach ($replace as $key => $value) {
            $line = str_replace(':'.$key, (string) $value, $line);
        }

        return $line;
    }
}
