<?php

use App\Actions\CreateBowlGroup;
use App\Actions\EnterBowlDoor;
use App\Actions\JoinBowl;
use App\Actions\MakeBowlPick;
use App\Enums\SignInDestination;
use App\Exceptions\BowlEntryUnconfirmed;
use App\Exceptions\BowlNotOpen;
use App\Exceptions\NotGroupMember;
use App\Exceptions\PickLocked;
use App\Models\Group;
use App\Models\GroupMember;
use App\Models\Pick;
use App\Models\Slate;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Seats;
use App\Support\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * BOWL PICK'EM — /bowl and /bowl/{CODE}, the one screen (bowl-pickem.md,
 * slices 5 and 6).
 *
 *  - NOT OPEN: while Bowl::isOpen() is false, everybody but a signed-in
 *    admin reads one plain line, and nothing on the screen writes — the
 *    actions refuse on the same answer, so a forged call writes nothing
 *    either. The admin gets the real thing to start groups before opening.
 *  - A GUEST gets the door — first name, last name, email, one button
 *    (EnterBowlDoor) — and the slate beneath it, read-only. A new address
 *    is signed in with `remember` and lands back here seated; a held
 *    address is mailed a sign-in link that lands back on this same URL.
 *  - SIGNED IN: there is no door. They are seated on arrival — the house,
 *    and the Bowl Group when the code is live — and get three tabs.
 *  - A DEAD CODE says so on the page and is never a 404; the reader can
 *    still play. The code is looked up as a Bowl Group and nothing else.
 *
 * THE THREE TABS (x-plate, which throws past three):
 *
 *  PICKS. Games by day in three zones: To pick (the next unpicked game is
 *  first), Picked, and Played, folded away. A tap saves through
 *  MakeBowlPick and nothing else; there is no submit. A card stays in the
 *  zone it was in when the tab opened (`openedAt`), so a pick never moves
 *  the list under the thumb that made it — the next visit files it.
 *
 *  STANDINGS. BowlBoard's rows, Overall or one of the reader's own Bowl
 *  Groups. Who counts is BowlBoard's and Bowl::entryCounts()'s answer; this
 *  screen formats rows and decides nothing.
 *
 *  GROUPS. The reader's Bowl Groups with their share links, and "Start a
 *  group".
 *
 * NOBODY ELSE'S PICK IS EVER HERE. The only picks read are the reader's own
 * (myPicks), before kickoff and after, and no public property holds one —
 * so there is nothing to leak in the page or in the Livewire payload.
 *
 * Seating on a GET is the plan's "signed in already: they are seated". Its
 * worst case is a forged link seating a signed-in reader in a Bowl Group
 * whose code the forger already holds — the same thing sharing the link
 * does.
 */
