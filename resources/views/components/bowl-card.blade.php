{{--
    THE BOWL CARD — one Bowl Pick'em game, and its two sides are the control
    (bowl-pickem.md, slice 6). x-pick-card's DNA, but its own file: the weekly
    card speaks the spread on each side and a wager in its footer, and none
    of that is true of a straight-up pick.

    What it says, top down: the bowl's own name (games.note) and what a win
    pays, the two teams side by side, then when it kicks or how it stands, and
    the line. About 120px tall, because there are 44 of them
    (bowl-season-refresh.md, checkpoint 4).

    THE BANNER SAYS WHAT KIND OF GAME IT IS (founder, 2026-12-13). Its title
    row is gold for the playoff, with the CFP's football at the head of it,
    and silver for a bowl with a Top 25 team, which says so in those words;
    every other bowl is the plain card and says nothing, because there is
    nothing to say. "Main Card" and "Undercard" are our names for two stored
    tiers and never reach a reader. Under the banner all three are one card.
    The metal is `bowl-banner` in app.css, not the seasonal skin's: it is a
    fact about the game, and it is there with no skin on.

    A TAP MOVES NOTHING. Everything a pick changes is paint: the logo keeps
    one seat, a name keeps one weight, the ring is inset. A name that does not
    fit wraps to a second line and is never clipped, picked or not.

    A PICKED TEAM IS A SMALL SNOWY NIGHT, under the seasonal skin only: the
    team's color is the sky, and skin.css lets snow fall in
    `data-bowl-flakes`, the room the words leave, behind a drift along the
    bottom. Snow never touches type, so the flakes are not there once there is
    a score: one beside "20" reads as a decimal point.

    THE TAP IS OPTIMISTIC AND NEVER A LIE. `pending` fills the tapped side
    and empties the other the instant it is tapped; the server's render is
    the only thing that decides how the card ends up. `data-picked` is the
    ONE owner of the picked look — the server prints it and Alpine rebinds
    it, so nothing has to be added and taken away again. (x-pick-card binds
    classes, and Alpine only removes the classes it added itself: the stored
    side stays filled beside the tapped one for the length of a round trip.)

      saved    the morph prints the tapped side picked; `pending` clears.
      refused  the morph prints what is stored, and `refusal` says why.
      failed   no morph came. `pending` clears, so the card is back on the
               server's last render — what is stored — and `failed` says so.

    A TBD game is on the slate before its bracket is decided. It cannot be
    tapped and says so. It never says WHEN: the app holds no such fact.

    THE LINE IS INFORMATION, AND IT IS THE BOOK'S. The number stated is
    `market_spread`: what the book says. Never `spread` — that is the
    contest burden, a whole number shaded down a half point so a weekly
    pick cannot push (book −7 is stored −6.5), and a straight-up pick
    carries no burden. It renders only where there is one — a favorite who
    is one of these two teams and the book's number, or a pick'em. No line
    means no line row and no upset chip, never a zero, never "pending", and
    never the burden standing in for a missing number.

    THE LINE MOVES UNTIL KICKOFF, which the list says once, over the cards
    (partials/bowl-list); the card says which line it is showing. Before the
    close it is "Line: … · as of" the day it was last read, and the upset chip
    rides whoever is the underdog on THAT line — it can change sides. Once `line_closed_at` is stamped it is "Closing
    line: …", with no date, and that is the line the bonus is paid against.

    `interactive` false is the same card read-only: a guest, or a reader
    whose entry stopped counting.
--}}
@props([
    'slateGame',
    /** The VIEWER's own pick. Nobody else's is ever passed here. */
    'pick' => null,
    /** Whether a tap may save: signed in, seated, and the entry counts. */
    'interactive' => false,
    /** What a win pays, from the mode engine. */
    'points' => null,
    /** The upset bonus this game can pay, from the mode engine; null for none. */
    'bonus' => null,
    /** Why the last tap here was refused, already in the reader's register. */
    'refusal' => null,
    /** `time` under a day heading, `date` when the card stands alone. */
    'when' => 'time',
])

