---
paths:
  - 'app/Support/SignInLink.php,app/Http/Controllers/Auth/SignInLinkController.php,app/Models/User.php,app/Notifications/**'
---

# Models Notifications

## A null password means none, and its confirmation links sign the reader in
Since 2026-12-08 (bowl slice 3) users.password may be NULL: the account signs in by emailed link and has no password. Never store a random hash in its place. verification.verify sits behind `auth`, so ANY confirmation mail to such an account (sign-up, resend, the day-11 warning) must carry SignInLink::mailed() instead; VerifyEmailNotification and VerificationReminderNotification branch on User::hasPassword(), and the account still gets one mail. The link signs in ONCE (sign_in_link_uses records the nonce); GET never spends it (mail scanners open links), the POST behind "Sign me in" does. First confirmation by link ends other sessions (session_epoch + rolled remember token, checked by EndStaleSessions) AND clears any password: a password set before the inbox was proven belongs to whoever typed the address, not its owner.
