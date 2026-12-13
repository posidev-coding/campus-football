<?php

use App\Enums\SignInDestination;
use App\Livewire\Concerns\OpensBowlDoor;
use App\Livewire\Concerns\PlaysBowl;
use App\Models\Group;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Support\PageMeta;
use App\Support\Skin;
use App\Support\Voice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * BOWL PICK'EM — /bowl and /bowl/{CODE}: the pick list, and the door to it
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
 * THE LIST. Games by day in three zones: To pick (the next unpicked game is
 * first), Picked, and Played, folded away. A tap saves through MakeBowlPick
 * (PlaysBowl) and nothing else; there is no submit. A card stays in the zone
 * it was in when the screen opened (`openedAt`), so a pick never moves the
 * list under the thumb that made it — the next visit files it.
 */
new class extends Component
{
    use OpensBowlDoor, PlaysBowl;

    /** What `?view=` named while the standings and the groups were tabs here. */
    private const MOVED_VIEWS = ['standings', 'groups'];

    /**
     * The /bowl/{code} code as it arrived, upper-cased; looked up, never
     * trusted. Named apart from My Picks' editable `code` field, because
     * SearchLockedPropertiesTest sweeps locked names across every view.
     */
    #[Locked]
    public ?string $arrivedCode = null;

    /**
     * When this screen was opened. A pick made before it is filed under
     * Picked; one made since stays where it was tapped.
     */
    #[Locked]
    public ?string $openedAt = null;

    public function mount(?string $code = null): void
    {
        $this->arrivedCode = $code === null ? null : Str::upper(trim($code));
        $this->openedAt = now()->toDateTimeString();

        // What the link unfurls as. A Bowl Group's link travels by text, so
        // this card is many people's first look. Null with no skin, and the
        // slot then keeps the brand's own card.
        app(PageMeta::class)->set(image: Skin::image('og-bowl'));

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
     *  - toPick: not kicked off, and not picked before this screen opened. A
     *    TBD game sits here on its day, untappable, because it is a game
     *    the reader will have to pick.
     *  - picked: not kicked off, picked on an earlier visit. Still tappable.
     *  - played: kicked off, live or final, newest day first.
     *
     * `open` is the games that can be picked right now (both teams known,
     * not kicked off) and `made` the reader's picks among them: a TBD game
     * joins the count when its teams land, a kicked one leaves it.
     *
     * `fresh` is a reader who had made no pick when this screen opened. It is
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

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" data-bowl>
    <h1 class="sr-only">Bowl Pick'em</h1>

    @if (! $this->available)
        {{-- Plain on purpose: nothing behind it, nothing to tap. --}}
        <x-bowl-hero :title="$screenName" sprig data-bowl-closed>
            {{ Voice::line('bowl.closed') }}
        </x-bowl-hero>
    @elseif ($this->slate === null)
        {{-- Before opening only an admin can be standing here. After it,
             a reader gets the plain line and never a build command. --}}
        <x-bowl-hero :title="$screenName" sprig data-bowl-no-house>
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
                 keeps the screen's own above it; the sprig rides the
                 screen's own name only. The facts are the slate's. --}}
            <x-bowl-hero
                :title="$this->bowlGroup?->name ?? $screenName"
                :eyebrow="$this->bowlGroup === null ? null : $screenName"
                :facts="$this->slateFacts"
                :sprig="$this->bowlGroup === null"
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

                @include('partials.bowl-days', ['days' => $zones['toPick'], 'zone' => 'open', 'interactive' => false])
                @include('partials.bowl-played', ['interactive' => false])
            </section>
        @else
            <div class="flex flex-col gap-4" data-bowl-seated>
                <x-bowl-bar title="Picks" />

                {{-- THE CONFIRMATION LINK LANDED HERE: say it worked. Every
                     confirming path flashes `verify.moment` (the link, the
                     sign-in link a passwordless account is mailed, the
                     notice screen) and a bowl player's lands on this screen,
                     which used to drop it unread. Home's own row in Home's
                     own clothes, with nothing to dismiss.

                     The flash is one request long, and this row sits above
                     the cards: rendered plainly it would leave on the first
                     tap and pull every card up from under the thumb. So the
                     slot is `wire:ignore` — the server prints the row on the
                     load that carries the flash, and no later morph takes it
                     away. It holds no state: the next load simply has no
                     flash. `contents`, so an empty slot is no box and no
                     gap. --}}
                <div wire:ignore class="contents" data-bowl-verified-slot>
                    @if (session()->has('verify.moment') && auth()->user()->hasVerifiedEmail())
                        <div class="flex items-center gap-2.5 rounded-xl bg-emerald-50 py-2.5 pr-3 pl-3 ring-1 ring-emerald-200 dark:bg-emerald-950/30 dark:ring-emerald-900" data-bowl-verified>
                            <flux:icon.check-badge class="size-4 shrink-0 text-emerald-600 dark:text-emerald-500" />
                            <p class="min-w-0 flex-1 text-sm text-zinc-700 dark:text-zinc-300">{{ Voice::line('verify.celebration.bowl') }}</p>
                        </div>
                    @endif
                </div>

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
                                <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}@if ($this->bowlGroup === null)<x-skin.ornament name="sprig" />@endif</flux:heading>
                                <flux:subheading>
                                    {{ $this->bowlGroup === null
                                        ? Voice::line('bowl.seated')
                                        : Voice::line('bowl.seated_group', ['group' => $this->bowlGroup->name]) }}
                                </flux:subheading>
                            </div>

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

                    {{-- The running count, on screen while the cards
                         scroll under it: the words, a bar that fills as
                         the picks go in, and a way down to the games
                         that have kicked off, which sit under every
                         unpicked card. Spans and a link only — the count
                         is the first thing in the row, and the row's
                         height never depends on a pick. --}}
                    @php
                        $allPicked = $zones['open'] > 0 && $zones['made'] >= $zones['open'];
                        $progress = $zones['open'] > 0 ? (int) round(min($zones['made'], $zones['open']) / $zones['open'] * 100) : null;
                    @endphp
                    <div class="sticky top-[var(--chrome-offset)] z-30 -mx-4 flex min-h-11 items-center gap-3 border-b border-zinc-100 bg-white px-4 dark:border-zinc-800/60 dark:bg-zinc-950" data-bowl-count>
                        @if ($zones['open'] === 0)
                            <span class="min-w-0 flex-1 text-sm font-medium text-zinc-500 dark:text-zinc-400">No games to pick right now</span>
                        @elseif ($allPicked)
                            <span class="flex shrink-0 items-center gap-1.5 text-sm font-medium text-emerald-700 dark:text-emerald-400">
                                <flux:icon.check-circle-fill variant="micro" class="size-4 shrink-0" />
                                All {{ $zones['open'] }} picked
                            </span>
                        @else
                            <span class="shrink-0 text-sm font-medium">
                                <span class="tabular font-bold">{{ $zones['made'] }}</span> of <span class="tabular font-bold">{{ $zones['open'] }}</span> picked
                            </span>
                        @endif

                        @if ($progress !== null)
                            <span class="h-1.5 min-w-0 flex-1 overflow-hidden rounded-full bg-zinc-200 dark:bg-zinc-800" aria-hidden="true" data-bowl-progress="{{ $progress }}">
                                <span
                                    @class([
                                        'block h-full rounded-full transition-[width] duration-300',
                                        'bg-emerald-600 dark:bg-emerald-500' => $allPicked,
                                        'bg-blue-600 dark:bg-blue-400' => ! $allPicked,
                                    ])
                                    style="width: {{ $progress }}%"
                                ></span>
                            </span>
                        @endif

                        @if ($zones['playedCount'] > 0)
                            <a
                                href="#bowl-played"
                                x-data
                                x-on:click.prevent="$dispatch('bowl-show-played')"
                                class="focus-ring -me-2 flex min-h-11 shrink-0 items-center gap-1 rounded px-2 text-sm font-medium text-zinc-600 hover:text-zinc-900 dark:text-zinc-300 dark:hover:text-zinc-100"
                                data-bowl-jump
                            >
                                @if ($zones['live'] > 0)
                                    <span class="flex items-center gap-1 text-red-600 dark:text-red-400">
                                        <x-live-dot />
                                        {{ $zones['live'] }} live
                                    </span>
                                @else
                                    Played {{ $zones['playedCount'] }}
                                @endif
                                <flux:icon name="chevron-down" variant="micro" class="text-zinc-500 dark:text-zinc-400" />
                            </a>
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
            </div>
        @endguest
    @endif
</div>