@php
    $game = $slateGame->game;
    $live = $game->isInProgress();
    $final = $game->completed;
    $kicked = $game->hasKickedOff();
    $tbd = $game->home_team_id === null || $game->away_team_id === null;
    $graded = $pick?->result !== null;

    // A tap here can still save: what the bar's Next walks through.
    $open = $interactive && ! $kicked && ! $tbd;

    $ranks = App\Support\GameRanks::forGame($game);

    $sides = [
        ['team' => $game->awayTeam, 'score' => $game->away_score, 'rank' => $ranks['away'], 'record' => $game->away_record],
        ['team' => $game->homeTeam, 'score' => $game->home_score, 'rank' => $ranks['home'], 'record' => $game->home_record],
    ];

    // What the six stored tiers look like: two metals, and the plain card.
    $metal = match (true) {
        in_array($slateGame->tier, App\Services\Contests\BowlMode::PLAYOFF_TIERS, true) => 'gold',
        $slateGame->tier === App\Services\Contests\BowlMode::MAIN_CARD_TIER => 'silver',
        default => null,
    };

    // Deeper on metal, and lighter in dark mode: the card's own green and red
    // fall under 4.5:1 there as the light goes by.
    $won = $metal === null ? 'text-emerald-700 dark:text-emerald-400' : 'text-emerald-900 dark:text-emerald-300';
    $lost = $metal === null ? 'text-red-700 dark:text-red-400' : 'text-red-800 dark:text-red-200';

    /*
     * The frozen favorite, found among the two teams on the card. A stored
     * favorite who is neither of them (the bracket moved under a frozen
     * line) is not a line this card can state, so it states none.
     */
    $favorite = collect([$game->awayTeam, $game->homeTeam])
        ->first(fn ($team) => $team !== null && $team->id === $slateGame->favorite_team_id);

    /*
     * The BOOK's number, stored beside the burden. A null here is no line:
     * `spread` is never read on this card, not even as a fallback. Only the
     * magnitude prints; the favorite says whose it is, never the sign.
     */
    $lined = $favorite !== null && $slateGame->market_spread !== null;
    $bookLine = $lined ? rtrim(rtrim(number_format(abs($slateGame->market_spread), 1), '0'), '.') : null;

    // A pick'em is a line too: the book's number is zero and nobody is the
    // favorite, so it states itself and pays no upset.
    $pickem = $slateGame->favorite_team_id === null
        && $slateGame->market_spread !== null
        && (float) $slateGame->market_spread === 0.0;

    // Closed is the line the bonus is paid against; until then it can move.
    $closed = $slateGame->line_closed_at !== null;
    $lineDate = ($lined || $pickem) && ! $closed
        ? $slateGame->odds_captured_at?->timezone(config('cfb.timezone'))->format('M j')
        : null;

    // The chip rides the side that is NOT the favorite on the line shown.
    $upsetPays = $lined && $bonus !== null;

    $scored = $live || $final;
@endphp

<div
    {{-- The SCOPE is unconditional and only tap() is not: a read-only card
         carries no way to save, while `pending` and `failed` — read by both
         sides and the failure row — exist on every card. --}}
    x-data="{
        pending: null,
        failed: false,
        @if ($interactive)

        tap(slateGameId, teamId) {
            if (this.pending !== null) return;

            this.failed = false;
            this.pending = teamId;

            $wire.pick(slateGameId, teamId)
                .catch(() => { this.failed = true })
                .finally(() => { this.pending = null });
        },
        @endif

        shows(teamId, stored) {
            return this.pending === null ? stored : this.pending === teamId;
        },
    }"
    data-bowl-game="{{ $slateGame->id }}"
    @if ($metal !== null) data-bowl-metal="{{ $metal }}" @endif
    {{-- Next puts the focus on the CARD: a ring on one side reads as a pick. --}}
    @if ($open) data-bowl-open tabindex="-1" @endif
    {{ $attributes->class([
        'flex min-w-0 flex-col rounded-xl border bg-white p-2.5 outline-none dark:bg-zinc-900',
        match ($metal) {
            'gold' => 'bowl-gold border-(--metal-edge)',
            'silver' => 'bowl-silver border-(--metal-edge)',
            default => 'border-zinc-200 dark:border-zinc-800',
        },
    ]) }}
