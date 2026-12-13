<?php

use App\Actions\ChangeGroupMode;
use App\Actions\HandOffCommissioner;
use App\Actions\InviteUserToGroup;
use App\Actions\JoinGroup;
use App\Actions\LeaveGroup;
use App\Actions\RecordActivity;
use App\Actions\RecordUxEvent;
use App\Actions\RemoveGroupMember;
use App\Actions\SetGroupIcon;
use App\Enums\ActivityKind;
use App\Enums\ContestMode;
use App\Enums\UxSignal;
use App\Exceptions\CannotInvite;
use App\Exceptions\ContestFull;
use App\Exceptions\GroupNeedsCommissioner;
use App\Exceptions\ModeChangeBlocked;
use App\Exceptions\NotGroupCommissioner;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickemParticipationGated;
use App\Exceptions\WalletTooLight;
use App\Livewire\Concerns\MakesPicks;
use App\Livewire\Concerns\UploadsImages;
use App\Models\Contest;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateEntry;
use App\Models\Team;
use App\Models\User;
use App\Models\Week;
use App\Services\CfbCalendar;
use App\Services\Contests\SpreadGrader;
use App\Support\Bowl;
use App\Support\Cadence;
use App\Support\ImageUpload;
use App\Support\Invitables;
use App\Support\InviteTemplates;
use App\Support\Placing;
use App\Support\Seats;
use App\Support\SlateFeasibility;
use App\Support\Voice;
use App\Support\WeekTrends;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * THE CLUBHOUSE — one group's home, rebuilt from the app's own DNA: the
 * hero band up top and a two-tab plate. SLATE is pure play — the shared
 * pick surface and nothing else talking over it. STANDINGS is everything
 * social: the viewer's own line, the invite panel, this week's table, the
 * season ledger, and the members. The 2026-08-30 pass merged the old
 * Season and Members tabs in here so the play tab answers only "make
 * your picks"; legacy ?view= values normalize across.
 *
 * Private groups are members-only; lobbies are readable by anyone signed
 * in, who sees the week's slate as a non-interactive preview behind the
 * join button. Every mutation rides an Action that enforces its own
 * authority — the @if around a button here is presentation, not the gate.
 *
 * Relations live in computeds, never on the model property: Livewire
 * re-hydrates `$group` WITHOUT relations on every request, so a template
 * reading `$group->contests` is a lazy-load 500 waiting for its second
 * request.
 */
