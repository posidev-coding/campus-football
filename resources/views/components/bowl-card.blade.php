{{--
    THE BOWL CARD — one Bowl Pick'em game, and its two sides are the control
    (bowl-pickem.md, slice 6). x-pick-card's DNA, but its own file: the weekly
    card speaks the spread on each side and a wager in its footer, and none
    of that is true of a straight-up pick.

    What it says, top down: the bowl's own name (games.note), when it kicks
    or how it stands, the heading it sits under (Playoff, Main Card,
    Undercard) and what a win pays, the two teams, then the line.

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

    THE LINE MOVES UNTIL KICKOFF, and the card says which line it is
    showing. Before the close it is "Line: … · as of" the day it was last
    read, and the upset chip rides whoever is the underdog on THAT line —
    it can change sides. Once `line_closed_at` is stamped it is "Closing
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

    $ranks = App\Support\GameRanks::forGame($game);

    $sides = [
        ['team' => $game->awayTeam, 'score' => $game->away_score, 'rank' => $ranks['away'], 'record' => $game->away_record],
        ['team' => $game->homeTeam, 'score' => $game->home_score, 'rank' => $ranks['home'], 'record' => $game->home_record],
    ];

    // Screen vocabulary: three headings over the six stored tiers.
    $heading = match (true) {
        in_array($slateGame->tier, App\Services\Contests\BowlMode::PLAYOFF_TIERS, true) => 'Playoff',
        $slateGame->tier === App\Services\Contests\BowlMode::MAIN_CARD_TIER => 'Main Card',
        $slateGame->tier === App\Services\Contests\BowlMode::UNDERCARD_TIER => 'Undercard',
        default => null,
    };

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

    // Said once, where it changes what a pick pays: a chip that can still
    // change sides. Gone at kickoff — nothing can be done about it then.
    $chipCanMove = $upsetPays && ! $closed && ! $kicked;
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
    {{ $attributes->class(['flex min-w-0 flex-col rounded-lg border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900']) }}
>
    <div class="flex items-start justify-between gap-2 border-b border-zinc-100 px-3 py-2 dark:border-zinc-800/60">
        <div class="flex min-w-0 flex-col gap-0.5">
            {{-- Wraps rather than truncates: the playoff names are the
                 longest strings in the app, and a clipped bowl is a bowl
                 nobody can name. --}}
            <p class="text-sm leading-snug font-semibold break-words">{{ $game->note ?? $game->name }}</p>

            <p class="flex flex-wrap items-center gap-x-1.5 gap-y-0.5 text-micro">
                @if ($live)
                    <span class="flex items-center gap-1 font-semibold text-red-600 dark:text-red-400">
                        <x-live-dot />
                        {{ $game->liveStatusLine() ?? 'Live' }}
                    </span>
                @elseif ($final)
                    <span class="font-medium text-zinc-500">Final</span>
                @else
                    @if ($game->kickoffLabel($when) !== null)
                        <span class="font-medium text-zinc-600 dark:text-zinc-400">{{ $game->kickoffLabel($when) }}</span>
                    @endif

                    @if ($kicked)
                        <span class="font-semibold text-zinc-500">Kicked off</span>
                    @endif
                @endif

                @if ($heading !== null)
                    <span class="text-zinc-500" data-bowl-tier>
                        {{ $heading }}@if ($points !== null) · {{ $points }} {{ Str::plural('pt', $points) }}@endif
                    </span>
                @endif
            </p>
        </div>

        <span class="flex shrink-0 items-center gap-1.5 text-micro">
            @if ($graded)
                @if ($pick->result === App\Models\Pick::WIN)
                    <span class="flex items-center gap-1 font-semibold text-emerald-700 dark:text-emerald-400" data-bowl-result="win">
                        <flux:icon.check-circle-fill variant="micro" class="size-3.5" />
                        +{{ $pick->points ?? 0 }}
                    </span>
                @else
                    <span class="flex items-center gap-1 font-semibold text-red-600 dark:text-red-400" data-bowl-result="loss">
                        <flux:icon.x-circle-fill variant="micro" class="size-3.5" />
                        {{ $pick->points ?? 0 }}
                    </span>
                @endif
            @elseif ($interactive && $kicked && $pick === null)
                {{-- An absent pick is an absent row worth zero, said plainly.
                     Quiet, and still type: zinc-400 on a light card is 2.5:1. --}}
                <span class="font-medium text-zinc-500 dark:text-zinc-400" data-bowl-result="none">No pick · 0</span>
            @endif

            {{-- The game's own page. The chevron is all there is to see of
                 this link, so it is held to the 3:1 a control's mark needs
                 (zinc-400 on a light card is 2.5), and its `::after` makes
                 the 24px mark a 44px target without moving the title. --}}
            <a
                href="{{ route('game', $game) }}"
                wire:navigate
                class="relative -my-1 -me-1.5 rounded p-1 text-zinc-500 transition-colors after:absolute after:-inset-2.5 hover:text-zinc-700 dark:text-zinc-400 dark:hover:text-zinc-300"
                aria-label="{{ $game->short_name ?? $game->name }}"
            >
                <flux:icon name="chevron-right" variant="micro" />
            </a>
        </span>
    </div>

    <div class="flex flex-col gap-1.5 px-2.5 py-2.5">
        @foreach ($sides as $side)
            @php
                $team = $side['team'];
                $picked = $team !== null && $pick?->picked_team_id === $team->id;
                // Both sides carry the palette, picked or not: the optimistic
                // fill needs the custom properties on the button already.
                $palette = $team?->palette();
                $tappable = $interactive && ! $kicked && ! $tbd && $team !== null;
                $stored = $picked ? 'true' : 'false';
            @endphp

            <button
                type="button"
                wire:key="bowl-side-{{ $slateGame->id }}-{{ $team?->id ?? 'open-'.$loop->index }}"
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
                    '--team-keyline: '.$team?->altAccentColor() => $palette && $team?->altAccentColor(),
                ])
                @class([
                    'group/side focus-ring flex w-full items-center gap-2 rounded-lg border border-zinc-200 px-2.5 py-2 text-start transition-colors dark:border-zinc-700',
                    // The fill, keyed to data-picked. Dark mode un-brands by
                    // the utility itself; the light border is the signal there.
                    'data-[picked=true]:team-accent data-[picked=true]:team-keyline data-[picked=true]:border-black/10 dark:data-[picked=true]:border-zinc-100',
                    'data-[picked=false]:hover:border-zinc-400 dark:data-[picked=false]:hover:border-zinc-500' => $tappable,
                    'data-[picked=false]:opacity-60' => $kicked && ! $graded,
                ])
            >
                {{-- A constant seat for the logo, pucked white only on a
                     filled side: a one-color mark in its own team's color
                     would vanish into the surface. --}}
                <span class="flex size-8 shrink-0 items-center justify-center rounded-full group-data-[picked=true]/side:bg-white group-data-[picked=true]/side:shadow-sm group-data-[picked=true]/side:ring-1 group-data-[picked=true]/side:ring-black/10 dark:group-data-[picked=true]/side:bg-transparent dark:group-data-[picked=true]/side:shadow-none dark:group-data-[picked=true]/side:ring-0">
                    <x-team-logo :team="$team" size="sm" />
                </span>

                <span class="flex min-w-0 flex-1 items-center gap-1.5">
                    @if ($side['rank'])
                        <span class="tabular shrink-0 text-micro font-semibold text-zinc-500 group-data-[picked=true]/side:text-current group-data-[picked=true]/side:opacity-75">{{ $side['rank'] }}</span>
                    @endif

                    <span @class([
                        'min-w-0 truncate text-sm font-medium group-data-[picked=true]/side:font-bold',
                        'text-zinc-400' => $team === null,
                    ])>
                        {{ $team?->placeName() ?? 'TBD' }}
                    </span>

                    @if ($side['record'])
                        <span class="tabular shrink-0 text-micro text-zinc-400 group-data-[picked=true]/side:text-current group-data-[picked=true]/side:opacity-70">{{ $side['record'] }}</span>
                    @endif
                </span>

                <span class="flex shrink-0 items-center gap-1.5">
                    @if ($upsetPays && $team !== null && $team->id !== $favorite->id)
                        <span class="rounded bg-amber-100 px-1.5 py-0.5 text-micro font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-300" data-bowl-upset>+{{ $bonus }} upset</span>
                    @endif

                    <flux:icon.check-circle-fill variant="micro" class="hidden size-3.5 group-data-[picked=true]/side:block" />

                    @if ($live || $final)
                        <span class="tabular w-6 text-right text-sm font-semibold tracking-tight">{{ $side['score'] }}</span>
                    @endif
                </span>
            </button>
        @endforeach
    </div>

    @if ($tbd)
        <p class="border-t border-zinc-100 px-3 py-2 text-micro font-medium text-zinc-500 dark:border-zinc-800/60" data-bowl-tbd>
            {{ App\Support\Voice::line('bowl.tbd') }}
        </p>
    @elseif ($lined || $pickem)
        {{-- Stated as a fact about the game, not as a number on each side:
             the pick is the winner, and "+6.5" on a button reads as a bet. --}}
        <p class="border-t border-zinc-100 px-3 py-2 text-micro text-zinc-500 dark:border-zinc-800/60" data-bowl-line="{{ $closed ? 'closed' : 'open' }}">
            {{ $closed ? 'Closing line' : 'Line' }}:
            <span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $pickem ? 'Pick\'em' : $favorite->placeName().' −'.$bookLine }}</span>
            {{-- Each on its own line: `@endif@if` does not compile. --}}
            @if ($lineDate !== null) · as of {{ $lineDate }} @endif
            @if ($chipCanMove) · moves until kickoff @endif
        </p>
    @endif

    @if ($refusal !== null)
        <p role="status" aria-live="polite" class="border-t border-red-100 bg-red-50 px-3 py-2 text-xs font-medium text-red-800 last:rounded-b-lg dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200" data-bowl-refusal>
            {{ $refusal }}
        </p>
    @endif

    @if ($interactive)
        {{-- The request never came back: nothing was stored, and the card
             is already showing what is. --}}
        <p x-show="failed" x-cloak role="status" aria-live="polite" class="border-t border-red-100 bg-red-50 px-3 py-2 text-xs font-medium text-red-800 last:rounded-b-lg dark:border-red-900/60 dark:bg-red-950/40 dark:text-red-200" data-bowl-failed>
            {{ App\Support\Voice::line('bowl.pick.failed') }}
        </p>
    @endif
</div>
