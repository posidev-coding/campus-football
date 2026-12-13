<?php

use App\Enums\ContentRating;
use App\Livewire\Concerns\CountsSignupFunnel;
use App\Models\Group;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.auth')] class extends Component
{
    use CountsSignupFunnel;

    public string $first_name = '';

    public string $last_name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * Pre-selected, not blank. This is a preference with a sensible middle, and
     * an unset radio group would make it feel like a required decision the user
     * has to research before they can sign up.
     */
    public string $content_rating = 'pg13';

    /**
     * The other signup door, counted onto the same funnel as the wizard.
     *
     * Loading this form is pressing a front door — somebody followed Sign up
     * or an invite here, and nothing renders it on a page they came to for
     * something else, which is what made the wizard's mount() a traffic
     * number. And it opens ON the email and password, so arriving is also
     * reaching the credentials. Without both, a week whose one signup came
     * through here read opened 0, credentials 0, registered 1 (CFB-110).
     *
     * mount() runs on the GET alone, never on the submit round trip.
     */
    public function mount(): void
    {
        $this->countSignupOpened();
        $this->countCredentialsReached();
    }

    /**
     * The group an invite link is walking this account into, read off the
     * intended URL the join screen parked — so the form says what the tap
     * was for instead of a generic pitch. Null for everyone else, and null
     * for a code that resolves to nothing: the join screen answers a dead
     * code with its own words, this one says nothing.
     */
    #[Computed]
    public function invitedTo(): ?string
    {
        $intended = session('url.intended');

        if (! is_string($intended) || preg_match('~/join/([A-Za-z0-9]{8})~', $intended, $match) !== 1) {
            return null;
        }

        return Group::query()->where('code', strtoupper($match[1]))->value('name');
    }

    public function register(): void
    {
        /*
         * No handle here anymore: nothing consumes it until Pick'em and chat
         * exist, so asking was a signup toll. Claiming lives on Account.
         */
        $validated = $this->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => ['required', 'string', 'confirmed', Rules\Password::defaults()],
            'content_rating' => ['required', Rule::enum(ContentRating::class)],
        ]);

        $validated['password'] = Hash::make($validated['password']);

        event(new Registered($user = User::create($validated)));

        Auth::login($user);

        /*
         * The default lands on Home with the team picker OPEN — the same
         * session-flash hand-off the overlay wizard makes (never a query
         * param: an install captures the tab URL, and a flag in the URL
         * reopened the picker on every launch of the installed app).
         * Without the hand-off, everyone arriving from the header's Sign up
         * button finished with zero teams and, because the tour needs
         * something to point at, never saw the tour either. An intended URL
         * still wins — the flash dies unread on that landing.
         */
        session()->flash('onboarding.moment', true);

        /*
         * An intended URL — the /join invite path, the PRIMARY acquisition
         * route — wins the redirect, and the flash above dies unread on
         * that landing. Park the moment DURABLY too: the onboarding
         * overlay promotes it back to a flash on the first Home visit
         * after they are seated in their friend's group, so an invited
         * user still gets the picker and, through it, the tour.
         */
        if (($intended = session('url.intended')) !== null && $intended !== route('home', absolute: false)) {
            session()->put('onboarding.pending', true);
        }

        $this->redirectIntended(default: route('home', absolute: false), navigate: true);
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header
        title="Get in the game"
        :description="$this->invitedTo !== null
            ? 'Create an account to take your seat in '.$this->invitedTo.'.'
            : 'Create an account and start making picks.'"
    />

    <x-auth-session-status class="text-center" :status="session('status')" />

    {{-- A front door, drawn for a thumb like the bowl's and the sign-in
         screen's: fields at 44px and the one action at 48. --}}
    <form wire:submit="register" class="flex flex-col gap-6">
        <div class="flex gap-3">
            <flux:input
                class:input="min-h-11"
                wire:model="first_name"
                label="First name"
                type="text"
                name="first_name"
                required
                autofocus
                autocomplete="given-name"
                class="flex-1"
            />

            <flux:input
                class:input="min-h-11"
                wire:model="last_name"
                label="Last name"
                type="text"
                name="last_name"
                required
                autocomplete="family-name"
                class="flex-1"
            />
        </div>

        <flux:input
            class:input="min-h-11"
            wire:model="email"
            label="Email address"
            type="email"
            name="email"
            required
            autocomplete="email"
            placeholder="you@example.com"
        />

        <flux:input
            class:input="min-h-11"
            wire:model="password"
            label="Password"
            type="password"
            name="password"
            required
            autocomplete="new-password"
            viewable
        />

        <flux:input
            class:input="min-h-11"
            wire:model="password_confirmation"
            label="Confirm password"
            type="password"
            name="password_confirmation"
            required
            autocomplete="new-password"
            viewable
        />

        {{-- Asked at registration rather than buried in settings, because it
             changes the voice of the product from the first screen — and
             because a person who would have wanted PG should never have to see
             the alternative first to discover the setting exists. --}}
        <flux:radio.group
            wire:model="content_rating"
            label="Trash talk"
            description="We roast your picks, your team and your record — never you. This sets how hot it runs."
            variant="cards"
            class="flex-col"
        >
            @foreach (ContentRating::cases() as $rating)
                {{-- Three parts, in the order they are read: the rating is the
                     shorthand people scan for, the sub-label says what it means
                     here, and the description says what it actually changes. --}}
                {{-- `label` AND the slot: the cards variant nests its
                     description inside an `if ($label)` branch, so passing only
                     a slot silently drops the description. The slot still wins
                     for what is displayed. --}}
                <flux:radio
                    :value="$rating->value"
                    :label="$rating->label()"
                    :description="$rating->description()"
                >
                    <span class="flex items-baseline gap-2">
                        <span class="font-medium">{{ $rating->label() }}</span>
                        <span class="text-sm text-zinc-500">{{ $rating->subLabel() }}</span>
                    </span>
                </flux:radio>
            @endforeach
        </flux:radio.group>

        <flux:button variant="primary" type="submit" wire:loading.attr="disabled" wire:target="register" class="min-h-12 w-full text-base">
            Create account
        </flux:button>
    </form>

    {{-- Before the "already have an account" row, because it belongs to the
         decision above it: somebody weighing whether to sign up is exactly the
         reader the page was written for, which is also why it is not behind
         `auth`. --}}
    <p class="text-center text-sm text-zinc-600 dark:text-zinc-400">
        <flux:link :href="route('privacy')" wire:navigate variant="subtle">What we record about you</flux:link>
    </p>

    <div class="text-center text-sm text-zinc-600 dark:text-zinc-400">
        Already have an account?
        <flux:link :href="route('login')" wire:navigate>Log in</flux:link>
    </div>
</div>
