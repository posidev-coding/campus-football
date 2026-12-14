<?php

namespace App\Console\Concerns;

use App\Jobs\Middleware\ThrottleMail;
use App\Jobs\SendMemberMessage;
use App\Models\User;
use App\Support\MemberMessages;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Queue\SyncQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * The one flow every once-per-reader message runs (bowl-pickem.md, slices 7
 * and 8): pickem:season-wrap, pickem:bowl-invite, pickem:group-invite over the
 * people it was given, and the bowl's scheduled pair, pickem:bowl-remind and
 * pickem:bowl-nudge.
 *
 *   --dry    print who would get what on which channel, and whether today's
 *            mail budget covers it. Sends nothing and claims nobody.
 *   --user   narrow the send to ONE account, by id or email, so a real mail
 *            can be read in a real inbox first. It narrows the audience and
 *            never widens it: an account outside the audience, or one that
 *            already has the message, is sent nothing and told why.
 *   (none)   send to everybody in the audience who does not have it yet.
 *
 * ONE PLAN, read twice. plan() decides each reader's channels; --dry prints
 * it and the real run queues exactly it, so a dry run cannot describe a send
 * the command would not make.
 *
 * A SECOND RUN SENDS NOTHING to anyone who already has the message: each
 * reader is claimed on the member_messages ledger BEFORE their job is
 * queued (MemberMessages::claim), the way AnnounceSlateResults claims a
 * slate before building its batch.
 *
 * Every mail is counted against the daily budget, because every job that
 * will mail carries ThrottleMail. Over budget, the tail is released to a
 * later day rather than dropped, and its link is minted then.
 *
 * Makes no upstream requests: the feed_runs row a real run writes reports
 * zero, and records that it happened.
 */
trait SendsMemberMessage
{
    use TracksFeedRun;

    /** One of MemberMessages' message names. */
    abstract protected function message(): string;

    /** What the batch is called on the queue dashboard. */
    abstract protected function batchName(): string;

    /**
     * Everybody this message is for.
     *
     * @return Builder<User>
     */
    abstract protected function audience(): Builder;

    /** Why an account is not in the audience, in a few words, for --user. */
    abstract protected function outside(User $user): string;

    /**
     * The Bowl Groups the message offers. Only the opening has any.
     *
     * @return list<int>
     */
    protected function groupIds(): array
    {
        return [];
    }

    /** The ledger name readers are claimed under: once a season, unless a message says otherwise. */
    protected function ledgerName(): string
    {
        return MemberMessages::key($this->message());
    }

    /** Whether this message is a mail and nothing else: no inbox row and no push. */
    protected function mailOnly(): bool
    {
        return false;
    }

    /** Why this reader gets no mail, in a few words, or null when they do. */
    protected function mailRefusal(User $user): ?string
    {
        return MemberMessages::mailRefusal($user);
    }

    /** The heading of the dry run's extra column, or null for none. */
    protected function detailHeading(): ?string
    {
        return null;
    }

    /** That column's cell for one reader. */
    protected function detail(User $user): string
    {
        return '';
    }

    protected function deliver(): int
    {
        $key = $this->ledgerName();
        $audience = $this->audience();
        // pickem:group-invite names its whole audience, so it has no --user.
        $who = $this->hasOption('user') ? $this->option('user') : null;

        if ($who !== null) {
            $user = $this->account((string) $who);

            if ($user === null) {
                $this->error('No account matches --user='.$this->typed((string) $who).'. Nothing sent.');

                return self::FAILURE;
            }

            if (! (clone $audience)->whereKey($user->getKey())->exists()) {
                $this->error("{$this->label($user)} is not in this message's audience: {$this->outside($user)}. Nothing sent.");

                return self::FAILURE;
            }

            $audience->whereKey($user->getKey());
        }

        $users = $audience->withExists('pushSubscriptions')->orderBy('users.id')->get();
        $already = MemberMessages::sent($key, $users->modelKeys());

        $plan = $users->map(fn (User $user): array => $this->plan($user, $already->get($user->getKey())));
        $sending = $plan->whereNull('sent_at')->values();
        $mails = $sending->where('mail', true)->count();

        if ($this->option('dry')) {
            $this->printPlan($plan);
        }

        $this->line(sprintf(
            '%d in the audience, %d already sent, %d to send: %d inbox, %d mail, %d push.',
            $plan->count(),
            $plan->count() - $sending->count(),
            $sending->count(),
            $this->mailOnly() ? 0 : $sending->count(),
            $mails,
            $sending->where('push', true)->count(),
        ));

        $this->printBudget($mails);

        if ($this->option('dry')) {
            $this->info('Dry run. Nothing sent and nobody claimed.');

            return self::SUCCESS;
        }

        $batchId = null;

        $queued = $this->trackRun($this->message(), null, function () use ($sending, $key, &$batchId): array {
            $result = $this->queue($sending, $key);
            $batchId = $result['batch_id'];

            return $result;
        });

        $queued === 0
            ? $this->info('Nobody to send to.')
            : $this->info("Queued {$queued} message(s). Batch {$batchId}.");

        return self::SUCCESS;
    }

