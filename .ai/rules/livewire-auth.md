---
paths:
  - 'app/Support/Voice.php,app/Notifications/VerifyEmailNotification.php,resources/views/livewire/verify-callout.blade.php,resources/views/livewire/auth/**'
---

# Livewire Auth

## Confirmation copy says what confirming keeps, and never sells a Tallboy or XP
The verify mail, the callout, the landing, the celebration row and the reminder say what confirming KEEPS: the account, and for a reader seated in the bowl house (`Bowl::seatOf`) their picks on the standings by `:deadline`. None of them names a Tallboy, XP or "when it opens". `GrantVerificationReward` still pays on verification; the copy stops advertising it, so do not "fix" either side to match the other. The bowl deadline comes from `Bowl::confirmationDeadline` shown in `cfb.timezone`: never a hard-coded date, never a re-derived seven days, and if it cannot be read the line says it without a date. All three registers. `ConfirmationCopyTest` reads every key in every register and fails on "Tallboy" or "XP".
