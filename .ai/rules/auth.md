---
paths:
  - 'resources/views/livewire/bowl.blade.php,app/Http/Controllers/Auth/VerifyEmailController.php'
---

# Auth

## A one-load row above the bowl cards goes in a wire:ignore slot, not in state
The "Email confirmed" row on /bowls is printed on the request that carries the `verify.moment` flash, inside `<div wire:ignore class="contents" data-bowl-verified-slot>`. Rendered plainly it would vanish on the first pick and pull every card up from under the thumb (nothing above a bowl card may come or go on a tap). Held in a component property it changes the snapshot `BowlScreenTest` pins. So: no state, the next load simply has no flash. Its hooks are `data-bowl-verified*`, never `data-bowl-confirm*`: a test asserts that substring is absent for a confirmed reader. The running count row follows the same law: a tap may change its text, never its height (`min-h-11` in every state).
