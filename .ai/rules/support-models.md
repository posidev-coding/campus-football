---
paths:
  - 'app/Enums/SignInDestination.php,app/Http/Controllers/Auth/SignInLinkController.php,app/Support/SignInLink.php,app/Models/User.php'
---

# Support Models

## A sign-in destination that differs per person carries no value in the link
SignInDestination::GroupStandings opens the standings of the reader's own weekly group. It takes no code and no group id: url() resolves the group from the account the link signs in (User::seasonGroup()), passed as `$for`, never from the browser's session and never from a query value. No weekly group lands on Home, never on another group. Add the next per-person destination the same way; only Bowl carries a code, and only one shaped like CODE_PATTERN. Always pass the link's own `$user` to url() in the controller, on the spent path too.
