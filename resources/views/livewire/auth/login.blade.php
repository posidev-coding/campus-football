<?php

use App\Actions\SendSignInLink;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Validate;
use Livewire\Component;

new #[Layout('components.layouts.auth')] class extends Component
{
    #[Validate('required|string|email')]
    public string $email = '';

    #[Validate('required|string')]
    public string $password = '';

    public bool $remember = false;

    /** The emailed-link answer is showing — the same answer for every address. */
    public bool $linkSent = false;

    public function login(): void
    {
        $this->validate();

        $this->ensureIsNotRateLimited();

        if (! Auth::attempt(['email' => $this->email, 'password' => $this->password], $this->remember)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => __('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        Session::regenerate();

        $this->redirectIntended(default: route('home', absolute: false), navigate: true);
    }

    /**
     * "Email me a sign-in link" — how an account with no password gets in on
     * a new device, and an option for any account.
     *
     * Deliberately ungated: a passwordless account must be able to sign in in
     * every season and with every flag off, or it is locked out of its own
     * account. The answer is the same whether or not the address has an
     * account; SendSignInLink says why and how.
     */
    public function sendLink(SendSignInLink $send): void
    {
        $this->linkSent = false;

        $this->validateOnly('email');

        $wait = $send->handle($this->email, request()->ip());

        if ($wait !== null) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', [
                    'seconds' => $wait,
                    'minutes' => ceil($wait / 60),
                ]),
            ]);
        }

        $this->linkSent = true;
    }

    protected function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout(request()));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    protected function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->email).'|'.request()->ip());
    }
}; ?>

<div class="flex flex-col gap-6">
    <x-auth-header
        title="Welcome back"
        description="Your picks aren't going to make themselves."
    />

    <x-auth-session-status class="text-center" :status="session('status')" />

    {{-- A front door, drawn for a thumb like the bowl's: fields at 44px, the
         one primary action at 48 and the way in without a password at 44.
         Flux draws a form at 40. --}}
    <form wire:submit="login" class="flex flex-col gap-6">
        <flux:input
            class:input="min-h-11"
            wire:model="email"
            label="Email address"
            type="email"
            name="email"
            required
            autofocus
            autocomplete="email"
            placeholder="you@example.com"
        />

        <div class="relative">
            <flux:input
                class:input="min-h-11"
                wire:model="password"
                label="Password"
                type="password"
                name="password"
                required
                autocomplete="current-password"
                viewable
            />

            @if (Route::has('password.request'))
                {{-- 20px of type; its `::after` makes the target 44 and
                     stops short of the field above and the one below. --}}
                <flux:link
                    class="absolute end-0 top-0 text-sm after:absolute after:-inset-x-2 after:-inset-y-3"
                    :href="route('password.request')"
                    wire:navigate
                >
                    Forgot password?
                </flux:link>
            @endif
        </div>

        <flux:checkbox wire:model="remember" label="Keep me logged in" />

        <flux:button variant="primary" type="submit" wire:loading.attr="disabled" wire:target="login" class="min-h-12 w-full text-base">
            Log in
        </flux:button>
    </form>

    {{-- No password needed: the link goes to the address typed above. The
         status below is the one answer for every address, member or not. --}}
    <div class="flex flex-col gap-3" data-sign-in-link-form>
        <flux:separator text="or" />

        <flux:button type="button" wire:click="sendLink" wire:loading.attr="disabled" wire:target="sendLink" class="min-h-11 w-full">
            Email me a sign-in link
        </flux:button>

        @if ($linkSent)
            <x-auth-session-status
                class="text-center"
                data-sign-in-link-sent
                :status="Voice::line('auth.link.sent', ['minutes' => SignInLink::REQUESTED_MINUTES])"
            />
        @endif
    </div>

    <div class="text-center text-sm text-zinc-600 dark:text-zinc-400">
        New here?
        {{-- The bowl door is the sign-up while the bowl pick'em is open. --}}
        <flux:link :href="App\Support\Bowl::isOpen() ? route('bowl') : route('register')" wire:navigate>Create an account</flux:link>
    </div>
</div>
