<?php

use App\Enums\ContestMode;
use App\Enums\SignInDestination;
use App\Support\Bowl;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The browser tab's off-ramp after a verify click, shown only to readers the
 * server knows run the installed app (VerifyEmailController branches here on
 * User::hasInstalled()). Its one job is to END this tab well: say what the
 * tap did, then point at the home screen — which is why it wears the auth
 * layout. Full app chrome would invite staying in the browser, and the auth
 * layout is the established interstitial frame, Back control included.
 *
 * Android link capturing can land this same screen INSIDE the app, where
 * coaching would be nonsense — the two bodies below split that by stylesheet
 * (data-install-only / data-standalone-only), never by JS, so neither can
 * flash before Alpine boots.
 */
new #[Layout('components.layouts.auth')] class extends Component
{
    public function mount(): void
    {
        // This screen must never claim a verification that has not happened.
        if (! auth()->user()->hasVerifiedEmail()) {
            $this->redirect(route('verification.notice'), navigate: true);
        }
    }

    /**
     * Where both exits lead: Bowl::confirmationLanding(), the one answer
     * every landing after a confirmation asks. /bowls for somebody seated in
     * the bowl house, Home for everybody else — VerifyEmailController sends
     * the reader who is NOT installed to the same place directly.
     */
    #[Computed]
    public function landing(): SignInDestination
    {
        return Bowl::confirmationLanding(auth()->user());
    }

    /**
     * What the tap just did, under the title. For somebody seated in the
     * bowl house that is the standings line (their picks are what it was
     * for); for everybody else, that the account is kept. Neither names a
     * Tallboy: the grant landed, and the page no longer advertises it.
     */
    #[Computed]
    public function outcomeKey(): string
    {
        return $this->landing === SignInDestination::Bowl
            ? 'verify.landing.bowl'
            : 'verify.landing.reward';
    }

    /** The button names the place it goes. Plain, like its sibling: it never jokes. */
    #[Computed]
    public function landingLabel(): string
    {
        return $this->landing === SignInDestination::Bowl
            ? 'Go to '.ContestMode::Bowl->label()
            : 'Go to Home';
    }
}; ?>

<div class="flex flex-col gap-6 text-center">
    <flux:icon.check-badge class="mx-auto size-10 text-emerald-500 dark:text-emerald-400" />

    <x-auth-header
        :title="App\Support\Voice::line('verify.landing.title')"
        :description="App\Support\Voice::line($this->outcomeKey)"
    />

    {{-- The browser tab: coach back to the icon, with a quiet way to stay.
         Hidden inside the installed app by the data-install-only pair. --}}
    <div data-install-only class="flex flex-col gap-4">
        <p class="text-sm text-zinc-600 dark:text-zinc-400">
            {{ App\Support\Voice::line('verify.landing.body') }}
        </p>

        {{-- Plain affordance, deliberately subdued: the coaching above is
             the point, this is the escape hatch. --}}
        <flux:link :href="url($this->landing->url())" wire:navigate class="text-sm" data-verified-exit="browser">
            Continue in browser
        </flux:link>
    </div>

    {{-- Android link capture landed the click inside the app itself:
         nothing to coach, one tap home — or to /bowls, for a bowl player. --}}
    <div data-standalone-only class="flex flex-col gap-4">
        <p class="text-sm text-zinc-600 dark:text-zinc-400">
            {{ App\Support\Voice::line('verify.landing.body_app') }}
        </p>

        <flux:button :href="url($this->landing->url())" wire:navigate variant="primary" class="w-full" data-verified-exit="app">
            {{ $this->landingLabel }}
        </flux:button>
    </div>
</div>
