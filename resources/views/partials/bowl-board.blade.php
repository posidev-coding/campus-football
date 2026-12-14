{{--
    ONE CONTEST'S STANDINGS, as one card: what it is, who is on it, and for a
    private group the way to bring somebody in. The Standings tab stacks one of
    these for everything the reader is in.

    The Challenge's top IS x-bowl-challenge, so the prize and the table that
    wins it are one thing. A private group is never drawn with it.

    Expects what bowl-standings' board() returns, plus $started and $lead (this
    is the board the address asked for).
--}}
<section
    wire:key="bowl-board-{{ $key }}"
    aria-labelledby="bowl-board-{{ $key }}"
    data-bowl-board="{{ $key }}"
    @if ($group !== null) data-bowl-private @endif
    @class([
        'overflow-hidden rounded-xl border bg-white dark:bg-zinc-900',
        'border-amber-300 dark:border-amber-500/40' => $group === null,
        'border-zinc-200 dark:border-zinc-800' => $group !== null,
    ])
>
    @if ($group === null)
        <x-bowl-challenge rules id="bowl-board-{{ $key }}" class="rounded-none! border-0!" />
    @else
        <div class="flex items-center gap-3 p-3.5">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-zinc-900 text-white dark:bg-zinc-700" aria-hidden="true">
                <flux:icon name="user-group" variant="mini" />
            </span>

            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <h2 id="bowl-board-{{ $key }}" class="text-base leading-tight font-bold break-words">{{ $group->name }}</h2>
                <p class="text-sm leading-snug text-pretty text-zinc-600 dark:text-zinc-300">{{ App\Support\Voice::line('bowl.groups.private') }}</p>
            </div>
        </div>
    @endif

    @if ($total > 0)
        {{-- Where the reader stands, or how many are in, over what the numbers are. --}}
        <div class="flex items-center gap-3 border-y border-zinc-100 px-3 py-1.5 text-xs text-zinc-600 dark:border-zinc-800/60 dark:text-zinc-300">
            <div class="min-w-0 flex-1">
                @if ($place !== null)
                    <x-you-strip variant="line" :stats="[['label' => 'Place', 'value' => $place]]" data-bowl-you />
                @else
                    <p class="tabular font-semibold" data-bowl-in>{{ $total }} {{ Str::plural('player', $total) }}</p>
                @endif
            </div>

            @if ($started)
                <span class="w-16 shrink-0 text-right" aria-hidden="true">Correct</span>
                <span class="w-10 shrink-0 text-right" aria-hidden="true">Pts</span>
            @else
                <span class="shrink-0 text-right" aria-hidden="true">Picks made</span>
            @endif
        </div>

        <ol class="flex flex-col divide-y divide-zinc-100 dark:divide-zinc-800/60">
            @foreach ($rows as $row)
                @include('partials.bowl-row', ['row' => $row, 'started' => $started, 'board' => $key])
            @endforeach
        </ol>

        @if ($more > 0)
            <button
                type="button"
                wire:click="showAll('{{ $key }}')"
                wire:loading.attr="disabled"
                wire:target="showAll"
                class="focus-ring flex min-h-11 w-full items-center justify-center border-t border-zinc-100 text-sm font-semibold hover:bg-zinc-50 dark:border-zinc-800/60 dark:hover:bg-zinc-800/50"
                data-bowl-show-all
            >
                See all {{ $total }}
            </button>
        @endif
    @else
        <p class="border-t border-zinc-100 px-3.5 py-4 text-sm text-zinc-600 dark:border-zinc-800/60 dark:text-zinc-300" data-bowl-standings-empty>
            {{ App\Support\Voice::line('bowl.standings.empty') }}
        </p>
    @endif

    @if ($group !== null)
        {{-- In the group and on no row: a row starts with a pick. --}}
        @if ($unpicked->isNotEmpty())
            <p class="border-t border-zinc-100 px-3.5 py-2.5 text-sm text-pretty text-zinc-600 dark:border-zinc-800/60 dark:text-zinc-300" data-bowl-unpicked>
                <span class="font-semibold">No picks yet:</span>
                {{ $unpicked->count() > 5 ? $unpicked->take(4)->implode(', ').' and '.($unpicked->count() - 4).' more' : $unpicked->join(', ', ' and ') }}
            </p>
        @endif

        {{-- Open for somebody who came for it, or who is in there alone. --}}
        @include('partials.bowl-group-invite', [
            'group' => $group,
            'open' => $lead || $total + $unpicked->count() < 2,
            'heading' => 'Invite people',
            'class' => 'rounded-none! border-0! border-t!',
        ])
    @endif
</section>
