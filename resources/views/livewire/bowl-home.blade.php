<?php

use App\Actions\MakeBowlPick;
use App\Livewire\Concerns\GuessesTitleTotal;
use App\Livewire\Concerns\OpensBowlDoor;
use App\Livewire\Concerns\PlaysBowl;
use App\Livewire\Concerns\ReadsBowlStandings;
use App\Livewire\Concerns\StartsBowlGroup;
use App\Models\Pick;
use App\Models\SlateGame;
use App\Support\Bowl;
use App\Support\Placing;
use App\Support\Voice;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * HOME WHILE THE BOWL PICK'EM IS OPEN (bowl-season-refresh.md, checkpoint 3),
 * mounted by livewire/home in place of everything it renders the rest of the
 * year. Signed in: where you stand with the slate and ONE thing to do about
 * it, the next games, the top of the standings, your own people, and a quiet
 * way out to the rest of the app. A guest gets the pitch and the door.
 *
 * READING HOME SEATS NOBODY. Home is the app's front door, and a seat starts
 * a confirmation window, so unlike /bowls this screen takes no seat on
 * arrival: the first pick from here does.
 */
new class extends Component
{
    use GuessesTitleTotal, OpensBowlDoor, ReadsBowlStandings, StartsBowlGroup;
    use PlaysBowl { pick as private savePick; }

    /** How many games Home offers, and how many rows of the standings. */
    private const UP_NEXT = 3;

    private const TOP = 3;

    /**
     * The slate games under Up next, chosen when the screen opened and held
     * for the visit. A pick, a kickoff or a final never changes which games
     * these are, so no card moves under the thumb that tapped it.
     *
     * @var list<int>
     */
    #[Locked]
    public array $upNextIds = [];

    public function mount(): void
    {
        $this->describe();

        $this->upNextIds = $this->chooseUpNext();
    }

    /** Through the door and back here, already signed in. */
    protected function here(): string
    {
        return route('home', absolute: false);
    }

    public function pick(int $slateGameId, int $teamId, MakeBowlPick $action): void
    {
        if ($this->available && auth()->check() && $this->mySeat === null) {
            $this->seat();
        }

        $this->savePick($slateGameId, $teamId, $action);

        unset($this->standings, $this->started, $this->tally, $this->top);
    }

    /** A tap saves for an entry that counts, and for a reader whose first tap takes the seat. */
    #[Computed]
    public function canPick(): bool
    {
        return auth()->check() && ($this->counts || $this->mySeat === null);
    }

    /**
     * Games on now first, then the ones the reader has still to pick, then
     * the ones they have: somebody who is done sees what is coming. A game
     * without both teams is never offered, and one with no kickoff is last.
     *
     * @return list<int>
     */
    private function chooseUpNext(): array
    {
        $picks = $this->myPicks;

        return ($this->slate?->games ?? collect())
            ->filter(fn (SlateGame $slateGame) => $slateGame->game->isInProgress()
                || (! $slateGame->game->hasKickedOff() && $this->teamsKnown($slateGame)))
            ->sortBy(fn (SlateGame $slateGame) => [
                match (true) {
                    $slateGame->game->isInProgress() => 0,
                    ! $picks->has($slateGame->id) => 1,
                    default => 2,
                },
                $slateGame->game->kickoff_at === null ? 1 : 0,
                $slateGame->game->kickoff_at?->getTimestamp() ?? 0,
                $slateGame->position,
            ])
            ->take(self::UP_NEXT)
            ->pluck('id')
            ->values()
            ->all();
    }

    /** @return Collection<int, SlateGame> in the order chosen at mount */
    #[Computed]
    public function upNext(): Collection
    {
        $games = ($this->slate?->games ?? collect())->keyBy('id');

        return collect($this->upNextIds)->map(fn (int $id) => $games->get($id))->filter()->values();
    }

    private function teamsKnown(SlateGame $slateGame): bool
    {
        return $slateGame->game->home_team_id !== null && $slateGame->game->away_team_id !== null;
    }

    /**
     * The counts the headline is made of. `open` is the games that can be
     * picked right now and `lit` the reader's picks among them: the same two
     * numbers the pick list counts.
     *
     * `waiting` is the games that join them once both teams are known.
     *
     * @return array{waiting: int, open: int, lit: int, live: int, next: ?CarbonInterface, kicked: bool}
     */
    #[Computed]
    public function tally(): array
    {
        $games = $this->slate?->games ?? collect();
        [$kicked, $upcoming] = $games->partition(fn (SlateGame $slateGame) => $slateGame->game->hasKickedOff());
        $open = $upcoming->filter($this->teamsKnown(...));

        return [
            'waiting' => $upcoming->count() - $open->count(),
            'open' => $open->count(),
            'lit' => $open->filter(fn (SlateGame $slateGame) => $this->myPicks->has($slateGame->id))->count(),
            'live' => $games->filter(fn (SlateGame $slateGame) => $slateGame->game->isInProgress())->count(),
            'next' => $upcoming->map(fn (SlateGame $slateGame) => $slateGame->game->kickoff_at)
                ->filter()
                ->sortBy(fn (CarbonInterface $kickoff) => $kickoff->getTimestamp())
                ->first(),
            'kicked' => $kicked->isNotEmpty(),
        ];
    }

    /**
     * "11-3. 3rd of 24.": the reader's own row, said as a record. Null until
     * one of their picks is graded, or when the standings do not list them.
     * The place is left off in a field of one.
     */
    #[Computed]
    public function record(): ?string
    {
        $rows = $this->standings;
        $mine = $rows->firstWhere('mine', true);

        if ($mine === null || $mine['played'] === 0) {
            return null;
        }

        // A push is graded and is neither a win nor a loss. Both counts come
        // off the reader's own picks: the row may be 30 seconds old, and half
        // of a record from each would be a record nobody had.
        $lost = $this->myPicks->where('result', Pick::LOSS)->count();
        $won = $this->myPicks->where('result', Pick::WIN)->count();
        $line = $won.'-'.$lost.'.';

        return $rows->count() < 2 ? $line : $line.' '.Placing::label([
            'place' => $mine['rank'],
            'field' => $rows->count(),
            'tied' => $rows->where('rank', $mine['rank'])->count() > 1,
        ]).'.';
    }

    /**
     * THE ONE STATE the top of the page is in, and the one button it earns.
     * Games on now outrank everything, then a record, then the count.
     *
     * @return array{state: string, line: string, under: ?string, button: string, href: string}
     */
    #[Computed]
    public function headline(): array
    {
        ['open' => $open, 'lit' => $lit, 'live' => $live] = $this->tally;

        $state = match (true) {
            $live > 0 => 'live',
            // Every pick in and one question left: the title game's total.
            $lit >= $open && $this->owesGuess => 'guess',
            // Nothing to pick, or nothing left to: the record is the news.
            $open === 0, $this->record !== null && $lit >= $open => 'idle',
            $this->record !== null => 'results',
            $lit === 0 => 'none',
            $lit >= $open => 'all',
            default => 'some',
        };

        $line = Voice::line("bowl.home.{$state}", match ($state) {
            'live' => ['games' => $live.' '.Str::plural('game', $live)],
            'none' => ['games' => $open.' '.Str::plural('game', $open)],
            'some' => ['lit' => (string) $lit, 'left' => (string) ($open - $lit)],
            'all' => ['all' => $open === 1 ? 'The one open game is' : "All {$open}"],
            default => ['standing' => $this->record ?? ($this->myPicks->isEmpty() ? 'No picks in.' : 'No results yet.')],
        });

        [$button, $href] = match ($state) {
            'none' => ['Make your picks', route('bowl')],
            'some' => ['Keep picking', route('bowl').'#next'],
            'all' => ['Invite your people', '#bowl-people'],
            'live' => ['Follow along', route('bowl')],
            'results' => ['Pick the next games', route('bowl').'#next'],
            'guess' => ['Guess the tiebreaker', route('bowl').'#bowl-guess'],
            'idle' => ['See the standings', route('bowl.standings')],
        };

        return ['state' => $state, 'line' => $line, 'under' => $this->under($state), 'button' => $button, 'href' => $href];
    }

    /**
     * The one line under it, all fact: the pick count where the headline does
     * not say it (the string of lights always has its words beside it), and
     * the next kickoff. Where the headline counts the games, it also says how
     * many more are waiting on their teams: the slate holds 44 and only 37 can
     * be picked, and one page never prints both totals unexplained. A tap
     * never changes that number. Null when there is nothing to say.
     */
    private function under(string $state): ?string
    {
        ['open' => $open, 'lit' => $lit, 'next' => $next, 'kicked' => $kicked, 'waiting' => $waiting] = $this->tally;

        $facts = array_filter([
            in_array($state, ['live', 'results', 'guess', 'idle'], true) && $open > 0 ? "{$lit} of {$open} picked" : null,
            $next === null ? null : ($kicked ? 'Next' : 'First').' kickoff '.$this->when($next),
            in_array($state, ['none', 'some', 'all'], true) && $waiting > 0 ? "{$waiting} more TBD" : null,
        ]);

        return $facts === [] ? null : implode(' · ', $facts);
    }

    /** "Friday, 11:00am ET" inside a week, "Thu, Jan 14, 7:30pm ET" past it. */
    private function when(CarbonInterface $kickoff): string
    {
        $timezone = config('cfb.timezone');
        $local = $kickoff->timezone($timezone);
        $days = (int) now($timezone)->startOfDay()->diffInDays($local->copy()->startOfDay());

        return match (true) {
            $days === 0 => 'today',
            $days === 1 => 'tomorrow',
            $days < 7 => $local->format('l'),
            default => $local->format('D, M j'),
        }.', '.$local->format('g:ia').' ET';
    }

    /**
     * The top three, and the reader's own row under them when it is not one.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, confirmed: bool, mine: bool}>
     */
    #[Computed]
    public function top(): Collection
    {
        return $this->standings
            ->filter(fn (array $row, int $index) => $index < self::TOP || $row['mine'])
            ->values();
    }
}; ?>

