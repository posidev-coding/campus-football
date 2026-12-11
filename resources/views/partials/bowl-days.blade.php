{{--
    One zone of the bowl slate: its games under their kickoff days
    (bowl-pickem.md, slice 6). Included by livewire/bowl for To pick, Picked,
    Played and the guest's read-only slate, so a card is built one way.

    Expects from the including view:
      $days         byDay()'s list — key, label, games
      $zone         a wire:key prefix; a day can appear in two zones
      $interactive  whether a tap may save
      $engine       the bowl contest's mode engine — what a win pays

    The pick passed to a card is the READER'S OWN and nobody else's.
--}}
@foreach ($days as $day)
    <section wire:key="bowl-day-{{ $zone }}-{{ $day['key'] }}" class="flex flex-col gap-2" data-bowl-day="{{ $day['key'] }}">
        <h3 class="text-micro font-semibold tracking-wide text-zinc-500 uppercase">{{ $day['label'] }}</h3>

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
        @endforeach
    </section>
@endforeach
