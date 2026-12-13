<?php

use App\Support\Bowl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('components.layouts.auth')] class extends Component
{
    public bool $sent = false;

    public function mount(): void
    {
        // The screen exists only while unverified — which is also what
        // licenses the unguarded poll on its root.
        if (Auth::user()->hasVerifiedEmail()) {
            $this->leave();
        }
    }

    /**
     * The poll's landing. The reader is standing at the door they just
     * knocked on — the mail click happens in ANOTHER tab (or another app
     * entirely), and this is how this one finds out. The flash means the
     * Home it lands on celebrates, in the installed app and the browser
     * alike; the redirect is also what ends the poll. On any other landing
     * — an intended URL, or /bowls — the flash dies unread, as it does behind
     * the mailed link (VerifyEmailController::landing()).
     */
    public function checkVerified(): void
    {
        if (! Auth::user()->hasVerifiedEmail()) {
            return;
        }

        session()->flash('verify.moment', true);

        $this->leave();
    }

    public function sendVerification(): void
    {
        if (Auth::user()->hasVerifiedEmail()) {
            $this->leave();

            return;
        }

        Auth::user()->sendEmailVerificationNotification();

        $this->sent = true;
    }

    /**
     * The one way out for a confirmed reader. An intended URL wins, as it
     * does everywhere. Without one the landing is Bowl::confirmationLanding()
     * — the answer the mailed sign-in-and-confirm link is minted from, so the
     * tab that waited and the tab that clicked agree: /bowls for somebody
     * seated in the bowl house, Home for everybody else. The bowl screen's
     * band opens this screen with a plain link that stores no intended URL,
     * and Home's onboarding and team picker are on no bowl path.
     *
     * Asked only on the way out, never on a waiting tick: the poll still
     * reads one row until the confirmation lands.
     */
    private function leave(): void
    {
        $this->redirectIntended(default: Bowl::confirmationLanding(Auth::user())->url(), navigate: true);
    }

    public function logout(\App\Livewire\Actions\Logout $logout): RedirectResponse
    {
        return $logout();
    }
}; ?>

{{-- 10s: this is the active waiting surface, but the wait it measures is
     "open the mail app, find the message, tap the link" — a 3s cadence
     spent twenty queries learning nothing while the reader read. It reads
     one row of our own database and the checkVerified redirect ends it.
     Livewire throttles background tabs. --}}
<div class="flex flex-col gap-6 text-center" wire:poll.10s="checkVerified">
    <x-auth-header
        title="Check your email"
        description="We sent a verification link to the address you signed up with. Click it and you're in."
    />

    @if ($sent)
        <flux:callout variant="success" icon="check-circle">
            A fresh link is on its way.
        </flux:callout>
    @endif

    <div class="flex flex-col items-center gap-3">
        <flux:button wire:click="sendVerification" variant="primary" class="w-full">
            Resend verification email
        </flux:button>

        <flux:button wire:click="logout" variant="subtle" class="w-full">
            Log out
        </flux:button>
    </div>
</div>
