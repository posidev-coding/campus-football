<?php

use App\Actions\CreateBowlGroup;
use App\Actions\EnterBowlDoor;
use App\Actions\JoinBowl;
use App\Enums\SignInDestination;
use App\Exceptions\BowlNotOpen;
use App\Models\Group;
use App\Support\Bowl;
use App\Support\Voice;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * BOWL PICK'EM — /bowl and /bowl/{CODE} (bowl-pickem.md, slice 5).
 *
 * This slice is the door and the seat; slice 6 makes it the one screen
 * (picks, standings, groups as three tabs). What lives here now:
 *
 *  - NOT OPEN: while Bowl::isOpen() is false, everybody but a signed-in
 *    admin reads one plain line, and nothing on the screen writes — the
 *    actions refuse on the same answer, so a forged call writes nothing
 *    either. The admin gets the real thing to start groups before opening.
 *  - A GUEST gets the door: first name, last name, email, one button
 *    (EnterBowlDoor). A new address is signed in with `remember` and lands
 *    back here seated; a held address is mailed a sign-in link that lands
 *    back on this same URL, and is offered the password instead.
 *  - SIGNED IN: there is no door. They are seated on arrival — the house,
 *    and the Bowl Group when the code is live. That is also how an
 *    existing member's emailed link seats them: it signs them in and lands
 *    here (SignInDestination::Bowl).
 *  - A DEAD CODE says so on the page and is never a 404; the reader can
 *    still play. The code is looked up as a Bowl Group and nothing else, so
 *    no code ever seats anybody in a weekly group.
 *
 * Seating on a GET is the plan's "signed in already: they are seated". Its
 * worst case is a forged link seating a signed-in reader in a Bowl Group
 * whose code the forger already holds — the same thing sharing the link
 * does.
 */
new class extends Component
{
    /**
     * The /bowl/{code} code as it arrived, upper-cased; looked up, never
     * trusted. Named apart from My Picks' editable `code` field, because
     * SearchLockedPropertiesTest sweeps locked names across every view.
     */
    #[Locked]
    public ?string $arrivedCode = null;

    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    public string $groupName = '';

    /** The held-address answer is showing. */
    public bool $linkSent = false;

    public function mount(?string $code = null): void
    {
        $this->arrivedCode = $code === null ? null : Str::upper(trim($code));

        if ($this->available && auth()->check()) {
            $this->seat();
        }
    }

    /** Everybody once open; a signed-in admin before. */
    #[Computed]
    public function available(): bool
    {
        return Bowl::availableTo(auth()->user());
    }

    #[Computed]
    public function house(): ?Group
    {
        return Bowl::house();
    }

    /** The live Bowl Group behind the code — never the house, never a weekly group. */
    #[Computed]
    public function bowlGroup(): ?Group
    {
        if ($this->arrivedCode === null || preg_match(SignInDestination::CODE_PATTERN, $this->arrivedCode) !== 1) {
            return null;
        }

        return Group::query()->bowlGroups()->where('code', $this->arrivedCode)->first();
    }

    /** A code came, and it is neither a live Bowl Group nor the house's own. */
    #[Computed]
    public function deadCode(): bool
    {
        return $this->arrivedCode !== null
            && $this->bowlGroup === null
            && $this->arrivedCode !== $this->house?->code;
    }

    /** @return Collection<int, Group> the reader's own Bowl Groups, by name */
    #[Computed]
    public function myGroups(): Collection
    {
        $user = auth()->user();

        return $user === null ? collect() : Group::query()
            ->bowlGroups()
            ->whereHas('memberships', fn ($seat) => $seat->where('user_id', $user->id))
            ->orderBy('name')
            ->get();
    }

    #[Computed]
    public function seated(): bool
    {
        return auth()->check() && $this->house !== null && Bowl::seatOf(auth()->user(), $this->house) !== null;
    }

    /** This screen's own URL, built from the live group only. */
    private function here(): string
    {
        return $this->bowlGroup === null
            ? route('bowl', absolute: false)
            : route('bowl.group', ['code' => $this->bowlGroup->code], absolute: false);
    }

    private function seat(): void
    {
        try {
            app(JoinBowl::class)->handle(auth()->user(), $this->bowlGroup);
        } catch (BowlNotOpen) {
            // No house built yet: the screen says so to the admin.
        }

        unset($this->seated, $this->myGroups);
    }

    public function enter(EnterBowlDoor $door): void
    {
        if (auth()->check()) {
            $this->seat();

            return;
        }

        $this->linkSent = false;

        $this->validate([
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $result = $door->handle($this->firstName, $this->lastName, $this->email, request()->ip(), $this->bowlGroup);

        if ($result['outcome'] === EnterBowlDoor::WAIT) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', [
                    'seconds' => $result['wait'],
                    'minutes' => ceil($result['wait'] / 60),
                ]),
            ]);
        }

        if ($result['outcome'] === EnterBowlDoor::CLOSED) {
            throw ValidationException::withMessages(['email' => Voice::line('bowl.closed')]);
        }

        if ($result['outcome'] === EnterBowlDoor::LINK_SENT) {
            // The password route back lands here too.
            session()->put('url.intended', $this->here());
            $this->linkSent = true;

            return;
        }

        Auth::login($result['user'], remember: true);
        Session::regenerate();

        $this->redirect($this->here(), navigate: true);
    }

    public function createGroup(CreateBowlGroup $create): void
    {
        abort_unless(auth()->check(), 403);

        $this->validate(['groupName' => ['required', 'string', 'max:'.CreateBowlGroup::MAX_NAME]]);

        try {
            $group = $create->handle(auth()->user(), $this->groupName);
        } catch (BowlNotOpen) {
            throw ValidationException::withMessages(['groupName' => Voice::line('bowl.closed')]);
        }

        session()->flash('status', Voice::line('bowl.groups.created', ['group' => $group->name]));

        $this->redirectRoute('bowl.group', ['code' => $group->code], navigate: true);
    }
}; ?>