new class extends Component
{
    /** Everything x-bowl-card reads off a team: the link, the name, the logo, the palette. */
    private const TEAM_COLUMNS = 'id,slug,location,display_name,short_display_name,abbreviation,logo,logo_dark,color,alt_color,header_style';

    public const VIEWS = ['picks', 'standings', 'groups'];

    /** The standings scope that is not a Bowl Group. */
    public const OVERALL = 'overall';

    /**
     * The /bowl/{code} code as it arrived, upper-cased; looked up, never
     * trusted. Named apart from My Picks' editable `code` field, because
     * SearchLockedPropertiesTest sweeps locked names across every view.
     */
    #[Locked]
    public ?string $arrivedCode = null;

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $groupName = '';

    /** The held-address answer is showing. */
    public bool $linkSent = false;

    #[Url(except: 'picks')]
    public string $view = 'picks';

    /** Whose standings: `overall`, or the code of one of the reader's own Bowl Groups. */
    public string $scope = self::OVERALL;

    /**
     * Why the last tap on a card was refused, as a Voice key per slate game
     * id. Kept until that card is tapped again, so the reason is still there
     * when a second card is tapped a moment later. Locked: only pick()
     * writes it.
     *
     * @var array<int, string>
     */
    #[Locked]
    public array $refusals = [];

    /**
     * When the Picks tab was opened. A pick made before it is filed under
     * Picked; one made since stays where it was tapped.
     */
    #[Locked]
    public ?string $openedAt = null;

    public function mount(?string $code = null): void
    {
        $this->arrivedCode = $code === null ? null : Str::upper(trim($code));
        $this->view = $this->normalizedView($this->view);
        $this->openedAt = now()->toDateTimeString();

        if ($this->available && auth()->check()) {
            $this->seat();
        }

        // A group's own link opens that group's standings.
        $this->scope = $this->bowlGroup?->code ?? self::OVERALL;
    }

    /** #[Url] hydrates without firing this hook, hence mount() normalizes too. */
    public function updatedView(string $value): void
    {
        $this->view = $this->normalizedView($value);

        if ($this->view === 'picks') {
            $this->openedAt = now()->toDateTimeString();
        }
    }

    private function normalizedView(string $view): string
    {
        return in_array($view, self::VIEWS, true) ? $view : 'picks';
    }

    /** Everybody once open; a signed-in admin before. */
    #[Computed]
    public function available(): bool
    {
        return Bowl::availableTo(auth()->user());
    }

    #[Computed]
    public function house(): ?Group
    {
        return Bowl::house();
    }

    /**
     * The house's published slate with everything a card renders, or null
     * while there is none to show. Team columns are named because lazy
     * loading is off: a column missing here is a 500 on the card.
     */
    #[Computed]
    public function slate(): ?Slate
    {
        $slate = Bowl::houseSlate($this->house);

        if ($slate === null || ! $slate->isPublished()) {
            return null;
        }

        $team = self::TEAM_COLUMNS;

        return $slate->load([
            'contest',
            "games.game.homeTeam:{$team}",
            "games.game.awayTeam:{$team}",
        ]);
    }

    /** The live Bowl Group behind the code — never the house, never a weekly group. */
    #[Computed]
    public function bowlGroup(): ?Group
    {
        if ($this->arrivedCode === null || preg_match(SignInDestination::CODE_PATTERN, $this->arrivedCode) !== 1) {
            return null;
        }

        return Group::query()->bowlGroups()->where('code', $this->arrivedCode)->first();
    }

    /** A code came, and it is neither a live Bowl Group nor the house's own. */
    #[Computed]
    public function deadCode(): bool
    {
        return $this->arrivedCode !== null
            && $this->bowlGroup === null
            && $this->arrivedCode !== $this->house?->code;
    }

    /** @return Collection<int, Group> the reader's own Bowl Groups, by name */
    #[Computed]
    public function myGroups(): Collection
    {
        $user = auth()->user();

        return $user === null ? collect() : Group::query()
            ->bowlGroups()
            ->whereHas('memberships', fn ($seat) => $seat->where('user_id', $user->id))
            ->orderBy('name')
            ->get();
    }

    /**
     * The reader's REGULAR-SEASON groups, one row each at the foot of the
     * Groups tab (bowl-pickem.md, slice 9). While the bowl pick'em is open
     * the Picks tab is this screen and My Picks redirects here, so these
     * rows are the one tap that still reaches a weekly clubhouse and its
     * final standings.
     *
     * Read through Seats, the same read the group switcher stands on, so
     * the two can never list a different set; a lobby is never on it.
     * Empty for a guest, and empty while the bowl pick'em is closed: an
     * admin rehearsing before the opening sees the tab exactly as it was.
     *
     * @return Collection<int, Group>
     */
    #[Computed]
    public function seasonGroups(): Collection
    {
        $user = auth()->user();

        return $user === null || ! Bowl::isOpen()
            ? collect()
            : Seats::for($user)->privateGroups();
    }

    /** The reader's seat in the bowl house; its created_at starts their confirmation window. */
    #[Computed]
    public function mySeat(): ?GroupMember
    {
        return auth()->check() && $this->house !== null
            ? Bowl::seatOf(auth()->user(), $this->house)
            : null;
    }

    #[Computed]
    public function seated(): bool
    {
        return $this->mySeat !== null;
    }

    /**
     * Does the reader's entry count right now? Bowl::entryCounts()'s answer
     * and nobody else's: it decides whether a card can be tapped and which
     * line the unconfirmed band says. Never re-derived here.
     */
    #[Computed]
    public function counts(): bool
    {
        return auth()->check() && Bowl::entryCounts(auth()->user(), $this->mySeat);
    }

    /**
     * "Sun, Dec 20 at 3:14pm ET": when an unconfirmed entry stops counting,
     * read off the seat. Bowl::deadlineLabel() owns the format, so this band,
     * the nudge on Home and Account and the mail all print the same moment.
     */
    #[Computed]
    public function deadlineLabel(): ?string
    {
        return $this->mySeat === null ? null : Bowl::deadlineLabel($this->mySeat);
    }

    /**
     * The reader's OWN picks on the bowl slate, keyed by slate game. The
     * only picks this screen ever reads: nobody else's is loaded, rendered
     * or carried in the payload, before kickoff or after.
     *
     * @return Collection<int, Pick>
     */
    #[Computed]
    public function myPicks(): Collection
    {
        if (auth()->guest() || $this->slate === null) {
            return collect();
        }

        return Pick::query()
            ->where('user_id', auth()->id())
            ->whereIn('slate_game_id', $this->slate->games->pluck('id'))
            ->get()
            ->keyBy('slate_game_id');
    }

    /**
     * The Picks tab's three zones, each by day, and the running count.
     *
     *  - toPick: not kicked off, and not picked before this tab opened. A
     *    TBD game sits here on its day, untappable, because it is a game
     *    the reader will have to pick.
     *  - picked: not kicked off, picked on an earlier visit. Still tappable.
     *  - played: kicked off, live or final, newest day first.
     *
     * `open` is the games that can be picked right now (both teams known,
     * not kicked off) and `made` the reader's picks among them: a TBD game
     * joins the count when its teams land, a kicked one leaves it.
     *
     * `fresh` is a reader who had made no pick when this tab opened. It is
     * what the welcome reads, and it holds for the whole visit for the same
     * reason a card does not change zones: a line that left on the first
     * tap would pull every card up from under the thumb that tapped it.
     *
     * @return array{toPick: Collection, picked: Collection, played: Collection, playedCount: int, live: int, made: int, open: int, fresh: bool}
     */
    #[Computed]
    public function zones(): array
    {
        $games = $this->slate?->games ?? collect();
        $picks = $this->myPicks;
        $opened = $this->openedAt === null ? now() : CarbonImmutable::parse($this->openedAt);

        [$played, $upcoming] = $games->partition(fn (SlateGame $slateGame) => $slateGame->game->hasKickedOff());

        [$picked, $toPick] = $upcoming->partition(function (SlateGame $slateGame) use ($picks, $opened) {
            $made = $picks->get($slateGame->id)?->created_at;

            return $made !== null && $made->lt($opened);
        });

        $pickable = $upcoming->filter(fn (SlateGame $slateGame) => $slateGame->game->home_team_id !== null
            && $slateGame->game->away_team_id !== null);

        return [
            'toPick' => $this->byDay($toPick),
            'picked' => $this->byDay($picked),
            'played' => $this->byDay($played, newestFirst: true),
            'playedCount' => $played->count(),
            'live' => $played->filter(fn (SlateGame $slateGame) => $slateGame->game->isInProgress())->count(),
            'made' => $pickable->filter(fn (SlateGame $slateGame) => $picks->has($slateGame->id))->count(),
            'open' => $pickable->count(),
            'fresh' => ! $picks->contains(fn (Pick $pick) => $pick->created_at !== null && $pick->created_at->lt($opened)),
        ];
    }

    /**
     * Slate games under their Eastern kickoff day, in kickoff order. A game
     * with no kickoff has no day to sit under: it is filed last under a
     * heading that says so, never under a made-up date.
     *
     * @param  Collection<int, SlateGame>  $slateGames
     * @return Collection<int, array{key: string, label: string, games: Collection<int, SlateGame>}>
     */
    private function byDay(Collection $slateGames, bool $newestFirst = false): Collection
    {
        $timezone = config('cfb.timezone');

        $days = $slateGames
            ->sortBy(fn (SlateGame $slateGame) => [
                $slateGame->game->kickoff_at === null ? 1 : 0,
                $slateGame->game->kickoff_at?->getTimestamp() ?? 0,
                $slateGame->position,
            ])
            ->groupBy(fn (SlateGame $slateGame) => $slateGame->game->kickoff_at?->timezone($timezone)->format('Y-m-d') ?? 'unscheduled')
            ->map(fn (Collection $games, string $key) => [
                'key' => $key,
                'label' => $key === 'unscheduled'
                    ? 'Date not set'
                    : $games->first()->game->kickoff_at->timezone($timezone)->format('D, M j'),
                'games' => $games->values(),
            ])
            ->values();

        return $newestFirst ? $days->reverse()->values() : $days;
    }

    /** The Bowl Group whose standings are showing, or null for Overall. Only ever one of the reader's own. */
    #[Computed]
    public function standingsGroup(): ?Group
    {
        return $this->scope === self::OVERALL ? null : $this->myGroups->firstWhere('code', $this->scope);
    }

    /**
     * The standings rows, straight from BowlBoard: it decides who is listed,
     * in what order and who is marked unconfirmed. This only shapes a row
     * for the page — first name and last initial, and which one is the
     * reader's. Read only while the Standings tab is showing.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, confirmed: bool, mine: bool}>
     */
    #[Computed]
    public function standings(): Collection
    {
        if ($this->view !== 'standings' || $this->slate === null) {
            return collect();
        }

        $me = auth()->id();

        return BowlBoard::rows($this->slate, $this->standingsGroup)->map(fn (array $row) => [
            'id' => $row['user']->id,
            'name' => $this->shortName($row['user']),
            'rank' => $row['rank'],
            'points' => $row['points'],
            'correct' => $row['correct'],
            'played' => $row['played'],
            'confirmed' => $row['confirmed'],
            'mine' => $row['user']->id === $me,
        ]);
    }

    /** "Pat S." — first name and last initial. A handle is never required here. */
    private function shortName(User $user): string
    {
        $initial = Str::upper(mb_substr(trim((string) $user->last_name), 0, 1));

        return trim($user->first_name.' '.($initial === '' ? '' : $initial.'.'));
    }

    /** This screen's own URL, built from the live group only. */
    private function here(): string
    {
        return $this->bowlGroup === null
            ? route('bowl', absolute: false)
            : route('bowl.group', ['code' => $this->bowlGroup->code], absolute: false);
    }

    private function seat(): void
    {
        try {
            app(JoinBowl::class)->handle(auth()->user(), $this->bowlGroup);
        } catch (BowlNotOpen) {
            // No house built yet: the screen says so to the admin.
        }

        unset($this->mySeat, $this->seated, $this->counts, $this->myGroups);
    }

    /**
     * One tap, one pick, through MakeBowlPick and nothing else. Every
     * refusal the action can make becomes a reason on that card; the render
     * that follows prints what is actually stored, so the card can never
     * keep showing a pick that was not saved.
     */
    public function pick(int $slateGameId, int $teamId, MakeBowlPick $action): void
    {
        if (! $this->available) {
            return;
        }

        unset($this->refusals[$slateGameId]);

        try {
            $action->handle(auth()->user(), SlateGame::query()->findOrFail($slateGameId), $teamId);
        } catch (PickLocked) {
            $this->refusals[$slateGameId] = 'bowl.pick.locked';
        } catch (BowlEntryUnconfirmed) {
            $this->refusals[$slateGameId] = 'bowl.pick.unconfirmed';
        } catch (NotGroupMember|AuthenticationException) {
            $this->refusals[$slateGameId] = 'bowl.pick.no_seat';
        } catch (ModelNotFoundException|InvalidArgumentException) {
            // A stale card: the game left the slate, lost a team or changed
            // one between the render and the tap.
            $this->refusals[$slateGameId] = 'bowl.pick.changed';
        }

        unset($this->myPicks, $this->zones, $this->mySeat, $this->seated, $this->counts);
    }

    public function enter(EnterBowlDoor $door): void
    {
        if (auth()->check()) {
            $this->seat();

            return;
        }

        $this->linkSent = false;

        $this->validate([
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $result = $door->handle($this->firstName, $this->lastName, $this->email, request()->ip(), $this->bowlGroup);

        if ($result['outcome'] === EnterBowlDoor::WAIT) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', [
                    'seconds' => $result['wait'],
                    'minutes' => ceil($result['wait'] / 60),
                ]),
            ]);
        }

        if ($result['outcome'] === EnterBowlDoor::CLOSED) {
            throw ValidationException::withMessages(['email' => Voice::line('bowl.closed')]);
        }

        if ($result['outcome'] === EnterBowlDoor::LINK_SENT) {
            // The password route back lands here too.
            session()->put('url.intended', $this->here());
            $this->linkSent = true;

            return;
        }

        Auth::login($result['user'], remember: true);
        Session::regenerate();

        $this->redirect($this->here(), navigate: true);
    }

    public function createGroup(CreateBowlGroup $create): void
    {
        abort_unless(auth()->check(), 403);

        $this->validate(['groupName' => ['required', 'string', 'max:'.CreateBowlGroup::MAX_NAME]]);

        try {
            $group = $create->handle(auth()->user(), $this->groupName);
        } catch (BowlNotOpen) {
            throw ValidationException::withMessages(['groupName' => Voice::line('bowl.closed')]);
        }

        session()->flash('status', Voice::line('bowl.groups.created', ['group' => $group->name]));

        // Back to the Groups tab, where the new group's link is.
        $this->redirectRoute('bowl.group', ['code' => $group->code, 'view' => 'groups'], navigate: true);
    }
}; ?>

