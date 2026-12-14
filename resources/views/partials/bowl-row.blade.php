{{--
    One row of the bowl standings, on the Standings tab and in Home's top
    three. The place and the points print only once something is decided; until
    then the number is how many picks they have made.

    Expects $row (ReadsBowlStandings::standings) and $started; takes $board,
    because one person is on several boards of a page.
--}}
<li
    wire:key="bowl-row-{{ $board ?? 'top' }}-{{ $row['id'] }}"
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
    @if ($started)
        <span @class(['tabular w-6 shrink-0 text-sm', 'text-zinc-500' => ! $row['mine'], 'text-zinc-600 dark:text-zinc-300' => $row['mine']])>{{ $row['rank'] }}</span>
    @endif

    <span class="flex min-w-0 flex-1 flex-col">
        <span class="flex min-w-0 items-center gap-2">
            <span @class(['min-w-0 truncate text-sm', 'font-bold' => $row['mine'], 'font-medium' => ! $row['mine']])>{{ $row['name'] }}</span>

            @unless ($row['confirmed'])
                {{-- Inside its window: listed, and marked. --}}
                <span class="shrink-0 rounded bg-amber-100 px-1.5 py-0.5 text-micro font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300" data-bowl-unconfirmed>Unconfirmed</span>
            @endunless
        </span>

        {{-- Level on points, and placed by the title game's total. Under the
             name, so it never costs one its letters. --}}
        @if ($row['broke'])
            <span @class(['tabular text-micro', 'text-zinc-500' => ! $row['mine'], 'text-zinc-600 dark:text-zinc-300' => $row['mine']]) data-bowl-broke>{{ $row['guess'] === null ? 'No guess' : 'Guessed '.$row['guess'] }}</span>
        @endif
    </span>

    @if ($started)
        <span @class(['tabular w-16 shrink-0 text-right text-micro', 'text-zinc-500' => ! $row['mine'], 'text-zinc-600 dark:text-zinc-300' => $row['mine']])>
            {{ $row['correct'] }} of {{ $row['played'] }}<span class="sr-only"> correct</span>
        </span>
        <span class="tabular w-10 shrink-0 text-right text-sm font-semibold">
            {{ $row['points'] }}<span class="sr-only"> points</span>
        </span>
    @else
        <span class="tabular shrink-0 text-right text-sm font-semibold">
            {{ $row['picks'] }}<span class="sr-only"> {{ Str::plural('pick', $row['picks']) }} made</span>
        </span>
    @endif
</li>
