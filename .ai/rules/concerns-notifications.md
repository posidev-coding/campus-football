---
paths:
  - 'app/Support/MemberMessages.php,app/Jobs/SendMemberMessage.php,app/Console/Concerns/SendsMemberMessage.php,app/Notifications/MemberMessageNotification.php'
---

# Concerns Notifications

## A one-off member message is claimed before it is queued, and its sign-in links live only in the mail
pickem:season-wrap and pickem:bowl-invite claim each reader on member_messages (unique user_id + message) BEFORE queueing, and the job sends nothing without that claim, so a second run or a retried job cannot send twice. The job sends mail first and alone: a mail that throws gives the claim back; a failure after it keeps the claim. Do not make the notification ShouldQueue: the mail would leave from a second job outside ThrottleMail. SignInLink URLs are minted in toMail() only. The inbox row and the push carry a plain URL, never a signed link (a credential stored in a table). An admin gets plain URLs, because the sign-in link is refused for admins. --user narrows the audience and never bypasses it or the ledger. pickem:group-invite (2026-12-13) is the personal invite into one Bowl Group: its own ledger name, `--to` required, and one unknown address stops the whole run. The admin Users list's bulk action (`InviteToBowlGroup`) RUNS that command by account id, for groups the signed-in admin started; never give the panel a send of its own. The opening skips everybody it wrote to and anybody in a Bowl Group (`MemberMessages::bowlInviteAudience`), but never for a seat in the bowl house alone. A name somebody typed goes through `BowlGroupInvite::plain()` before it enters a line of Markdown.
