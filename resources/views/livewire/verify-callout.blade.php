<?php

use App\Support\Bowl;
use Livewire\Component;

/**
 * The verify-your-email nudge — its own tiny component so the ambient
 * poll re-renders THIS row alone. As a Blade component its wire:poll
 * bound to the host Livewire root: the entire screen re-rendered
 * (Home ≈ 12-18 queries) four times a minute for every unverified
 * reader, across seven hosts.
 *
 * Two couplings survive the islanding, both deliberate:
 *
 *  (a) The verified FLIP must refresh the HOST once — the wallet chips
 *      live in the host's tree, and the flip is the moment they change
 *      (100 XP + 1 Tallboy). check() dispatches `email-verified`; every
 *      embed carries `@email-verified="$refresh"` so the host re-renders
 *      exactly once, on the flip rather than on every tick.
 *
 *  (b) `.visible` stays OFF the poll — a deliberate deviation from the
 *      house wire:poll shape: dismissal display:nones the row via
 *      x-show, and the flip must still reach a reader who waved the
 *      nudge away. The @if guard IS the "something to poll": the row,
 *      its poll and this component's work all cease on the verified
 *      render.
 */
new class extends Component
{
    /** The general nudge: the line a host gets when it names none of its own. */
    public const GENERAL = 'verify.callout.body';

    public string $bodyKey = self::GENERAL;

    /**
     * What the body line needs filled in — the bowl screen's band names its
     * confirmation deadline (`:deadline`). Empty everywhere else, which is
     * every line that carries no token. Display only, and plain like its
     * siblings: a forged value changes the forger's own row and nothing else.
     *
     * @var array<string, string>
     */
    public array $bodyReplace = [];

    public bool $dismissable = true;

    /** Extra classes for the row — Account spans its grid with this. */
    public string $class = '';

    /**
     * The GENERAL nudge yields to the standings line for somebody seated in
     * the bowl house: on Home and Account they are told what confirming does
     * for their picks, in the bowl screen's own words and with its own
     * deadline (Bowl::confirmationLine), never that it keeps an account they
     * are already using.
     *
     * Decided once, here, and carried in the two plain props, so the 30s
     * poll re-renders the row without asking again: the seat is looked up
     * only for an unconfirmed reader, on the load that mounts the row. A
     * host that names its own line (the picks gate, the bowl band) is left
     * exactly as it asked.
     */
    public function mount(): void
    {
        $user = auth()->user();

        if ($this->bodyKey !== self::GENERAL || $user === null || $user->hasVerifiedEmail()) {
            return;
        }

        $standings = Bowl::confirmationLine($user);

        if ($standings !== null) {
            $this->bodyKey = $standings['key'];
            $this->bodyReplace = $standings['replace'];
        }
    }

    public function check(): void
    {
        if (auth()->user()?->hasVerifiedEmail()) {
            $this->dispatch('email-verified');
        }
    }
}; ?>

{{--
    The root is UNCONDITIONAL and `contents` on purpose: Livewire records a
    child's tag from the first `<` of its html, so a root born inside an
    @if would put a morph marker first and corrupt the record — and
    display:contents keeps this wrapper from claiming a grid cell or a
    stack gap when the row inside it is not rendered. The row is the real
    layout box, which is why $class lands there.
--}}
<div class="contents">
    @if (auth()->check() && ! auth()->user()->hasVerifiedEmail())
        {{--
            One slim row that says what confirming does — it keeps the
            account, or for a bowl player keeps their picks on the
            standings — and never sells a Tallboy (Voice,
            verify.callout.body). Dismissal is $persist to
            SESSIONSTORAGE, deliberately weaker than the install banner's
            localStorage: the nudge must return next visit because the
            14-day self-destruct clock is real, while within one sitting a
            dismissal holds — and because it is client state, no Livewire
            morph can resurrect it.

            The picks screens reuse this with :body-key="'verify.picks.body'"
            and :dismissable="false" — there it explains a gate, and an
            explanation you can dismiss becomes a mystery.

            30s: the moment being caught is "clicked the link in another
            tab, came back" — a launch-length wait, not a scoreboard.
        --}}
        <div
            wire:poll.30s="check"
            {{--
                The scope is UNCONDITIONAL and the @if decides only who READS
                it. Attaching x-data inside the conditional gave ONE Livewire
                component two different Alpine scopes keyed by a prop: Home
                and Account defined `dismissed`, the five picks surfaces
                defined nothing at all, and `x-show="! dismissed"` plus the
                dismiss button's `dismissed = true` read a variable that
                existed in only one of them.

                Alpine reports that as a bare `ReferenceError: dismissed is
                not defined` from its evaluator — Safari phrases it "Can't
                find variable" — carrying no element and no file, which is how
                one landed on /verify-email, a screen with no callout on it.
                Scope first, behavior conditional; `AlpineExpressionsTest`
                sweeps for an x-data attached inside a Blade conditional.
            --}}
            x-data="{ dismissed: $persist(false).using(sessionStorage).as('cfb.verify.dismissed') }"
            @if ($dismissable)
                x-show="! dismissed"
                x-cloak
            @endif
            data-verify-callout
            class="{{ trim('flex items-center gap-2.5 rounded-xl bg-amber-50 py-2 pl-3 ring-1 ring-amber-200 dark:bg-amber-950/30 dark:ring-amber-900 '.($dismissable ? 'pr-1' : 'pr-3').' '.$class) }}"
        >
            <flux:icon.envelope class="size-4 shrink-0 text-amber-600 dark:text-amber-500" />

            <p class="min-w-0 flex-1 text-sm text-zinc-700 dark:text-zinc-300">
                {{ App\Support\Voice::line($bodyKey, $bodyReplace) }}

                {{-- Plain affordance: the label never jokes, and the notice
                     screen it opens owns the actual resend button. The
                     ::after is its hit area alone: the word is 15px tall
                     and stays where it is, a thumb gets 44. --}}
                <flux:link :href="route('verification.notice')" wire:navigate class="relative text-sm whitespace-nowrap after:absolute after:-inset-x-2 after:-inset-y-4">
                    Resend
                </flux:link>
            </p>

            @if ($dismissable)
                <flux:button
                    x-on:click="dismissed = true"
                    size="xs"
                    square
                    variant="ghost"
                    icon="x-mark"
                    class="shrink-0"
                    aria-label="Dismiss"
                />
            @endif
        </div>
    @endif
</div>