new class extends Component
{
    use MakesPicks {
        refreshPicks as refreshPickState;
    }
    use UploadsImages;
    use WithFileUploads;

    /** The palette columns ride every card-feeding load — drop one and the cards silently un-brand. */
    private const TEAM_COLUMNS = 'id,slug,location,display_name,short_display_name,abbreviation,logo,logo_dark,color,alt_color,header_style';

    /**
     * ONE strip, four stops. The screen briefly had two — a plate of
     * Slate|Standings with a gutter of Standings|Members|Invite beneath
     * it — which put THREE rows of navigation over the content once the
     * area nav is counted, and repeated the word Standings on two of
     * them. A reader cannot tell which row owns which decision.
     *
     * So the plate is gone rather than the gutter: x-plate is documented
     * as two tabs and throws above three, and four stops is exactly the
     * case x-gutter-tabs exists for ("more tabs than two-or-three").
     *
     * `invite` normalizes away for a room — rooms are joined from the
     * lobby, never by invitation — so a room's strip is one stop shorter.
     *
     * `talk` (2026-09-01) is the thread's stop, members only: the hero's
     * Talk icon and the Standings-foot link-row both went, because a stop
     * that owns the door does not need two worse ones. A non-member's
     * `?view=talk` folds to the slate the way a room's `invite` folds. The
     * pick SURFACE stays chat-free — the thread mounts on its own tab and
     * nowhere near partials/pick-slate. Five stops fit at 390 only with the
     * gutter's `fill` variant (cells sized to their words); a sixth would
     * not fit at all, which is why the mode brief is an accordion.
     */
    private const VIEWS = ['slate', 'standings', 'members', 'invite', 'talk'];

    public Group $group;

    #[Url(except: 'slate')]
    public string $view = 'slate';

    /** The pivot modal's chosen target — a ContestMode backing value. */
    public ?string $pivotTo = null;

    /**
     * THE CARD THE STANDINGS TABLE IS SHOWING, when the reader has paged
     * back to one already played: a slate id, and null for the card in play.
     *
     * Locked, and honored only when it is one of THIS contest's cards
     * ({@see shownCard()}): a public property is whatever the browser sends,
     * and an id from another group would otherwise print that group's table.
     * Not a #[Url]: the card in play is the page everyone shares.
     */
    #[Locked]
    public ?int $card = null;

    /**
     * The commissioner's chosen icon file, held only between the file
     * dialog and the write. Named for the file rather than the column so
     * nothing reads it as the group's current mark.
     */
    public $iconFile = null;

    /**
     * The invite picker's filter — the house's shared search name, and
     * the only search on this screen. Not a #[Url]: an invite list is a
     * thing you scroll for ten seconds, not an address anybody shares.
     */
    public string $q = '';

    /**
     * Has this clubhouse load already counted the reader on the Talk stop?
     *
     * Locked and public for the reason `RecordsSearches::$searchCounted` is:
     * a private flag is not hydrated, so every round trip would arrive with
     * a fresh false and count every toggle. Set in mount() when the load
     * itself landed on Talk, because that page view already carries the
     * `talk` facet and a switch away and back is the same reading.
     */
    #[Locked]
    public bool $talkCounted = false;

    public function mount(Group $group): void
    {
        $this->group = $group;
        $this->view = $this->normalizedView($this->view);

        abort_unless($group->isLobby() || $this->seat() !== null, 403);

        // A bowl-kind group is never a weekly clubhouse: the bowl house and
        // every Bowl Group live on the bowl screen. AFTER the seat check on
        // purpose — the redirect names a Bowl Group's code, and a stranger
        // walking /groups/{id} must get the 403, never the code.
        if ($group->isBowl()) {
            $this->redirect($group->isBowlHouse() ? route('bowl') : route('bowl.group', $group->code), navigate: true);

            return;
        }

        // THE REGULAR SEASON IS ARCHIVED while the bowl pick'em is open (the
        // founder's call, 2026-12-13): no screen offers a weekly group, and
        // its old address lands on the bowl. Nothing is deleted. Closed, this
        // is the clubhouse again. After the seat check, like the one above.
        if (! $group->isLobby() && Bowl::isOpen()) {
            $this->redirect(Bowl::PATH, navigate: true);

            return;
        }

        // Each kind lives at its own address: a shared link always reads
        // /contests/... for a room and /groups/... for a group. Keyed on
        // the WRONG address specifically, so a component mounted outside
        // any route (a test, an embed) just renders.
        if ($group->isRoom() && request()->routeIs('pickem.group')) {
            $this->redirectRoute('pickem.room', $group, navigate: true);
        } elseif (! $group->isRoom() && request()->routeIs('pickem.room')) {
            $this->redirectRoute('pickem.group', $group, navigate: true);
        }

        // THE STATE-AWARE FRONT DOOR: a bare visit opens to the tab with
        // the answers — Standings once the viewer's entry is in and the
        // card is playing, the pick surface any other time. An explicit
        // ?view= is somebody's stated intent and always wins.
        if (request()->query('view') === null && $this->opensToStandings()) {
            $this->view = 'standings';
        }

        // The page-view sensor records this, not the address: a bare URL
        // may be the slate or, past the front door, the standings.
        RecordActivity::showing(request(), $this->view);
        $this->talkCounted = $this->view === 'talk';

        $this->countSlateEntry();
    }

    /**
     * The reader switched to the Talk stop on the screen (CFB-107).
     *
     * A tab switch is a property change, not a GET, so the page-view sensor
     * never sees it — and it is the only way most members reach the thread.
     * Counted once per clubhouse load, never per toggle: the adoption bit is
     * "did they read the talk today", and a reader flipping between Slate
     * and Talk is one reader.
     *
     * Only after normalizedView(): a non-member's `talk` has already folded
     * to the slate by here, so a guest never counts as a reader.
     */
    private function countTalkRead(): void
    {
        if ($this->view !== 'talk' || $this->talkCounted) {
            return;
        }

        $this->talkCounted = true;

        app(RecordActivity::class)->action(ActivityKind::TalkRead, request(), 'talk', $this->group);
    }

    /**
     * The funnel's "a member who could pick, and had not yet, opened this
     * slate" — the denominator that makes the first pick a rate rather than
     * a count.
     *
     * THE ENTRY GUARD IS WHAT MAKES IT A RATE. `first_pick_made` fires once
     * per (user, slate) FOR ALL TIME, on the entry row being new
     * (App\Actions\MakePick). Counting every open against that put a
     * per-day denominator over a per-lifetime numerator: a member who picked
     * on Tuesday and reopened their sheet on Wednesday and Thursday added
     * two more opens that no pick could ever answer, so the reported
     * pick-through FELL as engagement rose — 48% on the week this was
     * caught, a floor rather than a measurement. Skipping the member who
     * already has an entry puts both counters on one population, and the
     * difference between them is genuinely abandonment.
     *
     * RESIDUAL, on purpose: somebody who opens the slate on three days and
     * never picks still counts three times, so the rate remains a floor. The
     * exact figure would need a durable per-user marker, and this pipeline
     * is aggregate-only by rule — the once-a-day dedupe key is the only
     * place a user id appears at all, it is TTL'd in Redis and never
     * persisted. A truer number is not worth persisting who read what.
     *
     * The per-day `handleOnce` stays and keeps doing its original job: this
     * fires on MOUNT, and a `wire:navigate` hop re-mounts.
     *
     * Free: `$this->slate` is a memoized computed the slate view is about to
     * render anyway, the guard skips it entirely on the other tabs, and the
     * entry check is one `exists()` on a table this screen has already
     * scoped.
     */
    private function countSlateEntry(): void
    {
        if ($this->view !== 'slate' || $this->seat() === null) {
            return;
        }

        if ($this->slate?->isPublished() !== true) {
            return;
        }

        $hasEntered = SlateEntry::query()
            ->where('slate_id', $this->slate->id)
            ->where('user_id', auth()->id())
            ->exists();

        if ($hasEntered) {
            return;
        }

        app(RecordUxEvent::class)->handleOnce(
            UxSignal::SlateEntered,
            "{$this->slate->id}:".auth()->id(),
        );
    }

    /** #[Url] hydrates without firing this hook, hence mount() normalizes too. */
    public function updatedView(string $value): void
    {
        $this->view = $this->normalizedView($value);

        $this->countTalkRead();
    }

    /**
     * The group's contest — the season-long game this room plays.
     *
     * One contest per group per season arrives with the next slice's
     * migration; until the dev-era duplicates collapse, FIELD() fronts the
     * main event deterministically rather than whichever row inserted
     * first.
     */
    #[Computed]
    public function contest(): ?Contest
    {
        return $this->group->contests()
            ->orderByRaw("FIELD(mode, 'tiered', 'classic', 'woodshed')")
            ->first();
    }

    /**
     * The pick'em week this group is currently playing, resolved once for
     * every computed that needs it — the slate, and the feasibility of
     * building one.
     */
    #[Computed]
    public function currentWeek(): ?Week
    {
        if ($this->contest === null) {
            return null;
        }

        $weekId = app(CfbCalendar::class)->defaultWeekId($this->contest->season_year);

        return $weekId === null ? null : Week::find($weekId);
    }

    /**
     * THE CARD BEING PLAYED, with everything the pick surface renders.
     *
     * Scoped onCard(), not to the week: an ESPN week can hold two
     * Saturdays, and this used to take whichever row the engine returned
     * first — which for a group carrying a Week 0 draft is the draft,
     * while My Picks read the published card. See Slate::scopeOnCard().
     */
    #[Computed]
    public function slate(): ?Slate
    {
        if ($this->contest === null || $this->currentWeek === null) {
            return null;
        }

        return $this->cardQuery()
            ->onCard($this->currentWeek)
            ->first();
    }

    /**
     * This contest's slates with everything a card renders: the pick surface,
     * the week table and the picks grid. The card in play and a card paged
     * back to load the same way, so the two can never render differently.
     */
    private function cardQuery(): Builder
    {
        $team = self::TEAM_COLUMNS;

        return Slate::query()
            ->where('contest_id', $this->contest->id)
            ->with([
                "games.game.homeTeam:{$team}",
                "games.game.awayTeam:{$team}",
                "tiebreakerGame.game.homeTeam:{$team}",
                "tiebreakerGame.game.awayTeam:{$team}",
                'tiebreakerTeam:id,slug,location,display_name,short_display_name,abbreviation,logo,logo_dark',
                'entries.user:id,first_name,last_name,handle',
                'contest.group:id,name,kind',
            ]);
    }

    /**
     * The cards the week scroller pages through: every published card of
     * this contest, in SATURDAY order. Never by week_id, because one ESPN
     * week can hold two Saturdays and both cards belong on the strip
     * (.ai/rules/views-livewire-support.md). Each carries its date as the
     * pill's second line, so a split week's two cards read apart even when
     * the fan numbering gives them one label.
     *
     * Shaped for `x-week-scroller`, whose `week_id` is the slate id here,
     * the way Rankings passes a release id through the same strip.
     *
     * Empty below two cards: with one there is nothing to page, and a
     * one-Saturday room never grows a second.
     *
     * @return list<array{week_id: int, label: string, range: string}>
     */
    #[Computed]
    public function cards(): array
    {
        if ($this->contest === null) {
            return [];
        }

        $cards = $this->contest->slates()
            ->where('status', '!=', Slate::DRAFT)
            ->with('week')
            ->orderBy('saturday')
            ->get(['id', 'week_id', 'saturday']);

        if ($cards->count() < 2) {
            return [];
        }

        return $cards->map(fn (Slate $slate): array => [
            'week_id' => $slate->id,
            'label' => Cadence::displayWeekLabel($slate->week, $slate->saturday),
            'range' => $slate->saturday->format('M j'),
        ])->all();
    }

    /**
     * Page the standings to another card. Named for the scroller's baked-in
     * `wire:click`; the bracket is the postseason's and means nothing here.
     * A card that is not on the strip is ignored rather than trusted.
     */
    public function selectWeek(int $weekId, string $bracket = ''): void
    {
        if (! in_array($weekId, array_column($this->cards, 'week_id'), true)) {
            return;
        }

        $this->card = $weekId === $this->slate?->id ? null : $weekId;

        unset($this->shownCard, $this->shownStatus, $this->shownStandings, $this->picksGrid);
    }

    /**
     * The card the week table and the picks grid are about: the one paged
     * to, or the card in play. Only those two follow the pager. The band's
     * place, the you-strip and the season table stay on the card in play.
     */
    #[Computed]
    public function shownCard(): ?Slate
    {
        if ($this->card === null || ! in_array($this->card, array_column($this->cards, 'week_id'), true)) {
            // A record has no card in play to open on, so it opens on the
            // last one played rather than on nothing.
            return $this->isRecord ? $this->lastCard : $this->slate;
        }

        return $this->cardQuery()->whereKey($this->card)->first();
    }

    /**
     * The last card this contest PLAYED, by Saturday — what a record's
     * standings open on. Null for a contest that never published one, and
     * null renders no table. Never asked outside a record: with a card in
     * play, that card is the page everyone shares.
     */
    #[Computed]
    public function lastCard(): ?Slate
    {
        if ($this->contest === null) {
            return null;
        }

        return $this->cardQuery()
            ->with('week')
            ->where('status', '!=', Slate::DRAFT)
            ->orderByDesc('saturday')
            ->first();
    }

    /**
     * The week table's heading: "This week" on the card in play, the card's
     * own label and date on one paged back to, so a past table never reads
     * as this week's.
     */
    #[Computed]
    public function shownTitle(): string
    {
        $shown = collect($this->cards)->firstWhere('week_id', $this->shownCard?->id);

        // A record's one played card is on no pager (the strip is empty
        // below two), and it is not this week's either: it wears its own
        // label and date, the way a paged-back card does.
        if ($shown === null && $this->isRecord && $this->shownCard !== null) {
            return Cadence::displayWeekLabel($this->shownCard->week, $this->shownCard->saturday)
                .' · '.$this->shownCard->saturday->format('M j');
        }

        return $shown === null || $this->shownCard?->id === $this->slate?->id
            ? 'This week'
            : $shown['label'].' · '.$shown['range'];
    }

    /** {@see surfaceStatus()}, for the card being shown. */
    #[Computed]
    public function shownStatus(): ?string
    {
        return $this->statusOf($this->shownCard);
    }

    /** {@see weekStandings()}, for the card being shown. */
    #[Computed]
    public function shownStandings(): Collection
    {
        $shown = $this->shownCard;

        return $shown === null || $shown->id === $this->slate?->id
            ? $this->weekStandings
            : $this->standingsFor($shown);
    }

    /**
     * Whether this Saturday can field this group's mode at all, and what
     * it would take — see App\Support\SlateFeasibility. Week 0 holds
     * eight usable games, which fills neither Shotgun's ten nor the
     * Woodshed's fifteen, and a "Build the slate" button over that is a
     * door into a wizard whose publish can only refuse.
     *
     * NULL is "cannot tell" — no contest, no week, no Saturday — and the
     * caller must not read it as "no": an unanswerable question leaves
     * the commissioner's door exactly where it was. Asked only inside the
     * branch that renders it, because it runs the builder's own candidate
     * pass.
     *
     * @return array{ok: bool, viable: int, scheduled: int|null, needed: int, awaitingLines: bool, next: CarbonInterface}|null
     */
    #[Computed]
    public function slateWindow(): ?array
    {
        if ($this->contest === null) {
            return null;
        }

        $week = $this->currentWeek;
        $saturday = $week === null ? null : Cadence::activeSaturday($week);

        if ($week === null || $saturday === null) {
            return null;
        }

        return SlateFeasibility::for($this->contest, $week, $saturday);
    }

    /**
     * Whether the weekly pick'em is dark here for the postseason: a private
     * group with a contest, while SlateFeasibility's postseason gate holds —
     * the same CfbCalendar::postseasonInView() the sweeps read. It replaces
     * the whole "not yet" block for every member, so it is asked apart from
     * slateWindow, which only a commissioner pays for.
     */
    #[Computed]
    public function weeklyDark(): bool
    {
        return $this->contest !== null
            && ! $this->group->isLobby()
            && SlateFeasibility::postseason();
    }

    /**
     * THE CLUBHOUSE AS A RECORD (bowl-pickem.md, slice 9): a private group
     * in the postseason, with no card in play. Its weekly game is over for
     * the year, so the screen stops selling one — no pick surface, no mode
     * brief, no invitation, no cog — and opens on what was played: the
     * final standings, the cards behind them, the roster and the thread.
     * Nothing is deleted, and in an ordinary week this is false and the
     * screen is the one it always was.
     *
     * ONE gate, SlateFeasibility::postseason() — the same one weeklyDark and
     * the sweeps read, never BOWL_OPEN: the record is about the weekly
     * season ending, whether or not the bowl pick'em is switched on.
     *
     * The card is asked BEFORE the calendar on purpose. A card still being
     * played keeps its Slate stop whatever the calendar says, and a
     * published card — every Saturday of the regular season — answers
     * without spending the calendar's queries at all.
     */
    #[Computed]
    public function isRecord(): bool
    {
        return ! $this->group->isLobby()
            && $this->contest !== null
            && $this->slate?->isPublished() !== true
            && SlateFeasibility::postseason();
    }

    /**
     * Where the week's surface stands, for the badge and the standings
     * table: null while nothing is published, then upcoming → live →
     * prelim → final. Matches the partial's own derivation.
     */
    #[Computed]
    public function surfaceStatus(): ?string
    {
        return $this->statusOf($this->slate);
    }

    private function statusOf(?Slate $slate): ?string
    {
        if ($slate === null || ! $slate->isPublished()) {
            return null;
        }

        return match (true) {
            $slate->status === Slate::SETTLED => 'final',
            $slate->status === Slate::PRELIM => 'prelim',
            $slate->games->contains(fn ($slateGame) => $slateGame->game->hasKickedOff()) => 'live',
            default => 'upcoming',
        };
    }

    /**
     * The week's room, ranked: live totals as one aggregate over picks
     * (the walletTotals() philosophy), the stamped final_points once the
     * week settles. On a Woodshed slate the Bear sits in the table too —
     * a label row ranked like anyone, never a winner (no entry to win
     * with), his running total computed from relations already in memory.
     *
     * @return Collection<int, array<string, mixed>>
     */
    #[Computed]
    public function weekStandings(): Collection
    {
        return $this->standingsFor($this->slate);
    }

    /** @return Collection<int, array<string, mixed>> */
    private function standingsFor(?Slate $slate): Collection
    {
        if ($slate === null || ! $slate->isPublished()) {
            return collect();
        }

        $totals = Pick::query()
            ->join('slate_games', 'slate_games.id', '=', 'picks.slate_game_id')
            ->where('slate_games.slate_id', $slate->id)
            ->groupBy('picks.user_id')
            ->selectRaw('picks.user_id, COALESCE(SUM(picks.points), 0) AS pts')
            ->pluck('pts', 'user_id')
            ->map(fn ($pts) => (int) $pts);

        $rows = $slate->entries
            ->map(fn (SlateEntry $entry) => [
                'user' => $entry->user,
                'team' => $this->memberTeams[$entry->user_id] ?? null,
                'label' => null,
                'key' => null,
                'icon' => null,
                'won' => $slate->status === Slate::SETTLED && (bool) $entry->won,
                'points' => $slate->status === Slate::SETTLED
                    ? ($entry->final_points ?? 0)
                    : ($totals[$entry->user_id] ?? 0),
            ]);

        $bearPoints = $this->bearPoints($slate);

        if ($bearPoints !== null) {
            $rows->push([
                'user' => null,
                'label' => 'The Bear',
                'key' => 'bear',
                'icon' => 'paw-print',
                'won' => false,
                'points' => $bearPoints,
            ]);
        }

        return $rows
            ->sortByDesc('points')
            ->values()
            ->map(fn (array $row, int $i) => [
                'rank' => $i + 1,
                'user' => $row['user'],
                'team' => $row['team'] ?? null,
                'label' => $row['label'],
                'key' => $row['key'],
                'icon' => $row['icon'],
                'won' => $row['won'],
                'cells' => [$row['points']],
            ]);
    }

    /**
     * The Bear's running total on a Woodshed slate — raw tier points over
     * his kicked-off games, the same frozen-line arithmetic as anyone's,
     * computed from the loaded slate with ZERO extra queries. Null when
     * this slate fields no Bear.
     */
    private function bearPoints(Slate $slate): ?int
    {
        if ($slate->bear_theme === null || $this->contest === null) {
            return null;
        }

        $engine = $this->contest->mode->engine($this->contest->settings);

        if (! $engine->hasBear()) {
            return null;
        }

        $grader = app(SpreadGrader::class);

        return (int) $slate->games
            ->filter(fn ($slateGame) => $slateGame->bear_team_id !== null && $slateGame->game->hasKickedOff())
            ->sum(fn ($slateGame) => $grader->resultFor($slateGame, $slateGame->game, $slateGame->bear_team_id) === Pick::WIN
                ? $engine->pointsFor($slateGame)
                : 0);
    }

    /**
     * The season ledger — weekly wins, then total points, with this
     * week's live number riding along. Every member appears: a zero week
     * count is an honest aggregate over no rows, not a substituted value.
     *
     * @return Collection<int, array{rank: int, user: User, won: bool, cells: list<int|string>}>
     */
    #[Computed]
    public function seasonStandings(): Collection
    {
        if ($this->contest === null) {
            return collect();
        }

        /*
         * THE SEASON LEDGER, and a practice week is not on it. An
         * exhibition slate grades, pays XP and crowns its own week's
         * winner — what it never does is move the season, which is the
         * whole reason a launch can rehearse in front of real people.
         * Slate::counts() says this in one place; a join cannot call it,
         * so the column is asked here by the same name.
         */
        $aggregates = SlateEntry::query()
            ->join('slates', 'slates.id', '=', 'slate_entries.slate_id')
            ->where('slates.contest_id', $this->contest->id)
            ->where('slates.status', Slate::SETTLED)
            ->where('slates.exhibition', false)
            ->groupBy('slate_entries.user_id')
            ->selectRaw('slate_entries.user_id, COALESCE(SUM(slate_entries.won), 0) AS wins, COALESCE(SUM(slate_entries.final_points), 0) AS pts')
            ->get()
            ->keyBy('user_id');

        // The Bear's label row has no user and no season ledger to join.
        $week = $this->weekStandings
            ->filter(fn (array $row) => $row['user'] !== null)
            ->keyBy(fn (array $row) => $row['user']->id);

        $priorRanks = $this->priorRanks();

        return $this->members
            ->map(fn (GroupMember $seat) => [
                'user' => $seat->user,
                'wins' => (int) ($aggregates[$seat->user_id]->wins ?? 0),
                'points' => (int) ($aggregates[$seat->user_id]->pts ?? 0),
                'week' => isset($week[$seat->user_id]) ? $week[$seat->user_id]['cells'][0] : null,
            ])
            ->sortBy([['wins', 'desc'], ['points', 'desc']])
            ->values()
            ->map(fn (array $row, int $i) => [
                'rank' => $i + 1,
                // The movement since the last settled Saturday — null until
                // two weeks exist to compare, and null renders nothing.
                'delta' => isset($priorRanks[$row['user']->id])
                    ? $priorRanks[$row['user']->id] - ($i + 1)
                    : null,
                'user' => $row['user'],
                'team' => $this->memberTeams[$row['user']->id] ?? null,
                'won' => false,
                // A record has no "this week": the column would be a dash
                // on every row, so it is not sent at all.
                'cells' => $this->isRecord
                    ? [$row['wins'], $row['points']]
                    : [$row['wins'], $row['points'], $row['week'] ?? '—'],
            ]);
    }

    /**
     * THE MOVEMENT BASELINE: everyone's rank on the ledger as it stood
     * BEFORE the latest settled Saturday, so Monday's table can say who
     * climbed. Empty until two countable weeks exist — one week has no
     * "before" worth inventing.
     *
     * @return array<int, int> user id => prior rank
     */
    private function priorRanks(): array
    {
        $settled = $this->contest->slates()
            ->where('status', Slate::SETTLED)
            ->where('exhibition', false)
            ->orderByDesc('saturday')
            ->limit(2)
            ->pluck('id');

        if ($settled->count() < 2) {
            return [];
        }

        $prior = SlateEntry::query()
            ->join('slates', 'slates.id', '=', 'slate_entries.slate_id')
            ->where('slates.contest_id', $this->contest->id)
            ->where('slates.status', Slate::SETTLED)
            ->where('slates.exhibition', false)
            ->where('slates.id', '!=', $settled->first())
            ->groupBy('slate_entries.user_id')
            ->selectRaw('slate_entries.user_id, COALESCE(SUM(slate_entries.won), 0) AS wins, COALESCE(SUM(slate_entries.final_points), 0) AS pts')
            ->get()
            ->keyBy('user_id');

        return $this->members
            ->map(fn (GroupMember $seat) => [
                'user_id' => $seat->user_id,
                'wins' => (int) ($prior[$seat->user_id]->wins ?? 0),
                'points' => (int) ($prior[$seat->user_id]->pts ?? 0),
            ])
            ->sortBy([['wins', 'desc'], ['points', 'desc']])
            ->values()
            ->mapWithKeys(fn (array $row, int $i) => [$row['user_id'] => $i + 1])
            ->all();
    }

    /**
     * Each member's FIRST followed team — the identity chip beside the
     * handle in the standings, the pilot's rivalries made visible. One
     * query across every member; a member with no follows has no chip,
     * and nothing is substituted for it.
     *
     * @return array<int, Team>
     */
    #[Computed]
    public function memberTeams(): array
    {
        return Team::query()
            ->join('team_follows', 'team_follows.team_id', '=', 'teams.id')
            ->where('team_follows.position', 1)
            ->whereIn('team_follows.user_id', $this->members->pluck('user_id'))
            ->get([
                'teams.id', 'teams.slug', 'teams.location', 'teams.display_name',
                'teams.short_display_name', 'teams.logo', 'teams.logo_dark',
                'team_follows.user_id as follower_id',
            ])
            ->keyBy('follower_id')
            ->all();
    }

    /**
     * EVERYBODY'S CALLS, revealed per game — the accountability grid.
     * Rows are the week's ranked entrants (the viewer hoisted first, the
     * Bear riding along on a Woodshed slate); columns are the slate's
     * games; a cell stays a dash until THAT game kicks off, then shows
     * the picked side, then wears its grade. Our locks are per kickoff,
     * so the reveal is per game — nobody's late-window pick leaks while
     * the noon games are already talking.
     *
     * ONE pick-level read for the whole room, asked only when the
     * Standings tab renders and only once the card is playing; null any
     * other time, and null renders nothing.
     *
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>}|null
     */
    #[Computed]
    public function picksGrid(): ?array
    {
        $slate = $this->shownCard;

        if ($slate === null || ! in_array($this->shownStatus, ['live', 'prelim', 'final'], true)) {
            return null;
        }

        $games = $slate->games;

        $picks = Pick::query()
            ->whereIn('slate_game_id', $games->pluck('id'))
            ->get()
            ->groupBy('user_id');

        $columns = $games->map(fn ($slateGame) => [
            'key' => $slateGame->id,
            'away' => $slateGame->game->awayTeam->abbreviation,
            'home' => $slateGame->game->homeTeam->abbreviation,
        ])->values()->all();

        /*
         * The picked SIDE as a model, not a string: the grid prints the
         * school's logo now and keeps the abbreviation underneath it for
         * anyone reading by ear. Both teams already ride the slate's
         * eager load, so this is the same read either way.
         */
        $side = fn ($slateGame, ?int $teamId): ?Team => match ($teamId) {
            $slateGame->game->home_team_id => $slateGame->game->homeTeam,
            $slateGame->game->away_team_id => $slateGame->game->awayTeam,
            default => null,
        };

        $grader = app(SpreadGrader::class);
        $engine = $this->contest?->mode->engine($this->contest->settings);
        $bear = $slate->bear_theme !== null && ($engine?->hasBear() ?? false);

        $rows = $this->shownStandings
            ->map(function (array $standing) use ($games, $picks, $side, $grader, $bear) {
                $isBear = $standing['key'] === 'bear';
                $mine = $standing['user'] === null
                    ? collect()
                    : ($picks->get($standing['user']->id) ?? collect())->keyBy('slate_game_id');

                $cells = $games->map(function ($slateGame) use ($mine, $side, $grader, $isBear, $bear) {
                    // The reveal rule: THIS game's kickoff, nothing else's.
                    if (! $slateGame->game->hasKickedOff()) {
                        return ['state' => 'hidden', 'team' => null, 'abbr' => null, 'tone' => 'neutral'];
                    }

                    if ($isBear) {
                        if (! $bear || $slateGame->bear_team_id === null) {
                            return ['state' => 'none', 'team' => null, 'abbr' => null, 'tone' => 'neutral'];
                        }

                        // Three-way, like the member branch below: the Bear
                        // pushes on an even number too, and it was wearing the
                        // miss for it.
                        $tone = $slateGame->game->completed
                            ? self::pickTone($grader->resultFor($slateGame, $slateGame->game, $slateGame->bear_team_id))
                            : 'neutral';

                        $team = $side($slateGame, $slateGame->bear_team_id);

                        return ['state' => 'pick', 'team' => $team, 'abbr' => $team?->abbreviation, 'tone' => $tone];
                    }

                    $pick = $mine->get($slateGame->id);

                    if ($pick === null) {
                        // An absent pick on a kicked game is an honest zero.
                        return ['state' => 'none', 'team' => null, 'abbr' => null, 'tone' => 'neutral'];
                    }

                    $team = $side($slateGame, $pick->picked_team_id);

                    return [
                        'state' => 'pick',
                        'team' => $team,
                        'abbr' => $team?->abbreviation,
                        'tone' => self::pickTone($pick->result),
                    ];
                })->values()->all();

                return [
                    /*
                     * The THIRD identity on this screen, and it reads the same
                     * seam as the other two. The strip and the standings table
                     * both print names inside a private group; a grid still
                     * saying "@taylor" underneath them is the same one
                     * screen, one person, two identities the strip was fixed
                     * for, moved one panel down.
                     *
                     * Safe at 390px because the name cell is `max-w-32
                     * truncate`: a longer name eats itself rather than
                     * widening the sticky column.
                     *
                     * A row with no user is the house's own creature — the
                     * Woodshed's Bear — and keeps its label.
                     */
                    'name' => $standing['user'] !== null
                        ? ($this->showsRealNames
                            ? ($standing['user']->name ?: ($standing['user']->handle !== null ? '@'.$standing['user']->handle : ''))
                            : ($standing['user']->handle !== null ? '@'.$standing['user']->handle : $standing['user']->name))
                        : ($standing['label'] ?? '—'),
                    'viewer' => $standing['user']?->id === auth()->id(),
                    'icon' => $standing['icon'],
                    'points' => $standing['cells'][0],
                    'cells' => $cells,
                ];
            })
            // The viewer's own line first — the row you scan for is the
            // row you never have to hunt.
            ->sortBy(fn (array $row) => $row['viewer'] ? 0 : 1)
            ->values()
            ->all();

        return $rows === [] ? null : ['columns' => $columns, 'rows' => $rows];
    }

    /**
     * A graded result as a grid tone — THREE-WAY, not two.
     *
     * `Pick::PUSH` is a real value the grader returns when the favorite's
     * margin lands exactly on the number, and both branches above used to
     * fold it into `loss` with a `=== WIN ? … : …`. Since CFB-67 the grid
     * grades by light, so that read as desaturated and faded — the disabled
     * treatment, on a call the reader did not get wrong.
     *
     * Here rather than inline twice: the member's pick and the Bear's are the
     * same question, and two copies of a three-way is where the third arm
     * quietly goes missing again.
     */
    private static function pickTone(?string $result): string
    {
        return match ($result) {
            Pick::WIN => 'win',
            Pick::PUSH => 'push',
            Pick::LOSS => 'loss',
            // Ungraded — a live pick has not lost anything yet.
            default => 'neutral',
        };
    }

    /**
     * The modes this group could pivot TO — every live mode but the one
     * it plays. The Woodshed's arrival grew the old single-answer seam
     * into this choice, so the modal is a radiogroup now.
     *
     * @return Collection<int, ContestMode>
     */
    #[Computed]
    public function pivotChoices(): Collection
    {
        if ($this->contest === null) {
            return collect();
        }

        return collect(ContestMode::offered())
            ->filter(fn (ContestMode $mode) => $mode->available() && $mode !== $this->contest->mode)
            ->values();
    }

    #[Computed]
    public function seasonHasHistory(): bool
    {
        // Countable history, matching the table it gates: a season of
        // nothing but practice weeks has an empty ledger, and the empty
        // state says so rather than printing a table of zeroes.
        return $this->contest !== null
            && $this->contest->slates()
                ->where('status', Slate::SETTLED)
                ->where('exhibition', false)
                ->exists();
    }

    #[Computed]
    public function members()
    {
        return $this->group->memberships()
            ->with('user:id,first_name,last_name,handle')
            ->orderByRaw("role = 'commissioner' desc")
            ->orderBy('created_at')
            ->get();
    }

    /**
     * The link this group travels by — the primary invite, crediting the
     * sharer when they hold a handle. Never rendered for lobbies: rooms
     * are joined from the lobby, not by invitation.
     */
    #[Computed]
    public function joinUrl(): string
    {
        return route('pickem.join', array_filter([
            'code' => $this->group->code,
            'by' => auth()->user()?->handle,
        ]));
    }

    /**
     * The ready-to-send messages for this group's invite.
     *
     * Sized from the CONTEST, never the mode's default — a downsized
     * Shotgun room deals eight games and an invitation promising ten is
     * the group lying about the game it is selling.
     *
     * An empty list when there is no contest yet: nothing to describe is
     * not the same as a generic description, and the panel renders the
     * link and the QR without this block rather than inventing rules.
     *
     * @return list<array{key: string, label: string, hint: string, subject: string|null, body: string}>
     */
    #[Computed]
    public function inviteTemplates(): array
    {
        $contest = $this->contest;

        if ($contest === null) {
            return [];
        }

        return InviteTemplates::for(
            $this->group,
            $contest->mode,
            $this->joinUrl,
            $contest->mode->engine($contest->settings)->slateSize(),
        );
    }

    /**
     * The people this member may ask in directly — handles only.
     *
     * The list is presentation and the Action is the gate; the two agree
     * because both read App\Support\Invitables, which is where the
     * co-membership rule and the handles-only boundary both live. Empty
     * for a room, which is never invitable, and for an outsider previewing
     * one — neither can reach the tab, and this is the belt to that brace.
     *
     * @return list<array{id: int, handle: string, shared: string|null, pending: bool}>
     */
    #[Computed]
    public function invitables(): array
    {
        if ($this->group->isLobby() || ! $this->isMember) {
            return [];
        }

        return Invitables::for(auth()->user(), $this->group, $this->q);
    }

    /**
     * Ask one named person into this group.
     *
     * Every rule is InviteUserToGroup's; this only translates the refusals.
     * Both are a 403 rather than user copy, because neither is reachable
     * from the rendered screen — the picker only lists people who pass —
     * and a refusal that spelled out WHY would tell a sender things about
     * an account they are not entitled to know.
     */
    public function invite(int $userId, InviteUserToGroup $action): void
    {
        $invitee = User::findOrFail($userId);

        try {
            $action->handle(auth()->user(), $this->group, $invitee);
        } catch (NotGroupMember|CannotInvite) {
            abort(403);
        }

        // The handle is guaranteed by the Action, which refuses an account
        // that never claimed one — so this names them the only way this
        // screen is allowed to.
        session()->flash('status', Voice::line('groups.invite.direct.sent', [
            'name' => '@'.$invitee->handle,
        ]));

        unset($this->invitables);
    }

    /**
     * THE READER'S OWN SEAT HERE, resolved once per round trip (CFB-128).
     *
     * Mount's gate, the front door, the funnel guard, isMember,
     * isCommissioner and the you-strip all ask "does the reader sit here",
     * and each used to ask the database: up to six identical lookups on the
     * app's busiest screen. They now share one.
     *
     * NULL IS THE ANSWER FOR AN OUTSIDER — a guest, or a member of some
     * other group previewing a lobby. Never a blank GroupMember or a
     * default role standing in for one: every caller branches on null and
     * skips, which is what keeps a non-member from rendering as a member
     * with no points.
     *
     * NOT A #[Computed], ON PURPOSE. Livewire memoizes a computed with
     * `??=`, so a null result is never memoized at all — the outsider, the
     * one case that matters most, went back to the database at every site.
     * A private memo is request-scoped the same way (Livewire hydrates only
     * public state, so every round trip starts unresolved), and the flag
     * beside it lets null be an answer rather than "not asked yet". Private
     * also keeps it off the wire: a public method is callable from the
     * client.
     *
     * A write that moves the reader's seat (join, hand-off) calls
     * forgetSeat() alongside unsetting what it derives, or the stale memo
     * outlives the write for the rest of that request's render.
     */
    private bool $seatResolved = false;

    private ?GroupMember $resolvedSeat = null;

    private function seat(): ?GroupMember
    {
        if (! $this->seatResolved) {
            $user = auth()->user();

            $this->resolvedSeat = $user === null
                ? null
                : $this->group->memberships()->where('user_id', $user->id)->first();
            $this->seatResolved = true;
        }

        return $this->resolvedSeat;
    }

    private function forgetSeat(): void
    {
        $this->seatResolved = false;
        $this->resolvedSeat = null;
    }

    #[Computed]
    public function isCommissioner(): bool
    {
        return $this->seat()?->isCommissioner() ?? false;
    }

    #[Computed]
    public function isMember(): bool
    {
        return $this->seat() !== null;
    }

    /**
     * The room's week — resolved by id, never off the model property:
     * Livewire re-hydrates `$group` without relations, so `$group->week`
     * in the template is a lazy-load 500 on the second request.
     */
    #[Computed]
    public function roomWeek(): ?Week
    {
        return $this->group->week_id === null ? null : Week::find($this->group->week_id);
    }

    /**
     * EVERY SEAT THE READER HOLDS, for the switcher in the hero — the
     * same read My Picks stands on, so the menu here and the sections
     * there can never list a different set of groups. Lazy past the
     * groups: the week only resolves for the contests heading, the room
     * Saturdays only when a room is held.
     */
    #[Computed]
    public function seats(): Seats
    {
        return Seats::for(auth()->user());
    }

    /**
     * The strip's stops, both kinds: the pick surface, everything social,
     * and — for a member — the thread. A room's Standings simply skips the
     * season ledger it does not have.
     *
     * @return array<string, string>
     */
    /**
     * Whether this clubhouse carries the bowl pick'em card: a private group,
     * while App\Support\Bowl says the bowl pick'em is the Picks tab. The
     * group keeps its season — nothing here reads or writes its data — and
     * gains one door out. A public room is a one-Saturday contest of the
     * weekly cadence and gets nothing.
     */
    #[Computed]
    public function bowlDoor(): bool
    {
        return ! $this->group->isLobby() && Bowl::isOpen();
    }

    #[Computed]
    public function tabs(): array
    {
        // A record keeps Standings, Members and Talk: there is no card to
        // pick and nobody to invite into a season that is over, matching
        // normalizedView(), which folds both addresses to the standings.
        $tabs = $this->isRecord
            ? ['standings' => 'Standings', 'members' => 'Members']
            : [
                'slate' => 'Slate',
                'standings' => 'Standings',
                'members' => 'Members',
            ];

        // Rooms never advertise invites, so the stop does not exist for
        // them — matching normalizedView(), which sends the address back.
        if (! $this->group->isLobby() && ! $this->isRecord) {
            $tabs['invite'] = 'Invite';
        }

        // The thread belongs to the people in it: last stop, members only,
        // matching normalizedView(), which folds an outsider's address.
        if ($this->isMember) {
            $tabs['talk'] = 'Talk';
        }

        return $tabs;
    }

    /**
     * Whether a table here may print real names.
     *
     * A private group is people who know each other — a handle is a
     * worse answer than a name for somebody you invited by text. A
     * PUBLIC room is strangers, and putting their legal names on a
     * screen anybody can walk into is a different thing entirely, so
     * the seam is the kind of room, not a preference.
     */
    #[Computed]
    public function showsRealNames(): bool
    {
        return ! $this->group->isLobby();
    }

    /**
     * The viewer's own row in THIS week's standings, or null.
     *
     * Null until the card is actually being played, which is the one gate
     * that keeps a place off a board where nothing has been scored: ten
     * members on nothing are not tied for first, they are a week that has
     * not started. Shared by the place line and the you-strip so the two
     * cannot read different rows.
     *
     * @return array<string, mixed>|null
     */
    private function weekRow(): ?array
    {
        $user = auth()->user();

        if ($user === null || ! in_array($this->surfaceStatus, ['live', 'prelim', 'final'], true)) {
            return null;
        }

        return $this->weekStandings->first(fn (array $row) => $row['user']?->id === $user->id);
    }

    /**
     * WHERE THE READER STANDS this week — said once, above the fork, so the
     * slate and the standings walk in on the same number.
     *
     * Competition rank via {@see Placing}, so 14 points shared
     * with somebody reads as a shared place rather than as whichever side of
     * the sort the reader happened to land on. The field is the PEOPLE in
     * weekStandings — see the note below on why the Bear is not one.
     *
     * Zero queries: weekStandings is already computed for the table below.
     *
     * @return array{place: int, field: int, tied: bool}|null
     */
    #[Computed]
    public function placing(): ?array
    {
        $row = $this->weekRow();

        if ($row === null) {
            return null;
        }

        /*
         * THE FIELD IS PEOPLE. The Bear is ranked in the table below
         * because a Woodshed reader wants to see whether the house is ahead
         * of them — but a PLACE is where you came among the others who
         * played, which is the reading SlateResults::ranked() already takes
         * for Sunday's recap. A live band and the recap of the same week
         * counting different fields would tell one reader two things.
         */
        $field = $this->weekStandings
            ->filter(fn (array $other) => $other['user'] !== null)
            ->map(fn (array $other) => $other['cells'][0]);

        return Placing::of($row['cells'][0], $field);
    }

    /**
     * The viewer's own line above the tables — rank and points where the
     * room has them, an em dash where it does not: null means no data,
     * and a seat with no entry has no rank worth inventing. Null when the
     * viewer holds no seat at all (an outsider previewing a lobby).
     *
     * THE RUN BELOW IT: the viewer's last few weeks, each one's place and
     * whether it was the top half of the group (WeekTrends, CFB-30). Groups
     * only, like the season columns: a one-Saturday room has no run.
     *
     * @return array{name: string, stats: list<array{label: string, value: string}>, trend: list<array<string, mixed>>}|null
     */
    #[Computed]
    public function youStrip(): ?array
    {
        $user = auth()->user();

        if ($user === null || $this->seat() === null) {
            return null;
        }

        $weekRow = $this->weekRow();

        // A record has no week being played, so the two weekly columns —
        // a dash each, all postseason — are not sent; the season's two and
        // the run under them are the whole line.
        $stats = $this->isRecord ? [] : [
            /*
             * THE SAME PLACE THE LINE ABOVE THE TABS SAYS, short form: the
             * band carries the field size, so this column spends its width
             * on the place alone and the two never contradict each other.
             * It replaced a bare row number ('#3'), which on a shared 14
             * points named a place nobody actually held.
             */
            ['label' => 'Wk place', 'value' => $this->placing === null ? '—' : Placing::short($this->placing)],
            ['label' => 'Wk pts', 'value' => $weekRow === null ? '—' : (string) $weekRow['cells'][0]],
        ];

        if (! $this->group->isRoom()) {
            $seasonRow = $this->seasonHasHistory
                ? $this->seasonStandings->first(fn (array $row) => $row['user']->id === $user->id)
                : null;

            $stats[] = ['label' => 'Wins', 'value' => $seasonRow === null ? '—' : (string) $seasonRow['cells'][0]];
            $stats[] = ['label' => 'Pts', 'value' => $seasonRow === null ? '—' : (string) $seasonRow['cells'][1]];
        }

        $trend = $this->contest === null || $this->group->isRoom()
            ? []
            : (WeekTrends::for($this->contest)[$user->id] ?? []);

        return [
            /*
             * THE SAME ANSWER THE TABLE TWO ROWS BELOW GIVES.
             *
             * `x-standings-table` began printing real names inside a private
             * group (PR #91) and this strip did not come with it, so the
             * clubhouse read "@taylor" in the strip and "Taylor Cox" in the
             * table — one screen, one person, two identities.
             *
             * Both halves now read `showsRealNames`, and the fallbacks are the
             * table's own, character for character: with names, a member who
             * has none falls back to their handle; without, a member who has
             * no handle yet falls back to their name. Neither half of the
             * identity seam blocks the other.
             *
             * A PUBLIC ROOM STAYS ON HANDLES — showsRealNames is false for a
             * lobby, so a room full of strangers never publishes a legal name.
             * The rule lives in that one predicate rather than here, which is
             * what keeps this strip and that table from drifting again.
             */
            'name' => $this->showsRealNames
                ? ($user->name ?: ($user->handle !== null ? '@'.$user->handle : ''))
                : ($user->handle !== null ? '@'.$user->handle : $user->name),
            'stats' => $stats,
            'trend' => $trend,
        ];
    }

    public function join(JoinGroup $action): void
    {
        try {
            $action->handle(auth()->user(), $this->group);
        } catch (PickemParticipationGated) {
            $this->addError('group', Voice::line('groups.verify_first'));

            return;
        } catch (ContestFull) {
            $this->addError('group', Voice::line('contest.room.full'));

            return;
        } catch (WalletTooLight) {
            $this->addError('group', Voice::line('contest.room.too_light'));

            return;
        }

        session()->flash('status', Voice::line('groups.joined', ['group' => $this->group->name]));
        // The strip too: a seat is what puts the Talk stop on it.
        $this->forgetSeat();
        unset($this->members, $this->isMember, $this->isCommissioner, $this->tabs);
    }

    public function leave(LeaveGroup $action)
    {
        try {
            $action->handle(auth()->user(), $this->group);
        } catch (GroupNeedsCommissioner) {
            $this->addError('group', Voice::line('groups.leave.commissioner'));

            return;
        }

        session()->flash('status', Voice::line('groups.left', ['group' => $this->group->name]));

        return $this->redirectRoute('pickem.home', navigate: true);
    }

    /** The modal's radio tap. Validation is presentation; the Action gates. */
    public function choosePivot(string $mode): void
    {
        $choice = ContestMode::tryFrom($mode);

        if ($choice !== null && $this->pivotChoices->contains($choice)) {
            $this->pivotTo = $choice->value;
        }
    }

    public function changeMode(ChangeGroupMode $action): void
    {
        $target = ContestMode::tryFrom($this->pivotTo ?? '');

        if ($target === null) {
            $this->addError('mode', Voice::line('mode.change.pick_one'));

            return;
        }

        try {
            $action->handle(auth()->user(), $this->group, $target);
        } catch (NotGroupCommissioner) {
            abort(403);
        } catch (ModeChangeBlocked $blocked) {
            $this->addError('mode', Voice::line($blocked->reason === ModeChangeBlocked::USED
                ? 'mode.change.blocked.used'
                : 'mode.change.blocked.inflight'));

            return;
        }

        Flux::modal('change-mode')->close();
        session()->flash('status', Voice::line('mode.change.done', ['mode' => $target->label()]));
        $this->pivotTo = null;

        unset(
            $this->contest, $this->pivotChoices, $this->slate, $this->surfaceStatus,
            $this->weekStandings, $this->seasonStandings, $this->seasonHasHistory,
            $this->placing, $this->youStrip, $this->picksGrid,
            $this->cards, $this->shownCard, $this->shownStatus, $this->shownStandings,
            $this->lastCard, $this->isRecord,
        );
    }

    /**
     * Stored the moment a file is chosen rather than behind a save button:
     * an icon is not a field anyone wants to review before committing, and
     * seeing it land on the band IS the confirmation. Same discipline as
     * the account photo, and the same cap — there is no resizing pipeline
     * in this app, so the size limit is the whole defense.
     */
    public function updatedIconFile(SetGroupIcon $action): void
    {
        $this->validate([
            'iconFile' => ImageUpload::rules(),
        ], [
            'iconFile.mimes' => ImageUpload::mimeMessage(),
            'iconFile.max' => ImageUpload::oversizedMessage(),
            'iconFile.dimensions' => 'That image is too small to read at icon size.',
        ]);

        try {
            $action->handle(auth()->user(), $this->group, $this->iconFile);
        } catch (NotGroupCommissioner) {
            abort(403);
        } catch (Throwable $e) {
            // The disk refused (R2 answered NotImplemented for months, and
            // `throw => true` made that a 500 on this update). Report it,
            // say so in the icon's own error line, and leave the group on
            // whatever mark it had — never a half-written path.
            report($e);
            $this->iconFile = null;
            $this->addError('iconFile', Voice::line('groups.icon.failed'));

            return;
        }

        $this->iconFile = null;
    }

    /**
     * Back to initials. The @if around the control is presentation; the
     * Action is the gate, as everywhere else on this screen.
     */
    public function removeIcon(SetGroupIcon $action): void
    {
        try {
            $action->clear(auth()->user(), $this->group);
        } catch (NotGroupCommissioner) {
            abort(403);
        }
    }

    public function remove(int $userId, RemoveGroupMember $action): void
    {
        $member = User::findOrFail($userId);

        try {
            $action->handle(auth()->user(), $this->group, $member);
        } catch (NotGroupCommissioner) {
            abort(403);
        }

        session()->flash('status', Voice::line('groups.member.removed', ['name' => $member->first_name]));
        unset($this->members);
    }

    /**
     * Hand the commissioner's seat to another member.
     *
     * The Action gates every rule; this only translates its refusals. A
     * 403 for the authorization miss (a non-commissioner reaching the
     * method) matches remove(); the argument refusals cannot be provoked
     * from the rendered screen — the button only exists on a seated
     * member's row — so they abort rather than growing user copy for a
     * state a reader cannot reach.
     *
     * The reader's seat and isCommissioner are memoized and now WRONG for
     * both people, so they are dropped alongside members: the row this ran
     * from has to re-render with the badge and the buttons swapped.
     */
    public function handOff(int $userId, HandOffCommissioner $action): void
    {
        $member = User::findOrFail($userId);

        try {
            $action->handle(auth()->user(), $this->group, $member);
        } catch (NotGroupCommissioner) {
            abort(403);
        } catch (InvalidArgumentException) {
            abort(422);
        }

        session()->flash('status', Voice::line('groups.handoff.done', [
            'name' => $member->first_name,
            'group' => $this->group->name,
        ]));

        $this->forgetSeat();
        unset($this->members, $this->isCommissioner);
    }

    /** @return Collection<int, Slate> */
    protected function pickableSlates(): Collection
    {
        return collect([$this->slate])->filter(fn (?Slate $slate) => $slate?->isPublished());
    }

    /** A pick can create the week's entry, so the room state rides along. */
    protected function refreshPicks(): void
    {
        $this->refreshPickState();
        unset($this->slate, $this->surfaceStatus, $this->weekStandings, $this->seasonStandings, $this->placing, $this->youStrip, $this->picksGrid, $this->shownCard, $this->shownStatus, $this->shownStandings);
    }

    private function normalizedView(string $view): string
    {
        // The three-tab era's addresses keep landing. `members` is a real
        // stop again since 2026-09-01, so only `season` still folds.
        if ($view === 'season') {
            return 'standings';
        }

        // A room has no invite stop, so an address asking for one lands
        // on the standings rather than an empty screen — the same law
        // the panel itself keeps, kept here so the strip and the content
        // cannot disagree about which stops exist.
        if ($view === 'invite' && $this->group->isLobby()) {
            return 'standings';
        }

        // The thread is members-only, and the tab is absent for anyone
        // else — so the address folds to the pick surface, the same law.
        if ($view === 'talk' && ! $this->isMember) {
            return 'slate';
        }

        $view = in_array($view, self::VIEWS, true) ? $view : 'slate';

        // A RECORD has neither a pick surface nor an invite stop, so both
        // addresses — and a bare visit, whose default is the slate — land on
        // the standings: the same law again. `?view=standings` is untouched,
        // which is the address the season's thank-you mail links to. The
        // seat is asked first so a stranger meets mount()'s 403 without
        // this paying for the contest and its card.
        if (in_array($view, ['slate', 'invite'], true) && $this->seat() !== null && $this->isRecord) {
            return 'standings';
        }

        return $view;
    }

    /**
     * A bare visit's tab: Standings once the viewer's entry is in and the
     * card is playing (live through final), the pick surface otherwise.
     * Explicit ?view= never reaches this — mount() checks the querystring
     * first — and completing an entry mid-session never yanks the surface
     * away, because the answer is asked once, at the front door.
     */
    private function opensToStandings(): bool
    {
        if (! in_array($this->surfaceStatus, ['live', 'prelim', 'final'], true)) {
            return false;
        }

        return $this->seat() !== null
            && $this->slate !== null
            && $this->entryComplete($this->slate);
    }
}; ?>

