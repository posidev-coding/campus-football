---
paths:
  - 'resources/views/components/bowl-card.blade.php,resources/views/livewire/bowl.blade.php'
---

# Views Components Views Livewire

## The bowl card's picked look is owned by data-picked, and the server's render decides how a tap ends
The server prints `data-picked` on each side and Alpine rebinds the SAME attribute while a tap is pending; Tailwind `data-[picked=true]:` variants do the styling. Do not bind classes for it: Alpine removes only the classes it added itself, so the stored side stays filled beside the tapped one for the length of a round trip. A refused save comes back in the morph with a reason from the locked `refusals` map (slate game id → Voice key). A failed request clears `pending`, which puts the card back on the last server render: `$wire.pick()` rejects on a network error, a 500 and a 419, and a second action while one is in flight is queued, not cancelled. Nothing client-side ever stores a pick.
