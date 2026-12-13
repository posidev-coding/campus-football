<?php

namespace App\Console\Commands;

use App\Console\Concerns\SendsMemberMessage;
use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\User;
use App\Support\Bowl;
use App\Support\MemberMessages;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The opening (docs/plans/bowl-pickem.md, slice 7b): "Bowl Pick'em is open."
 * Sent once, by a person, to every account that was not asked in already:
 * the people pickem:group-invite wrote to, and anybody in a Bowl Group, are
 * left alone (MemberMessages::bowlInviteAudience), and the run says who.
 *
 *   --dry     who would get it and on which channel, which Bowl Groups it
 *             offers, and whether today's mail budget covers it. Sends
 *             nothing.
 *   --user    one account only, by id or email, so the real mail can be read
 *             in a real inbox first.
 *   --groups  the codes of the Bowl Groups to offer a button for, in order.
 *             The merge deleted the old private groups, so the app does not
 *             know who was Friends & Family and who was UT Work; the founder
 *             names his two and people sort themselves.
 *
 * REFUSES TO SEND TO EVERYBODY WHILE THE BOWL IS CLOSED. The mail's button
 * lands on /bowls, and with Bowl::isOpen() false that page says "not open
 * yet" — to every member at once. --dry and --user still work, so the
 * message can be read and rehearsed before the switch is thrown.
 *
 * A code that is not a Bowl Group's stops the run, dry or not: a group
 * silently left out of the opening is not a mistake anybody would notice
 * until the mail was in every inbox.
 *
 * The flow, the ledger that stops a second send, and the budget are
 * App\Console\Concerns\SendsMemberMessage; the message is
 * App\Notifications\BowlInvite.
 */
class BowlInviteCommand extends Command
{
    use SendsMemberMessage;

    protected $signature = 'pickem:bowl-invite
                            {--dry : Print who would get what on which channel, and send nothing}
                            {--user= : Send to this one account only, by id or email}
                            {--groups= : Bowl Group codes to offer a button for, comma-separated, in order}';

    protected $description = 'Send "Bowl Pick\'em is open" to every account not already invited to a private group';

    /** @var Collection<int, Group> the Bowl Groups named with --groups, in order */
    private Collection $groups;

    public function handle(): int
    {
        $groups = $this->namedGroups();

        if ($groups === null) {
            return self::FAILURE;
        }

        $this->groups = $groups;

        $open = Bowl::isOpen();
        $everybody = ! $this->option('dry') && $this->option('user') === null;

        if ($everybody && ! $open) {
            $this->error('Bowl Pick\'em is not open, so this would mail every member a door that says "not open yet". Nothing sent. --dry and --user still work.');

            return self::FAILURE;
        }

        if (! $open) {
            $this->warn('Bowl Pick\'em is not open. A send to everybody is refused until it is.');
        }

        $this->line('Buttons: Bowl Pick\'em ('.route('bowl').')'.$groups->map(
            fn (Group $group): string => ', '.$this->typed($group->name).' ('.route('bowl.group', ['code' => $group->code]).')'
        )->implode(''));

        if ($groups->isEmpty()) {
            $this->line('No Bowl Groups named. Pass --groups=CODE,CODE to offer a button and a share link for each.');
        }

        $this->printAskedIn();

        return $this->deliver();
    }

    protected function message(): string
    {
        return MemberMessages::BOWL_INVITE;
    }

    protected function batchName(): string
    {
        return 'Bowl Pick\'em is open';
    }

    protected function audience(): Builder
    {
        return MemberMessages::bowlInviteAudience();
    }

    protected function outside(User $user): string
    {
        return 'already invited to a private group, or in one';
    }

    /** Who this send leaves alone: counted always, named on a dry run. */
    private function printAskedIn(): void
    {
        $skipped = MemberMessages::askedIn()->orderBy('users.id')->get();

        $this->line("Skipping {$skipped->count()} already invited to a private group, or in one.");

        if ($this->option('dry')) {
            $skipped->each(fn (User $user) => $this->line('  '.$this->label($user)));
        }
    }

    protected function groupIds(): array
    {
        return $this->groups->map(fn (Group $group): int => $group->getKey())->all();
    }

    /**
     * The Bowl Groups behind --groups, in the order given — or null, having
     * said why, when any code is not a Bowl Group's. Bowl Groups only: the
     * bowl house and a weekly group both read as "no such Bowl Group",
     * exactly as they do on /bowls/{code}.
     *
     * @return Collection<int, Group>|null
     */
    private function namedGroups(): ?Collection
    {
        $codes = collect(explode(',', (string) $this->option('groups')))
            ->map(fn (string $code): string => Str::upper(trim($code)))
            ->filter()
            ->unique()
            ->values();

        if ($codes->isEmpty()) {
            return collect();
        }

        $shaped = $codes->filter(fn (string $code): bool => preg_match(SignInDestination::CODE_PATTERN, $code) === 1);

        $found = Group::query()->bowlGroups()->whereIn('code', $shaped->all())->get()->keyBy('code');

        $missing = $codes->reject(fn (string $code): bool => $found->has($code));

        if ($missing->isNotEmpty()) {
            $this->error('No Bowl Group has the code '.$this->typed($missing->implode(', ')).'. Nothing sent.');

            return null;
        }

        return $codes->map(fn (string $code): Group => $found->get($code))->values();
    }
}
