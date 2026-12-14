<?php

use App\Livewire\Concerns\PlaysBowl;
use App\Livewire\Concerns\ReadsBowlStandings;
use App\Livewire\Concerns\StartsBowlGroup;
use App\Models\Group;
use App\Support\BowlBoard;
use App\Support\Voice;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * THE STANDINGS TAB while the bowl pick'em is open — /bowls/standings
 * (bowl-season-refresh.md). EVERY CONTEST THE READER IS IN IS A BOARD ON THE
 * PAGE, one under the other: the Stocking Stuffer Bowl Challenge, then each of
 * their private groups, then one row to start another. There is nothing to
 * switch between. It had a menu naming one at a time, and nobody could be
 * expected to find it (founder, 2026-12-13).
 *
 * TWO KINDS, NEVER MISTAKEN FOR EACH OTHER. The Challenge's board is gold,
 * with the prize on it; a private group's wears its own name and "no prize".
 * The regular season's groups are archived while the bowl is open and are
 * offered nowhere.
 *
 * A BOARD IS SHORT until it is asked to be long: the top five and the reader's
 * own row, so a full Challenge never pushes a group off the phone.
 *
 * WHO COUNTS is BowlBoard's and Bowl::entryCounts()'s answer. This screen
 * decides nothing: ReadsBowlStandings shapes the rows, for these boards and
 * for Home's top three, and never reads an entry, a verified column or a
 * window's length.
 *
 * BEFORE THE FIRST FINAL there is no order to print — everybody is level on
 * nothing, and "1st of 24" is not a place — so a board lists who is in and how
 * many picks each has made, and the bar says when the first game kicks off.
 *
 * A GUEST reads the Challenge's board and gets one button, to the door.
 * Nobody's pick is here for anybody (PlaysBowl), only how many.
 */
new class extends Component
{
    use PlaysBowl, ReadsBowlStandings, StartsBowlGroup;

    /** Everybody in the house, rather than one Bowl Group. */
    public const OVERALL = 'overall';

    /** How many rows a board opens with, before the reader's own. */
    public const SHOWN = 5;

    /** Whose board comes first: everybody's, or the code of one of the reader's own Bowl Groups. */
    #[Url(as: 'group', except: self::OVERALL)]
    public string $scope = self::OVERALL;

    /**
     * The boards asked to show every row, by code. Only showAll() writes it.
     *
     * @var list<string>
     */
    #[Locked]
    public array $full = [];

    public function mount(): void
    {
        if ($this->available && auth()->check()) {
            $this->seat();
        }

        // #[Url] hydrates without firing updatedScope().
        $this->scope = $this->normalizedScope($this->scope);

        $this->describe();
    }

    public function updatedScope(string $value): void
    {
        $this->scope = $this->normalizedScope($value);
    }

    public function showAll(string $board): void
    {
        if ($this->boards->contains('key', $board)) {
            $this->full = array_values(array_unique([...$this->full, $board]));

            unset($this->boards);
        }
    }

    /** One of the reader's own groups, or everybody: never a group they are not in. */
    private function normalizedScope(string $scope): string
    {
        $code = Str::upper(trim($scope));

        return $this->myGroups->contains('code', $code) ? $code : self::OVERALL;
    }

    /**
     * Everything on the page, in order: the Challenge and then the reader's
     * groups by name, with the one the address names moved to the top.
     *
     * @return Collection<int, array{key: string, group: ?Group, rows: Collection, total: int, more: int, place: ?string, unpicked: Collection}>
     */
    #[Computed]
    public function boards(): Collection
    {
        return collect([null, ...$this->myGroups])
            ->map(fn (?Group $group) => $this->board($group))
            ->sortBy(fn (array $board) => $board['key'] === $this->scope ? 0 : 1)
            ->values();
    }

    private function board(?Group $group): array
    {
        $key = $group === null ? self::OVERALL : $group->code;
        $rows = $group === null ? $this->standings : $this->standingsFor($group);
        $place = $this->placeOn($rows);
        $total = $rows->count();

        // Nobody is in any order yet, so the reader is the easiest to find.
        if (! $this->started) {
            $rows = $rows->sortByDesc('mine')->values();
        }

        // One row is never hidden behind a button as tall as it is.
        if ($total > self::SHOWN + 1 && ! in_array($key, $this->full, true)) {
            $rows = $rows->filter(fn (array $row, int $index) => $index < self::SHOWN || $row['mine']);
        }

        return [
            'key' => $key,
            'group' => $group,
            'rows' => $rows,
            'total' => $total,
            'more' => $total - $rows->count(),
            'place' => $place,
            'unpicked' => collect($group === null || $this->slate === null ? [] : BowlBoard::unpicked($this->slate, $group))
                ->map(fn (array $member) => $member['id'] === auth()->id() ? 'You' : $member['name'])
                ->sortByDesc(fn (string $name) => $name === 'You')
                ->values(),
        ];
    }
}; ?>

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" @if ($this->polls) wire:poll.30s.visible @endif data-bowl-standings>
    <h1 class="sr-only">Bowl Pick'em standings</h1>

    @if (! $this->available || $this->slate === null)
        {{-- The same plain line /bowls gives, and nothing behind it. --}}
        <x-bowl-hero title="Bowl Pick'em" data-bowl-closed>
            {{ Voice::line('bowl.closed') }}
        </x-bowl-hero>
    @else
        <x-bowl-bar title="Standings">
            @if (! $this->started && $this->kickoffFact !== null)
                <p class="tabular text-xs font-semibold whitespace-nowrap" data-bowl-kickoff>{{ $this->kickoffFact }}</p>
            @endif
        </x-bowl-bar>

        @if (session('status'))
            <p class="text-sm font-medium text-green-700 dark:text-green-400">{{ session('status') }}</p>
        @endif

        @auth
            {{-- An unconfirmed reader is marked on the boards, or missing
                 from them: this is the band that says why. --}}
            @include('partials.bowl-confirm')
        @endauth

        {{-- No picks, no row: the one thing that puts a reader on a board. --}}
        @if (auth()->guest() || ($this->counts && $this->myPicks->isEmpty()))
            <flux:button :href="route('bowl')" wire:navigate variant="primary" class="min-h-12 w-full text-base" data-bowl-join>
                Make your picks
            </flux:button>
        @endif

        @unless ($this->started || $this->standings->isEmpty())
            <p class="text-sm text-zinc-500 dark:text-zinc-400" data-bowl-standings-waiting>{{ Voice::line('bowl.standings.waiting') }}</p>
        @endunless

        @foreach ($this->boards as $board)
            @include('partials.bowl-board', [...$board, 'started' => $this->started, 'lead' => $board['key'] === $this->scope])
        @endforeach

        @auth
            <div id="bowl-start" class="scroll-mt-[calc(var(--chrome-offset)+1rem)]">
                @include('partials.bowl-start', ['pitch' => Voice::line('bowl.groups.start'), 'folded' => true])
            </div>
        @endauth
    @endif
</div>
