<?php

namespace App\Console\Commands;

use App\Console\Concerns\SendsMemberMessage;
use App\Enums\SignInDestination;
use App\Models\Group;
use App\Models\User;
use App\Notifications\BowlGroupInvite;
use App\Support\Bowl;
use App\Support\MemberMessages;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The personal invite: "Pat Summitt invited you to Friends & Family", to the
 * people the group's owner picked and nobody else.
 *
 *   code    the private Bowl Group's 8-character code.
 *   --to    who to ask: emails or account ids, comma-separated. Required, so
 *           there is no way to send this to everybody.
 *   --dry   who would get it and on which channel. Sends nothing.
 *
 * ONE WRONG ADDRESS STOPS THE RUN with nothing sent. A typo quietly left out
 * is an invite the founder believes went, and it is worse than that here: the
 * same person would then get the general announcement instead.
 *
 * Run it before pickem:bowl-invite, which leaves alone everybody this wrote
 * to. The flow, the ledger and the budget are SendsMemberMessage's; the mail
 * is App\Notifications\BowlGroupInvite.
 */
class GroupInviteCommand extends Command
{
    use SendsMemberMessage;

    protected $signature = 'pickem:group-invite
                            {code : The private Bowl Group\'s code}
                            {--to= : Who to invite: emails or account ids, comma-separated}
                            {--dry : Print who would get it on which channel, and send nothing}';

    protected $description = 'Send a personal invite into one private Bowl Group to the people you name';

    private Group $group;

    /** @var list<int> */
    private array $invited = [];

    public function handle(): int
    {
        $code = Str::upper(trim((string) $this->argument('code')));

        $group = preg_match(SignInDestination::CODE_PATTERN, $code) === 1
            ? Group::query()->bowlGroups()->where('code', $code)->first()
            : null;

        if ($group === null) {
            $this->error("No Bowl Group has the code {$this->typed($code)}. Nothing sent.");

            return self::FAILURE;
        }

        $inviter = BowlGroupInvite::inviterFor($group);

        if ($inviter === null) {
            $this->error("{$this->typed($group->name)} has no owner, so there is nobody for the invite to be from. Nothing sent.");

            return self::FAILURE;
        }

        if (! Bowl::isOpen() && ! $this->option('dry')) {
            $this->error('Bowl Pick\'em is not open, so the button would land on "not open yet". Nothing sent. --dry still works.');

            return self::FAILURE;
        }

        $named = collect(explode(',', (string) $this->option('to')))
            ->map(fn (string $who): string => trim($who))
            ->filter()
            ->unique(fn (string $who): string => Str::lower($who))
            ->values();

        if ($named->isEmpty()) {
            $this->error('Name who to invite with --to=EMAIL,EMAIL. Nothing sent.');

            return self::FAILURE;
        }

        $accounts = $named->mapWithKeys(fn (string $who): array => [$who => $this->account($who)]);
        $unknown = $accounts->filter(fn (?User $user): bool => $user === null)->keys();

        if ($unknown->isNotEmpty()) {
            $this->error('No account matches '.$this->typed($unknown->implode(', ')).'. Nothing sent to anybody.');
            $this->line('Fix the address, or leave it out and text them the link: '.route('bowl.group', ['code' => $group->code]));

            return self::FAILURE;
        }

        $people = $accounts->unique(fn (User $user): int => $user->getKey());
        $members = $group->members()->pluck('users.id');

        $people->filter(fn (User $user): bool => $members->contains($user->getKey()))
            ->each(fn (User $user) => $this->line("Already in the group, so not invited: {$this->label($user)}"));

        $this->group = $group;
        $this->invited = $people->map(fn (User $user): int => $user->getKey())->diff($members)->values()->all();

        $this->line("From {$this->typed("{$inviter->first_name} {$inviter->last_name}")}, into {$this->typed($group->name)} (".route('bowl.group', ['code' => $group->code]).')');

        return $this->deliver();
    }

    protected function message(): string
    {
        return MemberMessages::BOWL_GROUP_INVITE;
    }

    protected function batchName(): string
    {
        return 'Bowl Group invites';
    }

    protected function audience(): Builder
    {
        return User::query()->whereKey($this->invited);
    }

    /** Never asked: the audience is exactly the people named. */
    protected function outside(User $user): string
    {
        return 'not one of the people named with --to';
    }

    protected function groupIds(): array
    {
        return [$this->group->getKey()];
    }
}