>
    <div @class([
        'flex justify-between gap-2',
        'items-start px-0.5 pb-2' => $metal === null,
        // Out to the card's edges, its corners struck inside the border's.
        'bowl-banner -mx-2.5 -mt-2.5 mb-2.5 min-h-8.5 items-center rounded-t-[calc(var(--radius-xl)-1px)] px-3 py-1.5' => $metal !== null,
    ]) @if ($metal !== null) data-bowl-banner @endif>
        @if ($metal !== null)
            <span class="bowl-sheen" aria-hidden="true"></span>
        @endif

        @if ($metal === 'gold')
            {{-- The CFP's football, straight on the banner: the metal starts
                 out white there (near-black in dark mode, where the laces are
                 white), so its gold is not lost and it needs no box. The name
                 beside it says the letters, so it is silent. --}}
            <span class="-my-1 shrink-0" aria-hidden="true" data-bowl-cfp>
                <img src="{{ asset('brand/cfp-mark.svg') }}" alt="" width="19" height="24" class="h-6 w-auto dark:hidden">
                <img src="{{ asset('brand/cfp-mark-dark.svg') }}" alt="" width="19" height="24" class="hidden h-6 w-auto dark:block">
            </span>
        @endif

        {{-- Wraps rather than truncates: the playoff names are the longest
             strings in the app, and a clipped bowl is a bowl nobody can name. --}}
        <p class="min-w-0 flex-1 text-xs leading-snug font-bold text-balance break-words">{{ $game->bowlName() ?? $game->name }}</p>

        <span class="flex shrink-0 items-center gap-1.5 text-xs leading-snug">
            @if ($graded)
                @if ($pick->result === App\Models\Pick::WIN)
                    <span class="{{ $won }} flex items-center gap-1 font-bold" data-bowl-result="win">
                        <flux:icon.check-circle-fill variant="micro" class="size-3.5" />
                        +{{ $pick->points ?? 0 }}
                    </span>
                @else
                    <span class="{{ $lost }} flex items-center gap-1 font-bold" data-bowl-result="loss">
                        <flux:icon.x-circle-fill variant="micro" class="size-3.5" />
                        {{ $pick->points ?? 0 }}
                    </span>
                @endif
            @elseif ($interactive && $kicked && $pick === null)
                {{-- An absent pick is an absent row worth zero, said plainly.
                     Quiet, and still type: zinc-400 on a light card is 2.5:1. --}}
                <span @class(['font-medium', 'text-zinc-500 dark:text-zinc-400' => $metal === null]) data-bowl-result="none">No pick · 0</span>
            @elseif ($points !== null)
                <span class="font-bold" data-bowl-points>{{ $points }} {{ Str::plural('pt', $points) }}</span>
            @endif

            {{-- The game's own page. The chevron is all there is to see of
                 this link, so it is held to the 3:1 a control's mark needs
                 (zinc-400 on a light card is 2.5), and its `::after` makes
                 the 24px mark a thumb's target without moving the title. The
                 tiles below are positioned and later in the page, so where
                 the target runs over one the tile keeps the tap. --}}
            <a
                href="{{ route('game', $game) }}"
                wire:navigate
                @class([
                    'relative -my-1 -me-1.5 rounded p-1 transition-colors after:absolute after:-inset-2.5',
                    'text-zinc-500 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-300' => $metal === null,
                ])
                aria-label="{{ $game->short_name ?? $game->name }}"
            >
                <flux:icon name="chevron-right" variant="micro" />
            </a>
        </span>
    </div>

    <div class="grid grid-cols-2 gap-2">
        @foreach ($sides as $side)
            @php
                $team = $side['team'];
                $picked = $team !== null && $pick?->picked_team_id === $team->id;
                // Both sides carry the palette, picked or not: the optimistic
                // fill needs the custom properties on the button already.
                $palette = $team?->palette();
                $tappable = $open && $team !== null;
                $stored = $picked ? 'true' : 'false';
                $upset = $upsetPays && $team !== null && $team->id !== $favorite->id;

                // A score leaves a phone about 80px for the name. One long
                // word cannot wrap, so it gives up a point of size instead.
                $name = $team?->placeName() ?? 'TBD';
                $longWord = $scored && max(array_map(mb_strlen(...), explode(' ', $name))) >= 10;
            @endphp

            <button
                type="button"
                wire:key="bowl-side-{{ $slateGame->id }}-{{ $team?->id ?? 'open-'.$loop->index }}"
                data-bowl-side
                data-picked="{{ $stored }}"
                @if ($tappable)
                    x-on:click="tap({{ $slateGame->id }}, {{ $team->id }})"
                    x-bind:data-picked="shows({{ $team->id }}, {{ $stored }}) ? 'true' : 'false'"
                    x-bind:aria-pressed="shows({{ $team->id }}, {{ $stored }}) ? 'true' : 'false'"
                    x-bind:disabled="pending !== null"
                @endif
                @disabled(! $tappable)
                {{-- BOTH sides carry aria-pressed: a one-of-two choice reads
                     as two unrelated buttons without the false half. --}}
                @if ($interactive) aria-pressed="{{ $stored }}" @endif
                @style([
                    '--team-accent: '.$palette?->surface => $palette,
                    '--team-accent-contrast: '.$palette?->text => $palette,
                ])
                @class([
                    'group/side focus-ring relative isolate flex min-w-0 items-center overflow-hidden rounded-xl px-2 pt-2 pb-2.5 text-start ring-[1.5px] ring-zinc-200 transition-[background-color,color,box-shadow] ring-inset dark:ring-zinc-700',
                    $scored ? 'gap-1.5' : 'gap-2',
                    // The fill, keyed to data-picked. Dark mode un-brands: a
                    // neutral tile, and the light ring is the signal there.
                    'data-[picked=true]:bg-(--team-accent) data-[picked=true]:text-(--team-accent-contrast) data-[picked=true]:ring-0',
                    'dark:data-[picked=true]:bg-zinc-800 dark:data-[picked=true]:text-zinc-100 dark:data-[picked=true]:ring-2 dark:data-[picked=true]:ring-zinc-100',
                    'data-[picked=false]:hover:ring-zinc-400 dark:data-[picked=false]:hover:ring-zinc-500' => $tappable,
                ])
            >
                {{-- A constant seat for the logo, pucked white only on a
                     filled side: a one-color mark in its own team's color
                     would vanish into the surface. --}}
                <span @class([
                    'flex shrink-0 items-center justify-center rounded-full group-data-[picked=true]/side:bg-white dark:group-data-[picked=true]/side:bg-transparent',
                    $scored ? 'size-7.5' : 'size-8.5',
                ])>
                    <x-team-logo
                        :team="$team"
                        :size="$scored ? 'size-7' : 'size-8'"
                        :class="$scored
                            ? 'group-data-[picked=true]/side:size-5.5 dark:group-data-[picked=true]/side:size-7'
                            : 'group-data-[picked=true]/side:size-6.5 dark:group-data-[picked=true]/side:size-8'"
                    />
                </span>

                <span class="min-w-0">
                    <span @class([
                        'block leading-[1.15] font-bold break-words',
                        $longWord ? 'text-[0.8125rem] tracking-tight' : 'text-sm',
                        'text-zinc-500' => $team === null,
                    ])>{{ $name }}</span>

                    {{-- The rank is down here, not before the name, where it
                         would push a long one onto another line. --}}
                    @php
                        $facts = array_filter([$side['rank'] ? '#'.$side['rank'] : null, $side['record']]);
                    @endphp

                    @if ($facts !== [] || $upset)
                        <span class="tabular block pt-0.5 text-micro text-zinc-500 group-data-[picked=true]/side:text-current dark:text-zinc-400">
                            {{ implode(' · ', $facts) }}
                            @if ($facts !== [] && $upset) · @endif
                            @if ($upset)
                                {{-- Red on a team's color cannot be read, so on
                                     a picked side it takes the side's own ink. --}}
                                <span class="font-bold whitespace-nowrap text-red-700 group-data-[picked=true]/side:text-current dark:text-red-400" data-bowl-upset>+{{ $bonus }}{{ $scored ? '' : ' upset' }}@if ($scored)<span class="sr-only"> upset</span>@endif</span>
                            @endif
                        </span>
                    @endif
                </span>

                @if ($scored)
                    <span class="tabular ms-auto shrink-0 text-xl leading-none font-extrabold tracking-tight" data-bowl-score>{{ $side['score'] }}</span>
                @else
                    <span class="-my-2.5 -ms-2 -me-2 min-w-0 flex-1 self-stretch" aria-hidden="true" data-bowl-flakes></span>
                @endif
            </button>
        @endforeach
    </div>

    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 px-0.5 pt-1.5 text-micro text-zinc-500 dark:text-zinc-400">
        <p class="flex items-center gap-x-1.5">
            @if ($live)
                <span class="flex items-center gap-1 font-bold text-red-700 dark:text-red-400" data-bowl-live>
                    <x-live-dot />
                    {{ $game->liveStatusLine() ?? 'Live' }}
                </span>
            @elseif ($final)
                <span class="font-semibold">Final</span>
            @elseif ($kicked)
                <span class="font-semibold">Kicked off</span>
            @elseif ($game->kickoffLabel($when) !== null)
                <span class="font-semibold">{{ $game->kickoffLabel($when) }}</span>
            @endif

            @if ($metal === 'silver')
                <span data-bowl-ranked>Top 25 team</span>
            @endif
        </p>

        @if ($tbd)
            <p class="font-medium" data-bowl-tbd>
                {{ App\Support\Voice::line('bowl.tbd') }}
            </p>
        @elseif ($lined || $pickem)
            {{-- Stated as a fact about the game, not as a number on each side:
                 the pick is the winner, and "+6.5" on a button reads as a bet. --}}
            <p data-bowl-line="{{ $closed ? 'closed' : 'open' }}">
                {{ $closed ? 'Closing line' : 'Line' }}:
                {{ $pickem ? 'Pick\'em' : $favorite->placeName().' −'.$bookLine }}
                @if ($lineDate !== null) · as of {{ $lineDate }} @endif
            </p>
        @endif
    </div>

    @if ($refusal !== null)
        <p role="status" aria-live="polite" class="mt-2 rounded-lg bg-red-50 px-2.5 py-2 text-xs font-medium text-red-800 dark:bg-red-950/40 dark:text-red-200" data-bowl-refusal>
            {{ $refusal }}
        </p>
    @endif

    @if ($interactive)
        {{-- The request never came back: nothing was stored, and the card
             is already showing what is. --}}
        <p x-show="failed" x-cloak role="status" aria-live="polite" class="mt-2 rounded-lg bg-red-50 px-2.5 py-2 text-xs font-medium text-red-800 dark:bg-red-950/40 dark:text-red-200" data-bowl-failed>
            {{ App\Support\Voice::line('bowl.pick.failed') }}
        </p>
    @endif
</div>