@php
    $engine = $this->slate?->contest->mode->engine($this->slate->contest->settings);
@endphp

{{-- `relative`: the phone's search button is laid over the top corner of the
     scene from outside it, because the panel it opens is `fixed` and the
     scene is its own stacking context. --}}
<div class="relative flex flex-col gap-5 md:mx-auto md:w-full md:max-w-2xl lg:max-w-4xl" @if ($this->polls) wire:poll.30s.visible @endif data-bowl-home>
    <h1 class="sr-only">Bowl Pick'em</h1>

    @if ($this->slate === null)
        {{-- Open with nothing built yet: the same plain line /bowls gives. --}}
        <x-bowl-scene size="strip" data-bowl-closed>
            <p class="text-3xl leading-tight font-extrabold tracking-tight" aria-hidden="true">Bowl Pick'em</p>
            <p class="pt-1.5 text-sm text-zinc-300">{{ Voice::line('bowl.closed') }}</p>
        </x-bowl-scene>
    @elseif (auth()->guest())
        {{-- A GUEST: what this is, then the door, its button on a phone's
             first screen. The only sign-up on the page. --}}
        <x-bowl-scene size="strip" :lights="$this->lights">
            <p class="text-3xl leading-tight font-extrabold tracking-tight md:text-4xl" aria-hidden="true">Bowl Pick'em</p>
            <p class="pt-1.5 text-sm text-zinc-300">{{ Voice::line('bowl.pitch') }}</p>
        </x-bowl-scene>

        <x-bowl-challenge />

        @include('partials.bowl-door')
    @endif

    @if ($this->slate !== null)
        @auth
            {{-- The headline keeps two lines of room whatever it says, so a
                 pick that changes it never moves the cards below. --}}
            <x-bowl-scene :lights="$this->lights" sticky>
                <div class="flex min-h-[4.25rem] flex-col justify-end md:min-h-0" data-bowl-headline="{{ $this->headline['state'] }}">
                    <p class="text-3xl leading-[1.1] font-extrabold tracking-tight text-balance md:text-[2.5rem]">{{ $this->headline['line'] }}</p>
                </div>

                @if ($this->headline['under'] !== null)
                    <p class="tabular pt-1.5 text-sm text-zinc-300" data-bowl-under>{{ $this->headline['under'] }}</p>
                @endif
            </x-bowl-scene>
        @endauth

        <div class="flex flex-col gap-6 lg:grid lg:grid-cols-[minmax(0,3fr)_minmax(0,2fr)] lg:items-start">
            <div class="flex min-w-0 flex-col gap-4">
                @auth
                    {{-- A hash has to be a real page load, or the browser's own jump. --}}
                    <flux:button :href="$this->headline['href']" :wire:navigate="! str_contains($this->headline['href'], '#')" variant="primary" class="min-h-12 w-full text-base" data-bowl-action>
                        {{ $this->headline['button'] }}
                    </flux:button>

                    <x-bowl-challenge :href="route('bowl.challenge')" />

                    @include('partials.bowl-verified')

                    @if ($this->mySeat !== null)
                        @include('partials.bowl-confirm')
                    @endif
                @endauth

                @if ($this->upNext->isNotEmpty())
                    <section class="flex flex-col gap-2" data-bowl-up-next>
                        <div class="flex items-baseline justify-between gap-3">
                            <h2 class="text-base font-bold">Up next</h2>
                            <flux:link :href="route('bowl')" wire:navigate variant="subtle" class="relative text-sm font-medium after:absolute after:-inset-3" data-bowl-all>See every game</flux:link>
                        </div>

                        @foreach ($this->upNext as $slateGame)
                            <x-bowl-card
                                wire:key="bowl-home-card-{{ $slateGame->id }}"
                                :slate-game="$slateGame"
                                :pick="$this->myPicks->get($slateGame->id)"
                                :interactive="$this->canPick"
                                :points="$engine->pointsFor($slateGame)"
                                :bonus="$slateGame->tier === App\Services\Contests\BowlMode::UNDERCARD_TIER ? App\Services\Contests\BowlMode::UPSET_BONUS : null"
                                :refusal="isset($this->refusals[$slateGame->id]) ? Voice::line($this->refusals[$slateGame->id]) : null"
                                when="date"
                            />
                        @endforeach
                    </section>
                @else
                    <flux:link :href="route('bowl')" wire:navigate class="text-sm font-medium" data-bowl-all>See every game</flux:link>
                @endif
            </div>

            @auth
                <div class="flex min-w-0 flex-col gap-6">
                    <section class="flex flex-col gap-2" data-bowl-home-standings>
                        <div class="flex items-baseline justify-between gap-3">
                            <h2 class="text-base font-bold">{{ Bowl::CHALLENGE }}</h2>
                            <flux:link :href="route('bowl.challenge')" wire:navigate variant="subtle" class="relative shrink-0 text-sm font-medium whitespace-nowrap after:absolute after:-inset-3">See all</flux:link>
                        </div>

                        @if ($this->standings->isEmpty())
                            <p class="rounded-xl border border-zinc-200 p-4 text-sm text-zinc-600 dark:border-zinc-700 dark:text-zinc-300">{{ Voice::line('bowl.standings.empty') }}</p>
                        @elseif (! $this->started)
                            {{-- Everybody is level on nothing, so there is no top
                                 three to print. --}}
                            <div class="flex flex-col gap-1 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" data-bowl-standings-waiting>
                                <p class="tabular text-sm font-bold text-balance">{{ implode(' · ', $this->waitingFacts) }}</p>
                                <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('bowl.standings.waiting') }}</p>
                            </div>
                        @else
                            <ol class="flex flex-col divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800/60 dark:border-zinc-800 dark:bg-zinc-900">
                                @foreach ($this->top as $row)
                                    @include('partials.bowl-row', ['row' => $row, 'started' => true])
                                @endforeach
                            </ol>
                        @endif
                    </section>

                    {{-- YOUR GROUPS, under a heading of their own so nobody takes
                         them for the Challenge above: the link for the group
                         they have and the way to another, or the way to start
                         one. "Invite your people" lands here. --}}
                    <section id="bowl-people" class="flex scroll-mt-[calc(var(--chrome-offset)+1rem)] flex-col gap-3" data-bowl-people>
                        <div class="flex flex-col gap-1">
                            <div class="flex items-baseline justify-between gap-3">
                                <h2 class="text-base font-bold">Your private groups</h2>

                                @if ($this->myGroups->isNotEmpty())
                                    {{-- A hash has to be a real page load. --}}
                                    <flux:link :href="route('bowl.standings').'#bowl-start'" variant="subtle" class="relative text-sm font-medium after:absolute after:-inset-3" data-bowl-another>Start another</flux:link>
                                @endif
                            </div>
                            <p class="text-sm text-zinc-500 dark:text-zinc-400" data-bowl-same-picks>{{ Voice::line('bowl.groups.same', Bowl::challenge()) }}</p>
                        </div>

                        @forelse ($this->myGroups as $group)
                            @include('partials.bowl-group-invite', ['group' => $group, 'open' => $this->myGroups->count() === 1])
                        @empty
                            @include('partials.bowl-start', ['pitch' => Voice::line('bowl.home.groups')])
                        @endforelse
                    </section>
                </div>
            @endauth
        </div>
    @endif

    {{-- The rest of the app, said once and quietly: League has no tab while
         the bowl pick'em is open. --}}
    <nav aria-label="More" class="flex flex-wrap items-center justify-center gap-x-6 border-t border-zinc-200 pt-2 dark:border-zinc-800" data-bowl-more>
        @foreach ([['news', 'News'], ['teams', 'Teams'], ['stats', 'League stats']] as [$route, $label])
            <a href="{{ route($route) }}" wire:navigate class="focus-ring flex min-h-11 items-center rounded px-1 text-sm font-medium text-zinc-500 hover:text-zinc-900 dark:text-zinc-400 dark:hover:text-zinc-100">{{ $label }}</a>
        @endforeach
    </nav>

    {{-- After the scene, so it paints over it. Phones only: from `sm` the
         header's palette is the search. --}}
    <livewire:search-panel :compact="true" />
</div>
