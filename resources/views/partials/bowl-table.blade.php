{{--
    A bowl standings table: where the reader stands (or how many are in) over
    what the numbers are, then the rows. Every contest's is this one.

    Expects $key, $rows, $total, $place and $started.
--}}
@if ($total > 0)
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
@else
    <p class="border-t border-zinc-100 px-3.5 py-4 text-sm text-zinc-600 dark:border-zinc-800/60 dark:text-zinc-300" data-bowl-standings-empty>
        {{ App\Support\Voice::line('bowl.standings.empty') }}
    </p>
@endif
