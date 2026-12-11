---
paths:
  - 'app/Support/MemberMessages.php,app/Jobs/SendMemberMessage.php,app/Console/Concerns/SendsMemberMessage.php,app/Notifications/MemberMessageNotification.php'
---

# Concerns Notifications

## A one-off member message is claimed before it is queued, and its sign-in links live only in the mail
pickem:season-wrap and pickem:bowl-invite claim each reader on member_messages (unique user_id + message) BEFORE queueing, and the job sends nothing without that claim, so a second run or a retried job cannot send twice. The job sends mail first and alone: a mail that throws gives the claim back; a failure after it keeps the claim. Do not make the notification ShouldQueue: the mail would leave from a second job outside ThrottleMail. SignInLink URLs are minted in toMail() only. The inbox row and the push carry a plain URL, never a signed link (a credential stored in a table). An admin gets plain URLs, because the sign-in link is refused for admins. --user narrows the audience and never bypasses it or the ledger.
