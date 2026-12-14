<?php

namespace App\Jobs;

use App\Jobs\Middleware\ThrottleMail;
use App\Models\Group;
use App\Models\User;
use App\Notifications\BowlConfirmNudge;
use App\Notifications\BowlGroupInvite;
use App\Notifications\BowlInvite;
use App\Notifications\BowlReminder;
use App\Notifications\SeasonWrap;
use App\Support\BowlReminders;
use App\Support\MemberMessages;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

/**
 * One reader's member message: the season's thank-you, an invite, a bowl
 * game day's reminder or the confirmation nudge (bowl-pickem.md, slices 7
 * and 8).
 *
 * Per USER, so one bad address or one null costs that reader their message
 * and nobody else theirs — the newsletter's isolation, and the reason the
 * batch that dispatches these allows failures.
 *
 * Scalars only: the account and the Bowl Groups are re-read when the job
 * runs, which may be tomorrow.
 *
 * `Batchable` is explicit: Laravel's Queueable does NOT include it, and
 * `$this->batch()` on a job without it is a fatal at run time.
 */
class SendMemberMessage implements ShouldQueue
{
    use Batchable, Queueable;

    /** Must stay below the queue's `retry_after` (90s). */
    public int $timeout = 60;

    /**
     * ThrottleMail RELEASES an over-budget job, and a release still burns an
     * attempt: at the worker default (--tries=1) the tail of any send bigger
     * than the day's budget would be deleted, not delayed.
     */
    public int $tries = 5;

    /**
     * But an EXCEPTION is never retried on its own: a retry after a
     * half-finished send would put a second mail or a second inbox row in
     * front of somebody. What a failure leaves behind depends on where it
     * happened — see handle().
     */
    public int $maxExceptions = 1;

    /**
     * @param  string  $key  the ledger name the reader was claimed under
     *                       (MemberMessages::key()): which message, and
     *                       which season's
     * @param  bool  $mail  whether this reader is to be mailed, decided when
     *                      the send was planned — it is what puts the job
     *                      under the daily budget
     * @param  list<int>  $groupIds  the Bowl Groups the opening offers
     */
    public function __construct(
        public int $userId,
        public string $key,
        public bool $mail,
        public array $groupIds = [],
    ) {}

    /**
     * The daily mail budget, for a job that will mail and for no other: an
     * inbox row and a push cost the provider nothing, and holding them until
     * tomorrow behind a budget they do not spend would help nobody.
     *
     * The notification can only mail when this is true (its `mail` cap), so
     * no mail ever leaves from a job that skipped the budget.
     *
     * @return list<object>
     */
    public function middleware(): array
    {
        return $this->mail ? [new ThrottleMail] : [];
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $user = User::find($this->userId);

        // Gone between the plan and now — skipped, never stood in for.
        if ($user === null) {
            return;
        }

        /*
         * NO CLAIM, NO SEND. The command claims a reader before it queues
         * this job, and a failed mail gives the claim back (below) so the
         * command's next run can send to them. Without this check, somebody
         * who then ALSO retried the failed job would mail that reader twice;
         * with it, a job whose claim is gone is inert.
         */
        if (! MemberMessages::claimed($user->getKey(), $this->key)) {
            return;
        }

        $notification = match (Str::before($this->key, ':')) {
            MemberMessages::SEASON_WRAP => new SeasonWrap($this->mail),
            MemberMessages::BOWL_INVITE => new BowlInvite($this->mail, $this->groupIds),
            MemberMessages::BOWL_GROUP_INVITE => $this->groupInvite(),
            MemberMessages::BOWL_REMINDER => $this->bowlReminder($user),
            MemberMessages::BOWL_NUDGE => BowlReminders::closing($user)->isEmpty() ? null : new BowlConfirmNudge($this->mail),
        };

        // Nothing left to say: the group or its owner is gone, the games were
        // picked or kicked off, the address was confirmed. Nobody was told
        // anything, so the claim goes back.
        if ($notification === null) {
            MemberMessages::release([$user->getKey()], $this->key);

            return;
        }

        $channels = $notification->via($user);

        /*
         * The mail goes FIRST and on its own, because it is the one channel
         * likely to throw — and when it does, nothing has reached this
         * reader yet. So their claim goes back, and the next run of the
         * command sends to them again. A claim left standing over a send
         * that never happened would silence them for good while every later
         * run reported them as already sent.
         *
         * Anything that fails AFTER the mail leaves the claim alone: they
         * have the message, and a second run must not mail it twice. That
         * failed job should be read, not retried — a retry starts again
         * from the mail.
         */
        if (in_array('mail', $channels, true)) {
            try {
                $user->notifyNow($notification, ['mail']);
            } catch (Throwable $e) {
                MemberMessages::release([$user->getKey()], $this->key);

                throw $e;
            }
        }

        $rest = array_values(array_diff($channels, ['mail']));

        // An EMPTY list is not "no channels" to notifyNow(): it falls back to
        // via(), and a mail-only message would be mailed a second time.
        if ($rest !== []) {
            $user->notifyNow($notification, $rest);
        }
    }

    /**
     * The game day's reminder, counted now: null when this reader owes
     * nothing on that day any more. A job the mail budget held past kickoff
     * ends here instead of mailing about games that are locked.
     */
    private function bowlReminder(User $user): ?BowlReminder
    {
        $day = Str::after($this->key, ':');
        $owed = BowlReminders::owedOn($day, $user)->get($user->getKey());

        return $owed === null ? null : new BowlReminder($this->mail, $day, $owed);
    }

    /** The personal invite, re-read now: null when its group or its owner is gone. */
    private function groupInvite(): ?BowlGroupInvite
    {
        $group = Group::query()->bowlGroups()->whereKey($this->groupIds)->first();
        $inviter = $group === null ? null : BowlGroupInvite::inviterFor($group);

        return $inviter === null ? null : new BowlGroupInvite($this->mail, $group, $inviter);
    }
}
