{{-- THE CONFIRMATION LINK LANDED HERE: say it worked. Every
     confirming path flashes `verify.moment` (the link, the
     sign-in link a passwordless account is mailed, the
     notice screen) and a bowl player's lands on a bowl screen,
     which used to drop it unread. Home's own row in Home's
     own clothes, with nothing to dismiss.

     The flash is one request long, and this row sits above
     the cards: rendered plainly it would leave on the first
     tap and pull every card up from under the thumb. So the
     slot is `wire:ignore` — the server prints the row on the
     load that carries the flash, and no later morph takes it
     away. It holds no state: the next load simply has no
     flash. `contents`, so an empty slot is no box and no
     gap. --}}
<div wire:ignore class="contents" data-bowl-verified-slot>
    @if (session()->has('verify.moment') && auth()->user()->hasVerifiedEmail())
        <div class="flex items-center gap-2.5 rounded-xl bg-emerald-50 py-2.5 pr-3 pl-3 ring-1 ring-emerald-200 dark:bg-emerald-950/30 dark:ring-emerald-900" data-bowl-verified>
            <flux:icon.check-badge class="size-4 shrink-0 text-emerald-600 dark:text-emerald-500" />
            <p class="min-w-0 flex-1 text-sm text-zinc-700 dark:text-zinc-300">{{ App\Support\Voice::line('verify.celebration.bowl') }}</p>
        </div>
    @endif
</div>