<div class="flex flex-col gap-5 md:mx-auto md:w-full md:max-w-2xl" data-bowl>
    <h1 class="sr-only">Bowl Pick'em</h1>

    @if (! $this->available)
        {{-- Plain on purpose: nothing behind it, nothing to tap. --}}
        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-closed>
            <flux:heading size="lg">Bowl Pick'em</flux:heading>
            <flux:subheading>{{ Voice::line('bowl.closed') }}</flux:subheading>
        </div>
    @elseif ($this->house === null)
        {{-- Only an admin can be standing here with no house built. --}}
        <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-no-house>
            <flux:heading size="lg">Bowl Pick'em</flux:heading>
            <flux:subheading>No bowl slate yet. Build it with <code>pickem:bowl-slate --force</code>, then come back.</flux:subheading>
        </div>
    @else
        @if (session('status'))
            <p class="text-sm font-medium text-green-700 dark:text-green-400">{{ session('status') }}</p>
        @endif

        @if ($this->deadCode)
            <div class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm dark:border-amber-700 dark:bg-amber-950/40" data-bowl-dead-code>
                {{ Voice::line('bowl.door.dead') }}
            </div>
        @endif

        @guest
            <div class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
                <div class="flex flex-col gap-1">
                    <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}</flux:heading>
                    <flux:subheading>
                        {{ $this->bowlGroup === null
                            ? Voice::line('bowl.pitch')
                            : Voice::line('bowl.pitch_group', ['group' => $this->bowlGroup->name]) }}
                    </flux:subheading>
                </div>

                @if ($linkSent)
                    <div class="flex flex-col gap-2" data-bowl-link-sent>
                        <p class="text-sm font-medium">{{ Voice::line('bowl.door.sent') }}</p>
                        <flux:link :href="route('login')" wire:navigate class="text-sm">Use your password instead</flux:link>
                    </div>
                @else
                    <form wire:submit="enter" class="flex flex-col gap-4" data-bowl-door>
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <flux:input wire:model="firstName" label="First name" required autocomplete="given-name" />
                            <flux:input wire:model="lastName" label="Last name" required autocomplete="family-name" />
                        </div>
                        <flux:input wire:model="email" label="Email address" type="email" required autocomplete="email" placeholder="you@example.com" />
                        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="enter" class="w-full">
                            I'm in
                        </flux:button>
                    </form>
                @endif
            </div>
        @else
            <div class="rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-seated>
                <flux:heading size="lg">{{ $this->bowlGroup?->name ?? "Bowl Pick'em" }}</flux:heading>
                <flux:subheading>
                    {{ $this->bowlGroup === null
                        ? Voice::line('bowl.seated')
                        : Voice::line('bowl.seated_group', ['group' => $this->bowlGroup->name]) }}
                </flux:subheading>
            </div>

            @foreach ($this->myGroups as $group)
                <div wire:key="bowl-group-{{ $group->id }}" class="flex flex-col gap-2" data-bowl-group="{{ $group->code }}">
                    <p class="text-sm font-bold">{{ $group->name }}</p>
                    {{-- No templates: InviteTemplates is the weekly pitch (the
                         spread, a weekly deadline) and says nothing true about
                         a Bowl Group. Link, share sheet, code and QR only. --}}
                    <x-invite-panel
                        :url="route('bowl.group', ['code' => $group->code])"
                        :code="$group->code"
                        :title="$group->name"
                        :share-text="Voice::line('bowl.pitch_group', ['group' => $group->name])"
                        :templates="[]"
                    />
                </div>
            @endforeach

            <form wire:submit="createGroup" class="flex flex-col gap-3 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700" data-bowl-start>
                <div class="flex flex-col gap-1">
                    <flux:heading>Start a group</flux:heading>
                    <flux:subheading>{{ Voice::line('bowl.groups.start') }}</flux:subheading>
                </div>
                <flux:input wire:model="groupName" label="Group name" maxlength="{{ CreateBowlGroup::MAX_NAME }}" required />
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createGroup" class="self-start">
                    Start a group
                </flux:button>
            </form>
        @endguest
    @endif
</div>
