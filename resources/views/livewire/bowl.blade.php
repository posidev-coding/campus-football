<?php

use App\Enums\SignInDestination;
use App\Livewire\Concerns\GuessesTitleTotal;
use App\Livewire\Concerns\OpensBowlDoor;
use App\Livewire\Concerns\PlaysBowl;
use App\Models\Group;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Services\Contests\BowlMode;
use App\Support\Bowl;
use App\Support\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * BOWL PICK'EM — /bowls and /bowls/{CODE}: the pick list, and the door to it
 * (bowl-pickem.md; bowl-season-refresh.md, checkpoint 2). The standings and
 * the groups are their own screen, `bowl-standings`.
 *
 *  - NOT OPEN: while Bowl::isOpen() is false, everybody but a signed-in
 *    admin reads one plain line, and nothing on the screen writes — the
 *    actions refuse on the same answer, so a forged call writes nothing
 *    either. The admin gets the real thing to rehearse before opening.
 *  - A GUEST gets the door (OpensBowlDoor) and the slate beneath it,
 *    read-only. Both ways through it land back on this same URL.
 *  - SIGNED IN: there is no door. They are seated on arrival — the house,
 *    and the Bowl Group when the code is live — and get the pick list.
 *  - A DEAD CODE says so on the page and is never a 404; the reader can
 *    still play. The code is looked up as a Bowl Group and nothing else.
 *
 * THE LIST is the schedule, in the order it is played: Played, folded away,
 * then On now, then everything ahead. A tap saves through MakeBowlPick
 * (PlaysBowl) and nothing else; there is no submit. A PICK NEVER MOVES A GAME,
 * on this visit or the next: people pick in small batches and come back to
 * where they left off. The bar's Next finds the next game without one. A
 * final stays put until the next visit too (`playedIds`): whoever watched it
 * end is still looking at it.
 *
 * SCORES KEEP THEMSELVES CURRENT: the screen polls itself while PlaysBowl
 * says there is something to catch up on, and not otherwise.
 */
