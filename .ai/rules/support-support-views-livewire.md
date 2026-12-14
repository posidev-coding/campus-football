---
paths:
  - 'resources/views/components/bowl-challenge.blade.php,app/Support/Bowl.php,app/Support/Voice.php,resources/views/livewire/bowl-standings.blade.php'
---

# Support Support Views Livewire

## The Stocking Stuffer Bowl Challenge pays; a private Bowl Group never does, and every screen says which it is
Founder's call, 2026-12-13. Everybody who plays is in the house contest, publicly the "Stocking Stuffer Bowl Challenge", and only its first place wins the prize. Name and prize are Bowl::CHALLENGE and Bowl::PRIZE, passed to Voice through Bowl::challenge(); never type either in a line or in Blade. The gold card (x-bowl-challenge, `data-bowl-gift`) goes on the Challenge only and opens /bowls/challenge, its own page; a private group shows its own name plus `bowl.groups.private`. Standings shows a summary of the Challenge and then every group the reader is in, with NO menu between them: one was built and nobody could find it. The mails show the card as a picture with the prize drawn in (public/brand/skin/gift-card.png): redraw it when Bowl::PRIZE or Bowl::CHALLENGE changes. Every line that describes a private group says "no prize" in those words, in all three registers and in both invite mails (founder, 2026-12-13; BowlChallengeTest lists them). One set of picks counts in all of them. A tie for first goes to the closest guess at the title game's total points (founder, 2026-12-13): `bowl.challenge.tie` already promises it, and says the guess is asked for before that game, so the tiebreaker has to ship by Jan 15. No bowl line swears in any register, r included: BowlChallengeTest sweeps `bowl.*` and the opening mail.
