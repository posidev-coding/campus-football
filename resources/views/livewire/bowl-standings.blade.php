<?php

use App\Actions\CreateBowlGroup;
use App\Exceptions\BowlNotOpen;
use App\Livewire\Concerns\PlaysBowl;
use App\Models\Group;
use App\Models\SlateGame;
use App\Models\User;
use App\Support\Bowl;
use App\Support\BowlBoard;
use App\Support\Placing;
use App\Support\Seats;
use App\Support\Voice;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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
 * formats rows and decides nothing: it never reads an entry, a verified
 * column or a window's length.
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
    use PlaysBowl;

    /** Everybody in the house, rather than one Bowl Group. */
    public const OVERALL = 'overall';

    /** Whose standings: everybody's, or the code of one of the reader's own Bowl Groups. */
    #[Url(as: 'group', except: self::OVERALL)]
    public string $scope = self::OVERALL;

    public string $groupName = '';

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
     * The standings rows, straight from BowlBoard: it decides who is listed,
     * in what order and who is marked unconfirmed. This only shapes a row
     * for the page — "You", or a first name and last initial.
     *
     * @return Collection<int, array{id: int, name: string, rank: int, points: int, correct: int, played: int, confirmed: bool, mine: bool}>
     */
    #[Computed]
    public function standings(): Collection
    {
        if (! $this->available || $this->slate === null) {
            return collect();
        }

        $me = auth()->id();

        return BowlBoard::rows($this->slate, $this->standingsGroup)->map(fn (array $row) => [
            'id' => $row['user']->id,
            'name' => $row['user']->id === $me ? 'You' : $this->shortName($row['user']),
            'rank' => $row['rank'],
            'points' => $row['points'],
            'correct' => $row['correct'],
            'played' => $row['played'],
            'confirmed' => $row['confirmed'],
            'mine' => $row['user']->id === $me,
        ]);
    }

    /** Has anything been decided yet? A final on the slate, or a graded pick on the table. */
    #[Computed]
    public function started(): bool
    {
        return $this->standings->contains(fn (array $row) => $row['played'] > 0)
            || ($this->slate?->games ?? collect())->contains(fn (SlateGame $slateGame) => (bool) $slateGame->game->completed);
    }

    /**
     * What can be stated before the first final: how many are in, and when
     * the first game kicks off, in Eastern time. A slate with no kickoff at
     * all states no time rather than a made-up one.
     *
     * @return list<string>
     */
    #[Computed]
    public function waitingFacts(): array
    {
        $in = $this->standings->count();
        $games = ($this->slate?->games ?? collect())->map(fn (SlateGame $slateGame) => $slateGame->game);
        $first = $games->pluck('kickoff_at')->filter()->sortBy(fn ($kickoff) => $kickoff->getTimestamp())->first();

        return array_values(array_filter([
            $in.' '.Str::plural('player', $in).' in',
            match (true) {
                $games->contains(fn ($game) => $game->hasKickedOff()) => 'First game under way',
                $first !== null => 'First kickoff '.$first->timezone(config('cfb.timezone'))->format('D, M j \a\t g:ia').' ET',
                default => null,
            },
        ]));
    }

    /**
     * The reader's own row as the line in the bar: BowlBoard's rank said the
     * way the clubhouse says a place ("T-2nd of 9"), and the row's own
     * numbers. Nothing is worked out here; a shared rank is one another row
     * holds.
     *
     * Null when the reader is not listed, before anything is decided, and in
     * a field of one: "1st of 1" is a trophy for turning up.
     *
     * @return list<array{label: string, value: string}>|null
     */
    #[Computed]
    public function myStanding(): ?array
    {
        $rows = $this->standings;
        $mine = $rows->firstWhere('mine', true);

        if ($mine === null || $rows->count() < 2 || ! $this->started) {
            return null;
        }

        return [
            ['label' => 'Place', 'value' => Placing::label([
                'place' => $mine['rank'],
                'field' => $rows->count(),
                'tied' => $rows->where('rank', $mine['rank'])->count() > 1,
            ])],
            ['label' => 'Correct', 'value' => $mine['correct'].' of '.$mine['played']],
            ['label' => 'Points', 'value' => $mine['points'].' pts'],
        ];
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

    /** "Pat S." — first name and last initial. A handle is never required here. */
    private function shortName(User $user): string
    {
        $initial = Str::upper(mb_substr(trim((string) $user->last_name), 0, 1));

        return trim($user->first_name.' '.($initial === '' ? '' : $initial.'.'));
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

        // The new group's standings, where its link is.
        $this->redirectRoute('bowl.standings', ['group' => $group->code], navigate: true);
    }
}; ?>

