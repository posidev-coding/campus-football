{{--
    ONE CONTEST'S STANDINGS, as one card: what it is and who is on it. The
    Standings tab draws one for everything the reader is in.

    The Challenge's is a SUMMARY that opens its own page (bowl-challenge): its
    top is x-bowl-challenge, over the first few rows. A private group is never
    drawn with that card; its board is the whole of it, with the way to bring
    somebody in.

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
        <x-bowl-challenge brief :href="route('bowl.challenge')" id="bowl-board-{{ $key }}" class="rounded-none! border-0!" />
    @else
        <div class="flex items-center gap-3 p-3.5">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-zinc-900 text-white dark:bg-zinc-700" aria-hidden="true">
                <flux:icon name="user-group" variant="mini" />
            </span>

            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <h3 id="bowl-board-{{ $key }}" class="text-base leading-tight font-bold break-words">{{ $group->name }}</h3>
                <p class="text-sm leading-snug text-pretty text-zinc-600 dark:text-zinc-300">{{ App\Support\Voice::line('bowl.groups.private') }}</p>
            </div>
        </div>
    @endif

    @include('partials.bowl-table')

    @if ($group === null)
        <a
            href="{{ route('bowl.challenge') }}"
            wire:navigate
            class="focus-ring flex min-h-11 items-center justify-center gap-1 border-t border-zinc-100 px-3 text-sm font-semibold hover:bg-zinc-50 dark:border-zinc-800/60 dark:hover:bg-zinc-800/50"
            data-bowl-challenge-link
        >
            Full standings and how it works
            <flux:icon name="chevron-right" variant="micro" />
        </a>
    @elseif ($more > 0)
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
