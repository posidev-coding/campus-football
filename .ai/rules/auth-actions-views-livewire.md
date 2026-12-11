---
paths:
  - 'app/Enums/SignInDestination.php,app/Http/Controllers/Auth/SignInLinkController.php,app/Actions/EnterBowlDoor.php,resources/views/livewire/bowl.blade.php'
---

# Auth Actions Views Livewire

## A sign-in link may carry a Bowl Group code, signed and shaped, never a URL
SignInDestination::Bowl is the only case that takes a code (bowl slice 5). The code rides as its own signed query param, must match SignInDestination::CODE_PATTERN (/^[A-Z0-9]{8}$/) or the controller 403s, and mint() refuses to sign one the destination would reject. The landing is always route('bowl.group'), relative, and the bowl screen looks the code up as a Bowl Group only (a weekly group's code reads as dead and seats nothing). EnterBowlDoor passes the RESOLVED group's code, never the raw input. The door's limits (EnterBowlDoor::PER_ADDRESS/PER_IP) are hit on every submission, and a new account's mail is counted with ThrottleMail::count(); a held address goes through SendSignInLink's own limits and budget.
