<?php

use App\Livewire\Concerns\PlaysBowl;
use App\Livewire\Concerns\ReadsBowlStandings;
use App\Livewire\Concerns\StartsBowlGroup;
use App\Models\Group;
use App\Support\Bowl;
use App\Support\Seats;
use App\Support\Voice;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * THE STANDINGS TAB while the bowl pick'em is open — /bowl/standings
 * (bowl-season-refresh.md, checkpoint 2). Top to bottom: where the reader
 * stands, whose standings these are, the table, the way to play your own
 * people, and the regular season's groups.
 *
 * WHO COUNTS is BowlBoard's and Bowl::entryCounts()'s answer. This screen
 * decides nothing: ReadsBowlStandings shapes the rows, for this table and for
 * Home's top three, and never reads an entry, a verified column or a window's
 * length.
 *
 * BEFORE THE FIRST FINAL there is no order to print — everybody is level on
 * nothing, and "1st of 24" is not a place — so it says how many are in and
 * when the first game kicks off, over the list of who they are.
 *
 * A GUEST reads the same table and gets one button, to the door. Nobody's
 * pick is here for anybody (PlaysBowl).
 */
new class extends Component
{
    use PlaysBowl, ReadsBowlStandings, StartsBowlGroup;

    /** Everybody in the house, rather than one Bowl Group. */
    public const OVERALL = 'overall';

    /** Whose standings: everybody's, or the code of one of the reader's own Bowl Groups. */
    #[Url(as: 'group', except: self::OVERALL)]
    public string $scope = self::OVERALL;

    public function mount(): void
    {
        if ($this->available && auth()->check()) {
            $this->seat();
        }

        // #[Url] hydrates without firing updatedScope().
        $this->scope = $this->normalizedScope($this->scope);
    }

    public function updatedScope(string $value): void
    {
        $this->scope = $this->normalizedScope($value);
    }

    /** One of the reader's own groups, or everybody: never a group they are not in. */
    private function normalizedScope(string $scope): string
    {
        $code = Str::upper(trim($scope));

        return $this->myGroups->contains('code', $code) ? $code : self::OVERALL;
    }

    /** The Bowl Group whose standings are showing, or null for everybody. */
    #[Computed]
    public function standingsGroup(): ?Group
    {
        return $this->scope === self::OVERALL ? null : $this->myGroups->firstWhere('code', $this->scope);
    }

    /**
     * The reader's REGULAR-SEASON groups, one row each at the foot
     * (bowl-pickem.md, slice 9). While the bowl pick'em is open My Picks
     * redirects to the bowl, so these rows are the one tap that still
     * reaches a weekly clubhouse and its final standings.
     *
     * Read through Seats, the same read the group switcher stands on, so
     * the two can never list a different set; a lobby is never on it.
     * Empty for a guest, and empty while the bowl pick'em is closed: an
     * admin rehearsing before the opening has My Picks itself.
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
}; ?>

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" @if ($this->polls) wire:poll.30s.visible @endif data-bowl-standings>
    <h1 class="sr-only">Bowl Pick'em standings</h1>

    @if (! $this->available || $this->slate === null)
        {{-- The same plain line /bowl gives, and nothing behind it. --}}
        <x-bowl-hero title="Bowl Pick'em" data-bowl-closed>
            {{ Voice::line('bowl.closed') }}
        </x-bowl-hero>
    @else
        <x-bowl-bar title="Standings">
            @if ($this->myStanding !== null)
                <x-you-strip variant="line" :stats="$this->myStanding" data-bowl-you />
            @endif
        </x-bowl-bar>

        @if (session('status'))
            <p class="text-sm font-medium text-green-700 dark:text-green-400">{{ session('status') }}</p>
        @endif

        @auth
            {{-- An unconfirmed reader is marked in the table, or missing
                 from it: this is the band that says why. --}}
            @include('partials.bowl-confirm')
        @else
            <flux:button :href="route('bowl')" wire:navigate variant="primary" class="min-h-12 w-full text-base" data-bowl-join>
                Make your picks
            </flux:button>
        @endauth

        @if ($this->myGroups->isNotEmpty())
            <x-filter-menu
                :items="[
                    ['value' => 'overall', 'label' => 'Everybody'],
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
            @unless ($this->started)
                <div class="flex flex-col gap-1" data-bowl-standings-waiting>
                    <p class="tabular text-sm font-bold">{{ implode(' · ', $this->waitingFacts) }}</p>
                    <p class="text-sm text-zinc-500 dark:text-zinc-400">{{ Voice::line('bowl.standings.waiting') }}</p>
                </div>
            @endunless

            <ol class="flex flex-col divide-y divide-zinc-100 overflow-hidden rounded-xl border border-zinc-200 bg-white dark:divide-zinc-800/60 dark:border-zinc-800 dark:bg-zinc-900">
                @if ($this->started)
                    <li class="flex items-center gap-3 px-3 py-1.5 text-micro font-semibold tracking-wide text-zinc-500 uppercase" aria-hidden="true">
                        <span class="w-6 shrink-0">#</span>
                        <span class="min-w-0 flex-1">Player</span>
                        <span class="w-16 shrink-0 text-right">Correct</span>
                        <span class="w-10 shrink-0 text-right">Pts</span>
                    </li>
                @endif

                @foreach ($this->standings as $row)
                    @include('partials.bowl-row', ['row' => $row, 'started' => $this->started])
                @endforeach
            </ol>
        @endif

        @auth
            @if ($this->standingsGroup !== null)
                @include('partials.bowl-group-invite', ['group' => $this->standingsGroup, 'open' => true])
            @else
                @include('partials.bowl-start', ['pitch' => Voice::line('bowl.groups.start')])
            @endif

            {{-- THE REGULAR SEASON, one tap away. My Picks sends everybody to
                 the bowl while it is open, so this is the door back to a
                 weekly group: its final standings, its played slates and its
                 thread. A dashed row because it goes ELSEWHERE. --}}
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
        @endauth
    @endif
</div>