@php
    $engine = $this->slate?->contest->mode->engine($this->slate->contest->settings);
    $zones = $this->zones;
@endphp

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" data-bowl>
    <h1 class="sr-only">Bowl Pick'em</h1>

    {{-- The seasonal skin's ornaments for this screen: snowfall behind its
         top, and (holiday) a string of lights across it. Both are out of
         flow and render nothing without a skin. --}}
    <x-skin.ornament name="snowfall" />
    <x-skin.ornament name="lights" />

    @if (! $this->available)
        {{-- Plain on purpose: nothing behind it, nothing to tap. --}}
        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-closed>
            <flux:heading size="lg">Bowl Pick'em<x-skin.ornament name="sprig" /></flux:heading>
            <flux:subheading>{{ Voice::line('bowl.closed') }}</flux:subheading>
        </div>
    @elseif ($this->slate === null)
        {{-- Before opening only an admin can be standing here. After it,
             a reader gets the plain line and never a build command. --}}
        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-no-house>
            <flux:heading size="lg">Bowl Pick'em<x-skin.ornament name="sprig" /></flux:heading>
            @if (auth()->user()?->isAdmin())
                <flux:subheading>No bowl slate yet. Build it with <code>pickem:bowl-slate --force</code>, then come back.</flux:subheading>
            @else
                <flux:subheading>{{ Voice::line('bowl.closed') }}</flux:subheading>
            @endif
        </div>
    @else
        @guest
            @if ($this->deadCode)
                <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-700 dark:bg-amber-950/40" data-bowl-dead-code>
                    {{ Voice::line('bowl.door.dead') }}
                </div>
            @endif

            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="flex flex-col gap-1">
                    {{-- The sprig rides the screen's own name only: a
                         Bowl Group's door is titled with the group's. --}}
                    <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}@if ($this->bowlGroup === null)<x-skin.ornament name="sprig" />@endif</flux:heading>
                    <flux:subheading>
                        {{ $this->bowlGroup === null
                            ? Voice::line('bowl.pitch')
                            : Voice::line('bowl.pitch_group', ['group' => $this->bowlGroup->name]) }}
                    </flux:subheading>
                </div>

                @if ($linkSent)
                    <div class="flex flex-col gap-2" data-bowl-link-sent>
                        <p class="text-sm font-medium">{{ Voice::line('bowl.door.sent') }}</p>
                        <flux:link :href="route('login')" wire:navigate class="text-sm">Use your password instead</flux:link>
                    </div>
                @else
                    <form wire:submit="enter" class="flex flex-col gap-4" data-bowl-door>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <flux:input wire:model="firstName" label="First name" required autocomplete="given-name" />
                            <flux:input wire:model="lastName" label="Last name" required autocomplete="family-name" />
                        </div>
                        <flux:input wire:model="email" label="Email address" type="email" required autocomplete="email" placeholder="you@example.com" />
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="enter" class="w-full">
                            I'm in
                        </flux:button>
                    </form>
                @endif
            </div>

            {{-- The slate beneath the door, read-only: what they are being
                 asked to join, before they give a name. --}}
            <section class="flex flex-col gap-4" data-bowl-preview>
                <h2 class="text-sm font-bold">The slate</h2>

                @include('partials.bowl-days', ['days' => $zones['toPick'], 'zone' => 'open', 'interactive' => false])
                @include('partials.bowl-played', ['interactive' => false])
            </section>
        @else
            <div class="flex flex-col gap-4" data-bowl-seated>
                <x-plate
                    :tabs="['picks' => 'Picks', 'standings' => 'Standings', 'groups' => 'Groups']"
                    :selected="$view"
                    key-prefix="bowl-view"
                />

                @if (session('status'))
                    <p class="text-sm font-medium text-green-700 dark:text-green-400">{{ session('status') }}</p>
                @endif

                @if ($this->deadCode)
                    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-700 dark:bg-amber-950/40" data-bowl-dead-code>
                        {{ Voice::line('bowl.door.dead') }}
                    </div>
                @endif

                @if (! auth()->user()->hasVerifiedEmail())
                    {{-- ONE band, and it cannot be waved away: inside the
                         window it names the deadline, past it it says the
                         one thing left to do. verify-callout owns the poll
                         and the resend; the key remounts it when the window
                         closes, because a child's props are not reactive. --}}
                    <div data-bowl-confirm="{{ $this->counts ? 'window' : 'lapsed' }}">
                        <livewire:verify-callout
                            :body-key="$this->counts ? 'bowl.confirm.window' : 'bowl.confirm.lapsed'"
                            :body-replace="['deadline' => (string) $this->deadlineLabel]"
                            :dismissable="false"
                            :wire:key="'bowl-confirm-'.($this->counts ? 'window' : 'lapsed')"
                            @email-verified="$refresh"
                        />
                    </div>
                @endif

                @if ($view === 'picks')
                    <div class="flex flex-col gap-4" wire:key="bowl-tab-picks" data-bowl-picks>
                        @if ($zones['fresh'])
                            {{-- The seat, said on the visit that takes it.
                                 It stays while that visit lasts, so the first
                                 tap moves nothing, and is gone the next time
                                 the tab opens. --}}
                            <div class="flex flex-col gap-1" data-bowl-welcome>
                                <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}@if ($this->bowlGroup === null)<x-skin.ornament name="sprig" />@endif</flux:heading>
                                <flux:subheading>
                                    {{ $this->bowlGroup === null
                                        ? Voice::line('bowl.seated')
                                        : Voice::line('bowl.seated_group', ['group' => $this->bowlGroup->name]) }}
                                </flux:subheading>
                            </div>
                        @endif

                        {{-- The running count, on screen while the cards
                             scroll under it. --}}
                        <div class="sticky top-[var(--chrome-offset)] z-30 -mx-4 flex items-center justify-between gap-3 border-b border-zinc-100 bg-white px-4 py-2 dark:border-zinc-800/60 dark:bg-zinc-950" data-bowl-count>
                            @if ($zones['open'] === 0)
                                <span class="text-sm font-medium text-zinc-500">No games to pick right now</span>
                            @elseif ($zones['made'] >= $zones['open'])
                                <span class="flex items-center gap-1.5 text-sm font-medium text-emerald-700 dark:text-emerald-400">
                                    <flux:icon.check-circle-fill variant="micro" class="size-4 shrink-0" />
                                    All {{ $zones['open'] }} picked
                                </span>
                            @else
                                <span class="text-sm font-medium">
                                    <span class="tabular font-bold">{{ $zones['made'] }}</span> of <span class="tabular font-bold">{{ $zones['open'] }}</span> picked
                                </span>
                            @endif
                        </div>

                        @if ($zones['toPick']->isNotEmpty())
                            <section class="flex flex-col gap-4" wire:key="bowl-zone-topick" data-bowl-zone="to-pick">
                                <h2 class="text-sm font-bold">To pick</h2>
                                @include('partials.bowl-days', ['days' => $zones['toPick'], 'zone' => 'topick', 'interactive' => $this->counts])
                            </section>
                        @endif

                        @if ($zones['picked']->isNotEmpty())
                            <section class="flex flex-col gap-4" wire:key="bowl-zone-picked" data-bowl-zone="picked">
                                <h2 class="text-sm font-bold">Picked</h2>
                                @include('partials.bowl-days', ['days' => $zones['picked'], 'zone' => 'picked', 'interactive' => $this->counts])
                            </section>
                        @endif

                        @include('partials.bowl-played', ['interactive' => $this->counts])
                    </div>
                @elseif ($view === 'standings')
                    <div class="flex flex-col gap-3" wire:key="bowl-tab-standings" data-bowl-standings>
                        @if ($this->myGroups->isNotEmpty())
                            <x-filter-menu
                                :items="[
                                    ['value' => 'overall', 'label' => 'Overall'],
                                    ...$this->myGroups->map(fn ($group) => ['value' => $group->code, 'label' => $group->name])->all(),
                                ]"
                                :selected="$this->standingsGroup?->code ?? 'overall'"
                                model="scope"
                                label="Standings for"
                                key-prefix="bowl-scope"
                            />
                        @endif

                        @if ($this->standings->isEmpty())
                            <p class="rounded-xl border border-zinc-200 p-5 text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-300" data-bowl-standings-empty>
                                {{ Voice::line('bowl.standings.empty') }}
                            </p>
                        @else
                            <ol class="flex flex-col divide-y divide-zinc-100 rounded-lg border border-zinc-200 bg-white dark:divide-zinc-800/60 dark:border-zinc-800 dark:bg-zinc-900">
                                <li class="flex items-center gap-3 px-3 py-1.5 text-micro font-semibold tracking-wide text-zinc-500 uppercase" aria-hidden="true">
                                    <span class="w-6 shrink-0">#</span>
                                    <span class="min-w-0 flex-1">Player</span>
                                    <span class="w-16 shrink-0 text-right">Correct</span>
                                    <span class="w-10 shrink-0 text-right">Pts</span>
                                </li>

                                @foreach ($this->standings as $row)
                                    <li
                                        wire:key="bowl-row-{{ $row['id'] }}"
                                        data-bowl-row="{{ $row['id'] }}"
                                        @if ($row['mine']) data-bowl-me @endif
                                        @class([
                                            'flex items-center gap-3 px-3 py-2.5',
                                            'bg-zinc-50 dark:bg-zinc-800/50' => $row['mine'],
                                        ])
                                    >
                                        <span class="tabular w-6 shrink-0 text-sm text-zinc-500">{{ $row['rank'] }}</span>

                                        <span class="flex min-w-0 flex-1 items-center gap-2">
                                            <span @class(['min-w-0 truncate text-sm', 'font-bold' => $row['mine'], 'font-medium' => ! $row['mine']])>{{ $row['name'] }}</span>

                                            @unless ($row['confirmed'])
                                                {{-- Inside its window: listed, and marked. --}}
                                                <span class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-micro font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300" data-bowl-unconfirmed>Unconfirmed</span>
                                            @endunless
                                        </span>

                                        <span class="tabular w-16 shrink-0 text-right text-micro text-zinc-500">
                                            {{ $row['correct'] }} of {{ $row['played'] }}<span class="sr-only"> correct</span>
                                        </span>
                                        <span class="tabular w-10 shrink-0 text-right text-sm font-semibold">
                                            {{ $row['points'] }}<span class="sr-only"> points</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ol>
                        @endif
                    </div>
                @else
                    <div class="flex flex-col gap-5" wire:key="bowl-tab-groups" data-bowl-groups>
                        @foreach ($this->myGroups as $group)
                            <div wire:key="bowl-group-{{ $group->id }}" class="flex flex-col gap-2" data-bowl-group="{{ $group->code }}">
                                <p class="text-sm font-bold">{{ $group->name }}</p>
                                {{-- No templates: InviteTemplates is the weekly pitch (the
                                     spread, a weekly deadline) and says nothing true about
                                     a Bowl Group. Link, share sheet, code and QR only. --}}
                                <x-invite-panel
                                    :url="route('bowl.group', ['code' => $group->code])"
                                    :code="$group->code"
                                    :title="$group->name"
                                    :share-text="Voice::line('bowl.pitch_group', ['group' => $group->name])"
                                    :templates="[]"
                                />
                            </div>
                        @endforeach

                        <form wire:submit="createGroup" class="flex flex-col gap-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-start>
                            <div class="flex flex-col gap-1">
                                <flux:heading>Start a group</flux:heading>
                                <flux:subheading>{{ Voice::line('bowl.groups.start') }}</flux:subheading>
                            </div>
                            <flux:input wire:model="groupName" label="Group name" maxlength="{{ CreateBowlGroup::MAX_NAME }}" required />
                            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createGroup" class="self-start">
                                Start a group
                            </flux:button>
                        </form>

                        {{-- THE REGULAR SEASON, one tap away. My Picks sends
                             everybody here while the bowl pick'em is open, so
                             this is the door back to a weekly group: its final
                             standings, its played slates and its thread. A dashed
                             row because it goes ELSEWHERE, and at the foot
                             because the tab's own business is Bowl Groups. --}}
                        @if ($this->seasonGroups->isNotEmpty())
                            <div class="flex flex-col gap-2" data-bowl-season>
                                @foreach ($this->seasonGroups as $group)
                                    <x-link-row
                                        wire:key="bowl-season-{{ $group->id }}"
                                        :href="route('pickem.group', $group)"
                                        :title="$group->name"
                                        data-bowl-season-group="{{ $group->id }}"
                                    >
                                        <span class="block pt-0.5 text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('bowl.groups.season') }}</span>
                                    </x-link-row>
                                @endforeach
                            </div>
                        @endif
                    </div>
                @endif
            </div>
        @endguest
    @endif
</div>