    /**
     * Claim every reader, then queue the ones this run won.
     *
     * @param  Collection<int, array{user: User, sent_at: ?CarbonInterface, mail: bool, mail_note: ?string, push: bool}>  $sending
     * @return array{records: int, batch_id: ?string}
     */
    private function queue(Collection $sending, string $key): array
    {
        // Claimed one at a time: the row count of each insert is what says
        // THIS run won that reader, and a run racing this one gets zero.
        $claimed = $sending
            ->filter(fn (array $row): bool => MemberMessages::claim($row['user']->getKey(), $key))
            ->values();

        if ($claimed->isEmpty()) {
            return ['records' => 0, 'batch_id' => null];
        }

        $groupIds = $this->groupIds();

        try {
            $batch = Bus::batch(
                $claimed->map(fn (array $row) => new SendMemberMessage($row['user']->getKey(), $key, $row['mail'], $groupIds))->all()
            )
                ->name($this->batchName())
                // Bulk mail drains on `default`, never on `live` where a
                // game day's scores are waiting on a seconds-level pickup.
                ->onQueue('default')
                // One bad address must not cancel everybody after it.
                ->allowFailures()
                ->dispatch();
        } catch (Throwable $e) {
            /*
             * On a real queue a batch is queued whole or not at all, so a
             * throw here means nobody was queued — and a claim with no job
             * behind it would silence that reader for good. Give them back.
             *
             * NOT on the sync driver, where "dispatch" runs each job inline:
             * there a throw is one reader's send failing after others have
             * already gone out. That job settles its own claim
             * (SendMemberMessage), and giving everybody's back would mail
             * the ones who have it a second time on the next run.
             */
            if (! Queue::connection() instanceof SyncQueue) {
                MemberMessages::release($claimed->map(fn (array $row): int => $row['user']->getKey())->all(), $key);
            }

            throw $e;
        }

        return ['records' => $claimed->count(), 'batch_id' => $batch->id];
    }

    /**
     * One reader's send: when they were already sent it (or null), and the
     * channels they would hear it on. The inbox is not a column of this
     * array because it is not a decision about the reader: everybody gets
     * the row, or with mailOnly() nobody does.
     *
     * @return array{user: User, sent_at: ?CarbonInterface, mail: bool, mail_note: ?string, push: bool}
     */
    private function plan(User $user, ?CarbonInterface $sentAt): array
    {
        $refusal = $this->mailRefusal($user);

        return [
            'user' => $user,
            'sent_at' => $sentAt,
            'mail' => $refusal === null,
            'mail_note' => $refusal,
            'push' => ! $this->mailOnly() && $user->push_subscriptions_exists,
        ];
    }

    /**
     * @param  Collection<int, array{user: User, sent_at: ?CarbonInterface, mail: bool, mail_note: ?string, push: bool}>  $plan
     */
    private function printPlan(Collection $plan): void
    {
        $heading = $this->detailHeading();

        $this->table(
            array_filter(['Account', 'Sends', 'Inbox', 'Mail', 'Push', $heading]),
            $plan->map(function (array $row) use ($heading): array {
                $user = $row['user'];

                if ($row['sent_at'] !== null) {
                    $when = $row['sent_at']->setTimezone(config('cfb.timezone'))->format('M j, g:ia');

                    return array_slice([$this->label($user), "no: already sent {$when}", '-', '-', '-', '-'], 0, $heading === null ? 5 : 6);
                }

                $cells = [
                    $this->label($user),
                    'yes',
                    $this->mailOnly() ? 'no: mail only' : 'yes',
                    match (true) {
                        ! $row['mail'] => "no: {$row['mail_note']}",
                        // The sign-in link is refused for an admin, so theirs are ordinary links.
                        $user->isAdmin() => 'yes, plain links (admin)',
                        default => 'yes, sign-in links',
                    },
                    match (true) {
                        $this->mailOnly() => 'no: mail only',
                        $row['push'] => 'yes',
                        default => 'no: no device subscribed',
                    },
                ];

                return $heading === null ? $cells : [...$cells, $this->detail($user)];
            })->all(),
        );
    }

    /** Whether today's budget carries this many mails, said plainly either way. */
    private function printBudget(int $mails): void
    {
        $budget = (int) config('cfb.mail_daily_budget');
        $left = ThrottleMail::remaining();

        if ($left === null) {
            $this->line("Mail budget: none set (MAIL_DAILY_BUDGET is {$budget}), so no mail is counted or held back.");

            return;
        }

        if ($mails <= $left) {
            $this->line("Mail budget: {$budget} a day, {$left} left today. It covers the {$mails} mail(s) in this send.");

            return;
        }

        $over = $mails - $left;

        $this->warn("Mail budget: {$budget} a day, {$left} left today. It does NOT cover this send: {$over} of the {$mails} mail(s) would wait for a later day's budget.");
    }

    /** An account by id or by email address. */
    private function account(string $who): ?User
    {
        $who = trim($who);

        if (ctype_digit($who)) {
            return User::query()->find((int) $who);
        }

        return str_contains($who, '@')
            ? User::query()->where('email', Str::lower($who))->first()
            : null;
    }

    private function label(User $user): string
    {
        return $this->typed("#{$user->getKey()} {$user->first_name} {$user->last_name} <{$user->email}>");
    }

    /**
     * Text somebody typed — a name, a group's name — made safe to print.
     * The console reads `<info>…</info>` as markup, so a member who named
     * themself that way could restyle, or reword, the dry run a person reads
     * before deciding to send.
     */
    protected function typed(string $text): string
    {
        return OutputFormatter::escape($text);
    }
}