new class extends Component
{
    use GuessesTitleTotal, OpensBowlDoor, PlaysBowl;

    /** What `?view=` named while the standings and the groups were tabs here. */
    private const MOVED_VIEWS = ['standings', 'groups'];

    /**
     * The quick filters over Coming up, in the order they are offered: the
     * name on the tab, and the stored tiers it keeps. "Snoozers" is the
     * founder's call (2026-12-13): every bowl with no banner on its card.
     */
    private const VIEWS = [
        'playoff' => ['Playoffs', BowlMode::PLAYOFF_TIERS],
        'ranked' => ['Top 25', [BowlMode::MAIN_CARD_TIER]],
        'rest' => ['Snoozers', [BowlMode::UNDERCARD_TIER]],
    ];

    /**
     * The /bowls/{code} code as it arrived, upper-cased; looked up, never
     * trusted. Named apart from My Picks' editable `code` field, because
     * SearchLockedPropertiesTest sweeps locked names across every view.
     */
    #[Locked]
    public ?string $arrivedCode = null;

    /**
     * Which games Coming up shows. NOT in the address, and back to 'all' on
     * every visit: a filter somebody forgot would hide games they still have
     * to pick. Read it through `viewing`, which answers for a value this
     * screen does not offer.
     */
    public string $view = 'all';

    /**
     * When this screen was opened. A reader with no pick from before it is
     * new, and stays new for the visit.
     */
    #[Locked]
    public ?string $openedAt = null;

    /**
     * The slate games that were over when this screen opened. One that ends
     * while it is open stays under On now, with its result on it.
     *
     * @var list<int>
     */
    #[Locked]
    public array $playedIds = [];

    public function mount(?string $code = null): void
    {
        $this->arrivedCode = $code === null ? null : Str::upper(trim($code));
        $this->openedAt = now()->toDateTimeString();

        $this->playedIds = ! $this->available ? [] : ($this->slate?->games ?? collect())
            ->filter(fn (SlateGame $slateGame) => $slateGame->game->completed)
            ->pluck('id')
            ->values()
            ->all();

        // What the link unfurls as. A Bowl Group's link travels by text, so
        // this card is many people's first look.
        $this->describe($this->bowlGroup);

        if ($this->available && auth()->check()) {
            $this->seat($this->bowlGroup);
        }

        if ($this->wantsStandings()) {
            $this->redirectRoute('bowl.standings', array_filter(['group' => $this->bowlGroup?->code]));
        }
    }

    /**
     * An old link to a tab that is its own screen now. Not for a guest on a
     * group's link: the door is what that link is for, and it seats them in
     * the group. Not over a dead code either, which this page has to say.
     */
    private function wantsStandings(): bool
    {
        return in_array(request()->query('view'), self::MOVED_VIEWS, true)
            && $this->available
            && ! $this->deadCode
            && (auth()->check() || $this->bowlGroup === null);
    }

    /**
     * What the door can state about the slate, read off the slate itself:
     * how many games, and the days it runs from and to in Eastern time. A
     * game with no kickoff counts as a game and adds no date; a slate with
     * no kickoff at all states no dates rather than a guessed pair.
     *
     * @return list<string>
     */
    #[Computed]
    public function slateFacts(): array
    {
        $games = $this->slate?->games ?? collect();

        if ($games->isEmpty()) {
            return [];
        }

        $facts = [$games->count().' '.Str::plural('game', $games->count())];

        $timezone = config('cfb.timezone');
        $kickoffs = $games
            ->map(fn (SlateGame $slateGame) => $slateGame->game->kickoff_at?->timezone($timezone))
            ->filter()
            ->sortBy(fn ($kickoff) => $kickoff->getTimestamp())
            ->values();

        if ($kickoffs->isNotEmpty()) {
            $first = $kickoffs->first();
            $last = $kickoffs->last();

            $facts[] = $first->isSameDay($last)
                ? $first->format('M j')
                : $first->format('M j').' – '.$last->format('M j');
        }

        return $facts;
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

    /**
     * The list's three zones, each by day, and the running count.
     *
     *  - played: over when this screen opened. A game that should have ended
     *    hours ago and never did is here too, not On now.
     *  - onNow: kicked off and being played, or ended since this screen opened.
     *  - ahead: not kicked off, picked or not. A TBD game sits here on its
     *    day, untappable, because it is a game the reader will have to pick.
     *    It is the only zone the quick filter narrows: a game being played is
     *    never hidden, and neither the counts nor the bar's links follow it.
     *
     * `open` is the games that can be picked right now (both teams known,
     * not kicked off) and `made` the reader's picks among them: a TBD game
     * joins the count when its teams land, a kicked one leaves it.
     *
     * `fresh` is a reader who had made no pick when this screen opened. It is
     * what the welcome reads, and it holds for the whole visit: a line that left on the first tap would pull every card up from under the thumb that tapped it.
     *
     * @return array{onNow: Collection, ahead: Collection, played: Collection, playedCount: int, playing: int, live: int, made: int, open: int, fresh: bool}
     */
    #[Computed]
    public function zones(): array
    {
        $games = $this->slate?->games ?? collect();
        $picks = $this->myPicks;
        $opened = $this->openedAt === null ? now() : CarbonImmutable::parse($this->openedAt);

        [$kicked, $upcoming] = $games->partition(fn (SlateGame $slateGame) => $slateGame->game->hasKickedOff());

        [$onNow, $played] = $kicked->partition(fn (SlateGame $slateGame) => $slateGame->game->isOnNow()
            || ($slateGame->game->completed && ! in_array($slateGame->id, $this->playedIds, true)));

        $pickable = $upcoming->filter(fn (SlateGame $slateGame) => $slateGame->game->home_team_id !== null
            && $slateGame->game->away_team_id !== null);

        return [
            'onNow' => $this->byDay($onNow),
            'ahead' => $this->byDay($this->viewing === 'all' ? $upcoming : $upcoming->filter(
                fn (SlateGame $slateGame) => in_array($slateGame->tier, self::VIEWS[$this->viewing][1], true)
            )),
            'played' => $this->byDay($played),
            'playedCount' => $played->count(),
            'playing' => $onNow->reject(fn (SlateGame $slateGame) => $slateGame->game->completed)->count(),
            'live' => $onNow->filter(fn (SlateGame $slateGame) => $slateGame->game->isInProgress())->count(),
            'made' => $pickable->filter(fn (SlateGame $slateGame) => $picks->has($slateGame->id))->count(),
            'open' => $pickable->count(),
            'fresh' => ! $picks->contains(fn (Pick $pick) => $pick->created_at !== null && $pick->created_at->lt($opened)),
        ];
    }

    /**
     * The filters worth offering: the ones with a game still ahead. In late
     * January only the playoff is left, and a filter that changes nothing is
     * not offered.
     *
     * @return list<array{value: string, label: string}>
     */
    #[Computed]
    public function views(): array
    {
        $tiers = ($this->slate?->games ?? collect())
            ->reject(fn (SlateGame $slateGame) => $slateGame->game->hasKickedOff())
            ->pluck('tier');

        $offered = collect(self::VIEWS)->filter(fn (array $view) => $tiers->intersect($view[1])->isNotEmpty());

        if ($offered->count() < 2) {
            return [];
        }

        return $offered
            ->map(fn (array $view, string $key) => ['value' => $key, 'label' => $view[0]])
            ->prepend(['value' => 'all', 'label' => 'All'])
            ->values()
            ->all();
    }

    /** The filter in force: everything, unless one that is offered was asked for. */
    #[Computed]
    public function viewing(): string
    {
        return in_array($this->view, array_column($this->views, 'value'), true) ? $this->view : 'all';
    }

    /**
     * Can a moving line still change the upset bonus on a game ahead? Said
     * ONCE, over the list: it is the one thing the line changes for a
     * straight-up pick. Any lined game outside the playoff counts, because a
     * small line can grow into one that pays.
     */
    #[Computed]
    public function linesMove(): bool
    {
        return ($this->slate?->games ?? collect())->contains(fn (SlateGame $slateGame) => in_array($slateGame->tier, BowlMode::UPSET_TIERS, true)
            && $slateGame->line_closed_at === null
            && $slateGame->market_spread !== null
            && ! $slateGame->game->hasKickedOff());
    }

    /**
     * Slate games under their Eastern kickoff day, in kickoff order. A game
     * with no kickoff has no day to sit under: it is filed last under a
     * heading that says so, never under a made-up date.
     *
     * @param  Collection<int, SlateGame>  $slateGames
     * @return Collection<int, array{key: string, label: string, games: Collection<int, SlateGame>}>
     */
    private function byDay(Collection $slateGames): Collection
    {
        $timezone = config('cfb.timezone');

        return $slateGames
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
    }

    protected function doorGroup(): ?Group
    {
        return $this->bowlGroup;
    }

    /** This screen's own URL, built from the live group only. */
    protected function here(): string
    {
        return $this->bowlGroup === null
            ? route('bowl', absolute: false)
            : route('bowl.group', ['code' => $this->bowlGroup->code], absolute: false);
    }
}; ?>

@php
    $engine = $this->slate?->contest->mode->engine($this->slate->contest->settings);
    $zones = $this->zones;
    $screenName = "Bowl Pick'em";
@endphp

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" @if ($this->polls) wire:poll.30s.visible @endif data-bowl>
    <h1 class="sr-only">Bowl Pick'em</h1>

    @if (! $this->available)
        {{-- Plain on purpose: nothing behind it, nothing to tap. --}}
        <x-bowl-hero :title="$screenName" data-bowl-closed>
            {{ Voice::line('bowl.closed') }}
        </x-bowl-hero>
    @elseif ($this->slate === null)
        {{-- Before opening only an admin can be standing here. After it,
             a reader gets the plain line and never a build command. --}}
        <x-bowl-hero :title="$screenName" data-bowl-no-house>
            @if (auth()->user()?->isAdmin())
                No bowl slate yet. Build it with <code>pickem:bowl-slate --force</code>, then come back.
            @else
                {{ Voice::line('bowl.closed') }}
            @endif
        </x-bowl-hero>
    @else
        @guest
            {{-- WHAT THIS IS, before it asks for a name: most people land
                 here from a link a friend sent and have never seen the app.
                 A Bowl Group's door is titled with the group's name and
                 keeps the screen's own above it. The facts are the slate's. --}}
            <x-bowl-hero
                :title="$this->bowlGroup?->name ?? $screenName"
                :eyebrow="$this->bowlGroup === null ? null : $screenName"
                :facts="$this->slateFacts"
            >
                {{ $this->bowlGroup === null
                    ? Voice::line('bowl.pitch')
                    : Voice::line('bowl.pitch_group', ['group' => $this->bowlGroup->name]) }}
            </x-bowl-hero>

            @if ($this->deadCode)
                <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-700 dark:bg-amber-950/40" data-bowl-dead-code>
                    {{ Voice::line('bowl.door.dead') }}
                </div>
            @endif

            <x-bowl-challenge />

            @include('partials.bowl-door')

            {{-- The slate beneath the door, read-only: what they are being
                 asked to join, before they give a name. The line under the
                 heading says so, because these cards look like the ones a
                 player taps and do nothing. --}}
            <section class="flex flex-col gap-4" data-bowl-preview>
                <div class="flex flex-col gap-1">
                    <h2 class="text-sm font-bold">The slate</h2>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400" data-bowl-preview-note>{{ Voice::line('bowl.preview') }}</p>
                </div>

                @include('partials.bowl-list', ['interactive' => false])
            </section>
        @else
            <div class="flex flex-col gap-4" data-bowl-seated>
                {{-- THE RUNNING COUNT, on screen while the cards scroll under
                     it: the string of lights, the same fact in words, and the
                     ways around a long list. NEXT goes to the next game down
                     the page with no pick, and back to the first one from the
                     bottom, so nobody has to scroll past what they have done.
                     It measures against the bar and stops 36px under it, with
                     the day's heading in view; /bowls#next arrives there. The
                     other link goes to the games being played or, with every
                     pick in, to the ones that are over. Nothing here changes
                     the row's height, so a tap moves nothing. --}}
                <x-bowl-bar title="Picks" :lights="$this->lights">
                    <div class="flex min-h-11 items-center gap-3 text-sm whitespace-nowrap" data-bowl-count>
                        @if ($zones['open'] === 0)
                            <span class="text-zinc-300">No games to pick right now</span>
                        @elseif ($zones['made'] >= $zones['open'])
                            <span class="font-semibold">All {{ $zones['open'] }} picked</span>
                        @else
                            <span class="tabular font-semibold">{{ $zones['made'] }} of {{ $zones['open'] }} <span class="max-[389px]:sr-only">picked</span></span>

                            @if ($this->counts)
                                <button
                                    type="button"
                                    x-data="{
                                        next(behavior = 'smooth') {
                                            const bar = $root.closest('[data-bowl-bar]').getBoundingClientRect().bottom;
                                            const open = [...document.querySelectorAll('[data-bowl-open]')].filter((card) => ! card.querySelector('[data-picked=true]'));
                                            const atEnd = scrollY + innerHeight >= document.documentElement.scrollHeight - 2;
                                            const card = (atEnd ? null : open.find((card) => card.getBoundingClientRect().top > bar + 44)) ?? open[0];

                                            // Nothing left in this filter, and a game left somewhere.
                                            if (! card) {
                                                if ($wire.view !== 'all') $wire.set('view', 'all').then(() => requestAnimationFrame(() => this.next(behavior)));

                                                return;
                                            }

                                            card.focus({ preventScroll: true });
                                            scrollTo({ top: scrollY + card.getBoundingClientRect().top - bar - 36, behavior });
                                        },
                                    }"
                                    x-init="if (location.hash === '#next') setTimeout(() => next('instant'), 80)"
                                    x-on:click="next()"
                                    class="focus-ring relative flex h-8 items-center gap-1 rounded-full bg-white/15 ps-3 pe-2 font-semibold after:absolute after:-inset-x-1 after:-inset-y-1.5 hover:bg-white/25"
                                    aria-label="Next game to pick"
                                    data-bowl-next
                                >
                                    Next
                                    <flux:icon name="chevron-down" variant="micro" />
                                </button>
                            @endif
                        @endif

                        @if ($zones['live'] > 0)
                            <a href="#bowl-on-now" class="focus-ring -me-2 flex min-h-11 items-center gap-1 rounded px-2 font-semibold text-red-300" data-bowl-jump>
                                <x-live-dot />
                                {{ $zones['live'] }} live
                            </a>
                        @elseif ($zones['made'] >= $zones['open'] && $this->owesGuess)
                            {{-- Every pick in and one question left. --}}
                            <a
                                href="#bowl-guess"
                                @if (! in_array($this->viewing, ['all', 'playoff'], true))
                                    {{-- It sits under the title game, which this filter has put away. --}}
                                    x-data
                                    x-on:click.prevent="$wire.set('view', 'all').then(() => requestAnimationFrame(() => document.getElementById('bowl-guess')?.scrollIntoView({ block: 'start' })))"
                                @endif
                                class="focus-ring -me-2 flex min-h-11 items-center gap-1 rounded px-2 font-semibold text-amber-300 hover:text-amber-200" data-bowl-jump>
                                Tiebreaker left
                                <flux:icon name="chevron-down" variant="micro" />
                            </a>
                        @elseif ($zones['playedCount'] > 0 && ($zones['made'] >= $zones['open'] || ! $this->counts))
                            <a
                                href="#bowl-played"
                                x-data
                                x-on:click.prevent="$dispatch('bowl-show-played')"
                                class="focus-ring -me-2 flex min-h-11 items-center gap-1 rounded px-2 font-medium text-zinc-300 hover:text-white"
                                data-bowl-jump
                            >
                                Played {{ $zones['playedCount'] }}
                                <flux:icon name="chevron-down" variant="micro" />
                            </a>
                        @endif
                    </div>
                </x-bowl-bar>

                @include('partials.bowl-verified')

                @if ($this->deadCode)
                    <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-700 dark:bg-amber-950/40" data-bowl-dead-code>
                        {{ Voice::line('bowl.door.dead') }}
                    </div>
                @endif

                @include('partials.bowl-confirm')

                <div class="flex flex-col gap-4" wire:key="bowl-tab-picks" data-bowl-picks>
                    @if ($zones['fresh'])
                        {{-- The seat, said on the visit that takes it.
                             It stays while that visit lasts, so the first
                             tap moves nothing, and is gone the next time
                             the screen opens. --}}
                        <div class="flex flex-col gap-3" data-bowl-welcome>
                            <div class="flex flex-col gap-1">
                                <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}</flux:heading>
                                <flux:subheading>
                                    {{ $this->bowlGroup === null
                                        ? Voice::line('bowl.seated')
                                        : Voice::line('bowl.seated_group', ['group' => $this->bowlGroup->name]) }}
                                </flux:subheading>
                            </div>

                            <x-bowl-challenge :href="route('bowl.challenge')" />

                            @if ($this->counts)
                                {{-- HOW A PICK IS MADE. There is no
                                     submit button to imply it, so the
                                     visit that takes the seat is told:
                                     a tap is the pick, it saves, and it
                                     can change until kickoff. Only where
                                     a tap counts, and inside the welcome
                                     so it stays for the visit. --}}
                                <p class="flex items-start gap-2.5 rounded-xl border border-blue-200/70 bg-blue-50/60 px-3.5 py-3 text-sm text-zinc-700 dark:border-blue-900/40 dark:bg-blue-950/30 dark:text-zinc-300" data-bowl-how>
                                    <flux:icon.hand-index-thumb variant="micro" class="mt-0.5 text-blue-600 dark:text-blue-400" />
                                    <span class="min-w-0">{{ Voice::line('bowl.how') }}</span>
                                </p>
                            @endif
                        </div>
                    @endif

                    @include('partials.bowl-list', ['interactive' => $this->counts])
                </div>
            </div>
        @endguest
    @endif
</div>