<div class="flex flex-col gap-4 md:mx-auto md:w-full md:max-w-2xl" data-bowl-standings>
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
                    <li
                        wire:key="bowl-row-{{ $row['id'] }}"
                        data-bowl-row="{{ $row['id'] }}"
                        @if ($row['mine']) data-bowl-me @endif
                        @class([
                            'flex items-center gap-3 px-3 py-2.5',
                            // The viewer blue, and a bar on the edge of the row: an
                            // inset shadow, so it takes no room and moves nothing.
                            'bg-blue-50 shadow-[inset_3px_0_0_var(--color-blue-600)] dark:bg-blue-950/40 dark:shadow-[inset_3px_0_0_var(--color-blue-400)]' => $row['mine'],
                        ])
                    >
                        {{-- zinc-500 is 4.8:1 on a white row and 4.4 on the
                             reader's tinted one, so there it steps down one. --}}
                        @if ($this->started)
                            <span @class(['tabular w-6 shrink-0 text-sm', 'text-zinc-500' => ! $row['mine'], 'text-zinc-600 dark:text-zinc-300' => $row['mine']])>{{ $row['rank'] }}</span>
                        @endif

                        <span class="flex min-w-0 flex-1 items-center gap-2">
                            <span @class(['min-w-0 truncate text-sm', 'font-bold' => $row['mine'], 'font-medium' => ! $row['mine']])>{{ $row['name'] }}</span>

                            @unless ($row['confirmed'])
                                {{-- Inside its window: listed, and marked. --}}
                                <span class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-micro font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300" data-bowl-unconfirmed>Unconfirmed</span>
                            @endunless
                        </span>

                        @if ($this->started)
                            <span @class(['tabular w-16 shrink-0 text-right text-micro', 'text-zinc-500' => ! $row['mine'], 'text-zinc-600 dark:text-zinc-300' => $row['mine']])>
                                {{ $row['correct'] }} of {{ $row['played'] }}<span class="sr-only"> correct</span>
                            </span>
                            <span class="tabular w-10 shrink-0 text-right text-sm font-semibold">
                                {{ $row['points'] }}<span class="sr-only"> points</span>
                            </span>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif

        @auth
            @if ($this->standingsGroup !== null)
                {{-- The group's name IS the row over its link, open: a group
                     is only worth having with people in it.

                     No templates: InviteTemplates is the weekly pitch (the
                     spread, a weekly deadline) and says nothing true about
                     a Bowl Group. Link, share sheet, code and QR only. The
                     key remounts it per group, because the link is in its
                     Alpine scope and a morph would keep the last one's. --}}
                <div wire:key="bowl-group-{{ $this->standingsGroup->id }}" data-bowl-group="{{ $this->standingsGroup->code }}">
                    <x-invite-panel
                        :url="route('bowl.group', ['code' => $this->standingsGroup->code])"
                        :code="$this->standingsGroup->code"
                        :title="$this->standingsGroup->name"
                        :heading="$this->standingsGroup->name"
                        :hint="Voice::line('bowl.groups.invite')"
                        :share-text="Voice::line('bowl.pitch_group', ['group' => $this->standingsGroup->name])"
                        :open="true"
                        :templates="[]"
                    />
                </div>
            @else
                <form wire:submit="createGroup" wire:key="bowl-start" class="flex flex-col gap-3 rounded-2xl bg-zinc-900 p-4 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset" data-bowl-start>
                    <div class="flex flex-col gap-1">
                        <h2 class="text-base leading-tight font-bold">Play your own people</h2>
                        <p class="text-sm text-zinc-300" data-bowl-start-pitch>{{ Voice::line('bowl.groups.start') }}</p>
                    </div>

                    <flux:input wire:model="groupName" aria-label="Group name" placeholder="Group name" maxlength="{{ CreateBowlGroup::MAX_NAME }}" required class:input="min-h-11" />

                    @error('groupName')
                        <p class="text-sm font-medium" role="alert">{{ $message }}</p>
                    @enderror

                    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createGroup" class="min-h-11 w-full text-base">
                        Start a group
                    </flux:button>
                </form>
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
