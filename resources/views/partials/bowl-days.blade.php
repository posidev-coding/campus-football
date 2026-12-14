{{--
    One zone of the bowl slate: its games under their kickoff days
    (bowl-pickem.md, slice 6). Included by partials/bowl-list for every zone,
    so a card is built one way.

    Expects from the including view:
      $days         byDay()'s list — key, label, games
      $zone         a wire:key prefix; today can be in all three zones
      $interactive  whether a tap may save
      $engine       the bowl contest's mode engine — what a win pays
      $headings     false drops the day's own line: On now is today

    The pick passed to a card is the READER'S OWN and nobody else's.
--}}
@foreach ($days as $day)
    <section wire:key="bowl-day-{{ $zone }}-{{ $day['key'] }}" class="flex scroll-mt-[calc(var(--chrome-offset)+6rem)] flex-col gap-2" data-bowl-day="{{ $day['key'] }}">
        @if ($headings ?? true)
            <h3 class="text-sm font-semibold text-zinc-600 dark:text-zinc-300">{{ $day['label'] }}</h3>
        @endif

        @foreach ($day['games'] as $slateGame)
            <x-bowl-card
                wire:key="bowl-card-{{ $slateGame->id }}"
                :slate-game="$slateGame"
                :pick="$this->myPicks->get($slateGame->id)"
                :interactive="$interactive"
                :points="$engine->pointsFor($slateGame)"
                :bonus="$slateGame->tier === App\Services\Contests\BowlMode::UNDERCARD_TIER ? App\Services\Contests\BowlMode::UPSET_BONUS : null"
                :refusal="isset($this->refusals[$slateGame->id]) ? App\Support\Voice::line($this->refusals[$slateGame->id]) : null"
            />

            {{-- The question about a game sits under that game. --}}
            @if ($interactive && $slateGame->tier === App\Services\Contests\BowlMode::TITLE_TIER)
                @include('partials.bowl-guess')
            @endif
        @endforeach
    </section>
@endforeach