<div class="flex flex-col gap-5">
    @php
        $heroMeta = $group->isRoom()
            ? collect([
                $this->contest?->mode->label(),
                $this->roomWeek ? \App\Support\Cadence::displayWeekLabel($this->roomWeek, $this->slate?->saturday) : null,
                $group->member_cap !== null
                    ? $this->members->count().' of '.$group->member_cap.' seats'
                    : $this->members->count().' '.Str::plural('member', $this->members->count()),
            ])->filter()->implode(' · ')
            : null;
    @endphp

    <x-group-hero :group="$group" :contest="$this->contest" :members-count="$this->members->count()" :meta="$heroMeta">
        {{-- THE NAME IS THE SWITCHER. The same control that sits above
             My Picks' fork, worn here as the title: one tap to any other
             seat without going back out through the overview. The sr-only
             h1 keeps the heading for assistive tech — the house shows no
             visible h1 off Scores, and the visible name is a control now. --}}
        <x-slot:title>
            <h1 class="sr-only">{{ $group->name }}</h1>
            <x-group-switcher :seats="$this->seats" :current="$group" variant="hero" class="min-w-0" />
        </x-slot:title>

        {{-- THE MARK IS THE CONTROL, the same gesture the account photo
             teaches: tapping the thing you want to change beats a second
             button on a row that is already tight at 390px. The label
             wraps a hidden input so it stays keyboard-reachable and
             screen-reader-named, which a click handler on a div is not.

             Commissioners of PRIVATE groups only. A public room is
             house-run with no commissioner seat, so this never renders
             there — and the Action would refuse it anyway. --}}
        @if ($this->isCommissioner && ! $group->isLobby())
            <x-slot:icon>
                <label class="group relative shrink-0 cursor-pointer" title="Change the group icon">
                    <x-group-icon :group="$group" class="size-9 text-micro sm:size-11 sm:text-sm" />

                    {{-- Only on hover and focus, so the mark is not
                         permanently wearing a badge. --}}
                    <span
                        class="absolute inset-0 flex items-center justify-center rounded-xl bg-zinc-900/60 text-white opacity-0 transition group-hover:opacity-100 group-focus-within:opacity-100"
                        aria-hidden="true"
                    >
                        <flux:icon name="camera" variant="micro" />
                    </span>

                    <x-image-file-input property="iconFile" label="Upload a group icon" />
                </label>
            </x-slot:icon>
        @endif

        {{-- ONE control on the band: the commissioner's cog. The Talk
             icon left this row on 2026-09-01 for a gutter tab of its own,
             the way the invite button left for the Invite stop — a stop
             that owns the door does not need a worse one beside the name,
             and the title row gets ~44px back at 390. The band renders NO
             wrapper for a member, whose slot is empty. --}}
        <x-slot:actions>
            {{-- No cog on a record: a mode change is a decision about the
                 next slate, and the postseason has none. --}}
            @if ($this->isCommissioner && ! $this->isRecord && $this->pivotChoices->isNotEmpty())
                <flux:modal.trigger name="change-mode">
                    <button
                        type="button"
                        class="rounded-lg bg-zinc-100 p-2 text-zinc-700 transition-colors hover:bg-zinc-200 dark:bg-zinc-800 dark:text-zinc-200 dark:hover:bg-zinc-700"
                        aria-label="Change the group's game"
                    >
                        <flux:icon name="cog-6-tooth" variant="mini" />
                    </button>
                </flux:modal.trigger>
            @endif
        </x-slot:actions>
    </x-group-hero>

    {{-- A fresh seat's one remaining step. A private group seats an
         unverified account (JoinGroup), so this is where the nudge has to
         live: picks, the Lock and the tiebreaker stay behind the gate, and
         the row says so until the address is confirmed. Its own component,
         so its poll re-renders the row alone. --}}
    <livewire:verify-callout :body-key="'verify.picks.body'" :dismissable="false" @email-verified="$refresh" />

    {{-- BELOW the band, never inside it: the validation messages are a
         sentence long and the hero has no width for them at 390px.
         Without this a rejected image looks like nothing happened at
         all. Removal lives here too — only once there is something to
         remove, so the line is absent for every group on the initials
         fallback. --}}
    @if ($this->isCommissioner && ! $group->isLobby())
        <div class="flex items-center gap-3">
            <flux:error name="iconFile" />

            <flux:icon.loading wire:loading wire:target="iconFile" class="size-4 shrink-0 text-zinc-400" />

            @if ($group->icon !== null)
                <button
                    type="button"
                    wire:click="removeIcon"
                    class="ms-auto shrink-0 text-sm font-medium text-zinc-500 hover:underline"
                >
                    Remove icon
                </button>
            @endif
        </div>
    @endif

    {{-- The pivot's announcement, lingering a week so members who missed
         the note still walk in on the news rather than a changed room. --}}
    @if ($this->contest?->mode_changed_at?->gt(now()->subDays(7)))
        <flux:callout icon="megaphone">
            <flux:callout.heading>New mode: {{ $this->contest->mode->label() }}</flux:callout.heading>
            <flux:callout.text>{{ Voice::line('group.mode_changed', ['mode' => $this->contest->mode->label()]) }}</flux:callout.text>
        </flux:callout>
    @endif

    {{-- A room's week has a winner, and the room says so out loud —
         above the fork, so both tabs walk in on the news. --}}
    @if ($group->isRoom() && $this->surfaceStatus === 'final')
        @php
            $winners = $this->weekStandings
                ->filter(fn ($row) => $row['won'])
                ->map(fn ($row) => $row['user']->handle !== null ? '@'.$row['user']->handle : $row['user']->name);
        @endphp

        @if ($winners->isNotEmpty())
            <flux:callout icon="trophy">
                <flux:callout.heading>{{ Voice::line('contest.room.winner', ['name' => $winners->implode(' & ')]) }}</flux:callout.heading>
            </flux:callout>
        @endif
    @endif

    @if (session('status'))
        <x-notice tone="success">{{ session('status') }}</x-notice>
    @endif

    {{-- The pick notice renders INSIDE the pick surface, beside the tap
         that produced it — a refusal parked up here was off-screen from
         the card it was answering, dressed in a green success box. --}}

    @error('group')
        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
    @enderror

    {{-- Only a lobby is readable from outside, so this door is theirs.
         The notice renders here too: a member the commissioner removes
         mid-session loses the pick surface — and with it the surface's
         own notice slot — on the very render that answers their tap. --}}
    @if (! $this->isMember)
        @if ($this->notice)
            <x-notice :tone="$this->noticeTone">{{ $this->notice }}</x-notice>
        @endif

        <div class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:subheading class="min-w-0">{{ Voice::line('groups.lobbies.subheading') }}</flux:subheading>
            <flux:button wire:click="join" wire:loading.attr="disabled" wire:target="join" variant="primary" class="shrink-0">Join this lobby</flux:button>
        </div>
    @endif

    {{-- WHERE YOU STAND, above the fork so the slate AND the standings
         both walk in on it — the card asked for it on both stops, and one
         line above the strip is one line rather than the same fact printed
         in two places. Only those two: Members, Invite and Talk are
         errands, and a place over a chat thread is furniture.

         Absent entirely until the week has been played into. `placing` is
         null before a game kicks and in a field of one, and null here means
         no line — never a substituted "1st".

         Blue, because this is the app's colour for a thing about YOU: the
         you-strip inside Standings wears the same tile, and the two are
         separated by the tab strip rather than stacked. --}}
    @if ($this->placing !== null && in_array($view, ['slate', 'standings'], true))
        <div
            data-week-place
            class="flex items-center justify-between gap-3 rounded-xl border border-blue-200/70 bg-blue-50/60 px-4 py-3 dark:border-blue-900/40 dark:bg-blue-950/30"
        >
            <span class="min-w-0">
                <span class="block text-micro font-medium uppercase tracking-wide text-blue-700/80 dark:text-blue-300/80">You this week</span>
                <span class="tabular block truncate text-lg font-bold leading-tight">{{ Placing::label($this->placing) }}</span>
            </span>

            <x-slate-status :status="$this->surfaceStatus" class="shrink-0 text-micro" />
        </div>
    @endif

    {{-- THE BOWL PICK'EM, while it is open: one door above the strip so
         it is on whichever tab the front door opened, and the season below
         it is untouched. --}}
    @if ($this->bowlDoor)
        <x-link-row :href="Bowl::PATH" title="Bowl Pick'em" data-bowl-door>
            <span class="block pt-0.5 text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.bowl.door') }}</span>
        </x-link-row>
    @endif

    {{-- THE ONE STRIP. Four stops in a group, three in a room. It is a
         gutter rather than a plate because x-plate is documented as two
         tabs and throws above three — and because the screen briefly
         carried BOTH, which stacked three rows of navigation over the
         content and said "Standings" on two of them. --}}
    <x-gutter-tabs
        :items="$this->tabs"
        :selected="$view"
        model="view"
        variant="fill"
        label="Group sections"
        key-prefix="group-tab"
    />

    <div
        wire:loading.class="opacity-60 pointer-events-none"
        wire:target="view"
        class="flex flex-col gap-5 motion-safe:transition-opacity"
    >
    @if ($view === 'slate')
        {{-- WHAT THIS GROUP PLAYS — the mode brief, collapsed. It sat under
             the hero as a blurb and a frame line (a room: the flavor's
             pitch and its zinger), with the full rules card at the foot of
             Standings: the same facts, two places, and 60px between the
             band and the strip that a returning member never reads. One
             accordion now, at the top of the pick surface, ungated on
             membership and OUTSIDE the published fork — a group with no
             slate yet still says what it is, and the frame line must be
             in the DOM whatever the card is doing. The identity row
             carries the pitch clamped to two lines (a room's flavor pitch
             is a sentence; the shelf's one-line truncation is the thing
             LobbyFlavorTest exists to catch), the payload the rule lines,
             the frame or the zinger, and the laws every mode shares. --}}
        @if ($this->contest !== null)
            @php
                $roomFlavor = $group->isRoom() ? $group->flavorEnum() : null;
                // The card THIS contest deals, not the mode's default one:
                // Shotgun's size is frozen per Saturday, so a Week 0 room
                // of eight games must not be pitched as ten.
                $briefGames = $this->contest->mode->engine($this->contest->settings)->slateSize();
                $roomZinger = $roomFlavor === null
                    ? ''
                    : Voice::line($roomFlavor->zingerKey(), ['conference' => $roomFlavor->conferenceName() ?? '']);
            @endphp

            <x-mode-rules
                :mode="$this->contest->mode"
                :games="$briefGames"
                :pitch="$roomFlavor?->blurb($briefGames)"
                clamp
            >
                @if (! $group->isLobby())
                    <p class="text-micro text-zinc-400 dark:text-zinc-500">{{ Voice::line('group.private.frame') }}</p>
                @elseif ($roomZinger !== '')
                    <p class="text-micro italic text-zinc-400 dark:text-zinc-500">&ldquo;{{ $roomZinger }}&rdquo;</p>
                @endif

                @include('partials.pickem-laws')
            </x-mode-rules>
        @endif

        @if ($this->slate?->isPublished())
            {{-- THE SIDECAR, and the guard is the whole design. Before
                 kickoff there is no table to show — everybody is on zero and
                 nobody's picks are revealed — so the column is not opened at
                 all rather than reserved and left blank, which is the bug
                 App\Support\Rail's docblock exists to name. From the first
                 snap it opens and the running week rides beside the cards
                 instead of behind a tab.

                 `surfaceStatus` is tested FIRST on purpose: it is already
                 computed for this tab, and PHP short-circuits, so a slate
                 that has not kicked off never touches `weekStandings` and
                 the tab costs exactly what it costs today. Once it has, the
                 computed is one aggregate over picks already being read.

                 Additive: this is the Standings tab's own "This week" table,
                 the same component with the same rows, so a phone reader
                 reaches every figure in it one tap away. --}}
            @php
                $slateSidecar = in_array($this->surfaceStatus, ['live', 'prelim', 'final'], true)
                    && $this->weekStandings->isNotEmpty();
            @endphp

            {{-- PURE PLAY: the standings live on the Standings tab now, so
                 the first pickable card is the first thing this tab says. --}}
            <div @class([
                'flex flex-col gap-5',
                'lg:grid lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start lg:gap-6' => $slateSidecar,
            ])>
                <div class="flex min-w-0 flex-col gap-5">
                    @include('partials.pick-slate', [
                        'slate' => $this->slate,
                        'interactive' => $this->isMember,
                        'sidecar' => $slateSidecar,
                    ])
                </div>

                @if ($slateSidecar)
                    {{-- `hidden … lg:flex`, the app rail's own string, and NOT
                         the game screen's "foot of the page on a phone" trade.
                         The difference is that this table is not tail content
                         borrowed from the bottom of this tab — it already has
                         a home one tap away on Standings, and adding a second
                         copy underneath the cards would be a phone change on a
                         screen this pass is not allowed to touch. Additive is
                         satisfied by the tab, not by a duplicate. --}}
                    <div class="hidden flex-col gap-4 lg:flex">
                        <x-standings-table
                            :rows="$this->weekStandings"
                            :status="$this->surfaceStatus"
                            :headings="['Pts']"
                            title="This week"
                        />
                    </div>
                @endif
            </div>
        @else
            {{-- Dashed border = "not yet", the house grammar for a promise. --}}
            <div class="flex flex-col gap-2 rounded-xl border border-dashed border-zinc-300 px-4 py-4 dark:border-zinc-700">
                @if ($this->weeklyDark)
                    {{-- THE POSTSEASON: the weekly pick'em is dark, so this
                         is neither a wait nor a thin Saturday — there is no
                         build door and no "next slate" date, for the
                         commissioner or anybody else. The season above and
                         on Standings is untouched. --}}
                    <p class="text-sm font-medium" data-postseason-dark>No weekly slate in the postseason.</p>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.postseason') }}</p>
                @elseif ($this->isCommissioner && $this->contest !== null)
                    @php $window = $this->slateWindow; @endphp

                    {{-- A SATURDAY THAT CANNOT SEAT THE MODE. The lobby
                         dashes a room it cannot spawn; a group already
                         exists, so its clubhouse says the same thing in
                         its own words and takes the door away rather than
                         opening a wizard whose publish can only refuse.
                         Null means the question could not be asked — the
                         door stays exactly where it was. --}}
                    @if ($window !== null && ! $window['ok'] && $window['awaitingLines'])
                        {{-- Enough football, not enough lines: a wait, not
                             a verdict. Says both numbers and never points
                             at next week — the door reopens by itself. --}}
                        <p class="text-sm font-medium">Waiting on betting lines.</p>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $this->contest->mode->label() }} needs {{ $window['needed'] }} games with a line. This Saturday has {{ $window['scheduled'] }} games, and {{ $window['viable'] }} have one so far.
                        </p>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.lines_pending') }}</p>
                    @elseif ($window !== null && ! $window['ok'])
                        <p class="text-sm font-medium">Not enough games this Saturday.</p>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">
                            {{ $this->contest->mode->label() }} needs {{ $window['needed'] }} games and this Saturday's card has {{ $window['viable'] }}.
                            The next slate can go up Saturday, {{ $window['next']->format('M j') }}.
                        </p>
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.thin') }}</p>
                    @else
                        <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.build_prompt') }}</p>
                        <flux:button
                            :href="route('pickem.build', $group)"
                            wire:navigate
                            size="sm"
                            variant="primary"
                            class="self-start"
                        >
                            Build the slate
                        </flux:button>
                    @endif
                @else
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.waiting') }}</p>
                @endif
            </div>
        @endif
    @elseif ($view === 'standings')
        {{-- Polls only while a slate game is live, reading only our own
             database — the Saturday heartbeat, not a feed. --}}
        <div
            @if ($this->surfaceStatus === 'live') wire:poll.30s.visible @endif
            class="flex flex-col gap-5"
        >
            {{-- THE POSTSEASON, said once at the head of a record: the
                 Slate stop that used to say it is gone, and this is the
                 tab a bare visit opens to. Dashed, the house grammar for
                 "not now" — and everything under it is the season as it
                 was played. --}}
            @if ($this->isRecord)
                <div class="flex flex-col gap-2 rounded-xl border border-dashed border-zinc-300 px-4 py-4 dark:border-zinc-700">
                    <p class="text-sm font-medium" data-postseason-dark>No weekly slate in the postseason.</p>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('group.slate.postseason') }}</p>
                </div>
            @endif

            @if ($this->youStrip !== null)
                {{-- `data-you-strip` the way the week band marks its own copy:
                     the strip and the standings table below it both print an
                     identity, so a test that cannot tell them apart passes on
                     the table while the strip says something else. --}}
                <x-you-strip data-you-strip :name="$this->youStrip['name']" :stats="$this->youStrip['stats']" :trend="$this->youStrip['trend']" />
            @endif

            {{-- The pager for the cards already played. It moves this table
                 and the grid under it, and nothing above: the band's place
                 and the strip stay on the card in play. --}}
            <x-week-scroller data-card-pager :weeks="$this->cards" :selected="$this->shownCard?->id" />

            @if (in_array($this->shownStatus, ['live', 'prelim', 'final'], true) && $this->shownStandings->isNotEmpty())
                <x-standings-table
                    :rows="$this->shownStandings"
                    :status="$this->shownStatus"
                    :headings="['Pts']"
                    :title="$this->shownTitle"
                    :names="$this->showsRealNames"
                />
            @endif

            {{-- The accountability grid — everybody's calls, revealed
                 per game, once the card is playing. --}}
            @if ($this->picksGrid !== null)
                <x-picks-grid :grid="$this->picksGrid" />
            @endif

            {{-- The season ledger — groups and evergreen tables; a
                 one-Saturday room has no season to stand on. --}}
            @if (! $group->isRoom())
                @if ($this->seasonHasHistory || $this->surfaceStatus !== null)
                    <x-standings-table
                        :rows="$this->seasonStandings"
                        :headings="$this->isRecord ? ['Wins', 'Pts'] : ['Wins', 'Pts', 'This week']"
                        title="Season"
                        :status="$this->surfaceStatus === 'live' ? 'live' : null"
                        :names="$this->showsRealNames"
                    />
                @else
                    <p class="rounded-xl border border-dashed border-zinc-300 px-4 py-3 text-sm text-zinc-500 dark:border-zinc-700 dark:text-zinc-400">
                        {{ Voice::line('group.season.empty') }}
                    </p>
                @endif
            @endif

        </div>
    @elseif ($view === 'members')
        {{-- THE ROSTER, and the management that goes with it. This was a
             collapsed disclosure at the bottom of the standings stack,
             which put the one control that transfers a league behind a
             chevron nobody opened. --}}
        <div class="flex flex-col gap-5">
                <div class="flex flex-col gap-2">
                    @foreach ($this->members as $seat)
                        <div
                            wire:key="member-{{ $seat->id }}"
                            class="flex items-center justify-between gap-3 rounded-xl border border-zinc-200 px-4 py-2.5 dark:border-zinc-700"
                        >
                            {{-- min-w-0, or the nowrap identity keeps its
                                 whole min-content width and shoves the
                                 buttons off the row at 390. --}}
                            <div class="min-w-0 flex-1">
                                <p class="truncate font-medium">
                                    @if ($this->showsRealNames)
                                        {{ $seat->user->name }}
                                        @if ($seat->user->handle)
                                            <span class="text-sm text-zinc-500 dark:text-zinc-400">&commat;{{ $seat->user->handle }}</span>
                                        @endif
                                    @else
                                        {{-- A public room is strangers: the
                                             handle is the identity, and the
                                             name is nobody's business. --}}
                                        {{ $seat->user->handle ? '@'.$seat->user->handle : $seat->user->name }}
                                    @endif
                                </p>
                            </div>
                            <div class="flex shrink-0 items-center gap-2">
                                @if ($seat->isCommissioner())
                                    <flux:badge size="sm" color="amber">Commissioner</flux:badge>
                                @elseif ($this->isCommissioner)
                                    {{-- The handoff. Confirmed because it is
                                         not undoable BY THE PERSON DOING IT:
                                         once the seat moves, only the new
                                         commissioner can move it back. --}}
                                    <flux:button
                                        wire:click="handOff({{ $seat->user_id }})"
                                        wire:confirm="{{ Voice::line('groups.handoff.confirm', ['name' => $seat->user->first_name, 'group' => $group->name]) }}"
                                        size="sm"
                                        variant="ghost"
                                    >
                                        Make commissioner
                                    </flux:button>
                                    <flux:button
                                        wire:click="remove({{ $seat->user_id }})"
                                        wire:confirm="Remove {{ $seat->user->first_name }} from the group?"
                                        size="sm"
                                        variant="ghost"
                                    >
                                        Remove
                                    </flux:button>
                                @endif
                            </div>
                        </div>
                    @endforeach

                    @if ($this->isMember)
                        <flux:button
                            wire:click="leave"
                            wire:confirm="Leave {{ $group->name }}?"
                            variant="ghost"
                            class="self-start text-red-600 dark:text-red-400"
                        >
                            Leave group
                        </flux:button>
                    @endif
                </div>
        </div>
    @elseif ($view === 'invite')
        {{-- THE INVITE, a stop of its own. It carries a link, a code, a QR
             and three ready-to-send messages, which is more than a
             disclosure on top of the standings could hold without burying
             what people came for. Rooms never reach here —
             normalizedView() sends the address back. --}}
        <div class="flex flex-col gap-5">
            @if ($this->isMember && ! $group->isLobby())
                <x-invite-panel
                    :url="$this->joinUrl"
                    :code="$group->code"
                    :title="$group->name"
                    :share-text="Voice::line('groups.invite.share_text', ['group' => $group->name])"
                    :hint="Voice::line('groups.invite.hint', ['group' => $group->name])"
                    :open="true"
                    :templates="$this->inviteTemplates"
                />

                {{-- THE DIRECT INVITE — the people you already play with,
                     under the link that works on everybody else. The link
                     above cannot reach somebody you only know from inside
                     the product: you have no number for @dave44 and
                     nowhere to paste it to him. This is that door.

                     Handles only, never names, and never an avatar: the
                     rows MIX acquaintances from private groups and public
                     rooms, and a reader cannot tell which is which, so the
                     stricter rule wins the whole column (App\Support\
                     Invitables). The heading, the placeholder and the
                     buttons stay plain — the voice is the hint line. --}}
                <div class="flex flex-col gap-3">
                    <div>
                        <h2 class="text-sm font-semibold text-zinc-900 dark:text-white">
                            Invite someone you play with
                        </h2>
                        <p class="mt-0.5 text-xs text-zinc-500 dark:text-zinc-400">
                            {{ Voice::line('groups.invite.direct.hint') }}
                        </p>
                    </div>

                    <flux:input
                        wire:model.live.debounce.300ms="q"
                        icon="magnifying-glass"
                        placeholder="Search by handle"
                        size="sm"
                        clearable
                    />

                    @if ($this->invitables === [])
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            @if ($q === '')
                                {{ Voice::line('groups.invite.direct.empty') }}
                            @else
                                {{-- A plain miss, not a joke: the reader is
                                     mid-search and needs to know it was the
                                     spelling, not the app. --}}
                                No one you play with answers to "{{ $q }}".
                            @endif
                        </p>
                    @else
                        <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
                            @foreach ($this->invitables as $person)
                                <li
                                    wire:key="invitable-{{ $person['id'] }}"
                                    class="flex items-center justify-between gap-3 py-2"
                                >
                                    <div class="min-w-0">
                                        <p class="truncate text-sm font-medium text-zinc-900 dark:text-white">
                                            {{ '@'.$person['handle'] }}
                                        </p>
                                        @if ($person['shared'] !== null)
                                            <p class="truncate text-xs text-zinc-500 dark:text-zinc-400">
                                                You both play in {{ $person['shared'] }}
                                            </p>
                                        @endif
                                    </div>

                                    @if ($person['pending'])
                                        {{-- The row stays put wearing its
                                             own answer: a control that
                                             vanishes when you press it
                                             reads as a failure. --}}
                                        <flux:badge size="sm" color="zinc" class="shrink-0">Invited</flux:badge>
                                    @else
                                        <flux:button
                                            wire:click="invite({{ $person['id'] }})"
                                            wire:loading.attr="disabled"
                                            wire:target="invite({{ $person['id'] }})"
                                            size="sm"
                                            variant="filled"
                                            class="shrink-0"
                                        >
                                            Invite
                                        </flux:button>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif
        </div>
    @elseif ($view === 'talk')
        {{-- THE THREAD, on its own stop. Not lazy: the tab tap IS the
             intersection, and the exclusive branch mounts fresh per entry.
             Members only — the strip has no stop for anyone else and
             normalizedView() folds their address, so this @if is the
             belt to those braces. The pick surface above never mounts
             one; the conversation renders its own subheading line. --}}
        @if ($this->isMember)
            <livewire:conversation :topic="$group" :key="'talk-group-'.$group->id" />
        @endif
    @endif

    </div>

    {{-- THE PIVOT: one deliberate act per season, consequences said
         plainly, and the announcement is a statement — never a checkbox.
         Three live modes made this a radiogroup: pick the new mode, then
         throw the one lever. --}}
    @if ($this->isCommissioner && ! $this->isRecord && $this->pivotChoices->isNotEmpty() && $this->contest !== null)
        <flux:modal name="change-mode" class="w-full max-w-md">
            <div class="flex flex-col gap-4">
                <div>
                    <flux:heading size="lg">Change the game</flux:heading>
                    <flux:subheading>{{ Voice::line('mode.change.warning') }}</flux:subheading>
                </div>

                <div role="radiogroup" aria-label="New mode" class="flex flex-col gap-2">
                    @foreach ($this->pivotChoices as $choice)
                        <x-mode-card
                            wire:key="pivot-{{ $choice->value }}"
                            wire:click="choosePivot('{{ $choice->value }}')"
                            :mode="$choice"
                            :selected="$pivotTo === $choice->value"
                        />
                    @endforeach
                </div>

                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('mode.change.note') }}</p>

                @error('mode')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                <div class="flex items-center gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">Keep {{ $this->contest->mode->label() }}</flux:button>
                    </flux:modal.close>
                    <flux:button wire:click="changeMode" variant="primary" :disabled="$pivotTo === null">
                        {{ $pivotTo !== null ? 'Switch to '.ContestMode::from($pivotTo)->label() : 'Switch' }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    @endif
</div>
