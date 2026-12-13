{{--
    THE BOWL DOOR: three fields, one action, and the answer a held address
    gets. The server half is App\Livewire\Concerns\OpensBowlDoor, so every
    screen that includes this says and does the same thing.
--}}
<div class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-5 dark:border-zinc-700">
    @if ($linkSent)
        <div class="flex flex-col gap-2" data-bowl-link-sent>
            <p class="text-sm font-medium">{{ App\Support\Voice::line('bowl.door.sent') }}</p>
            <flux:link :href="route('login')" wire:navigate class="text-sm">Use your password instead</flux:link>
        </div>
    @else
        {{-- Three fields and ONE action. The names share a row
             at every width, so the button is on the first screen
             of a phone; fields are 44px and the button 48, the
             one thing on the screen drawn to be tapped. --}}
        <form wire:submit="enter" class="flex flex-col gap-4" data-bowl-door>
            <div class="grid grid-cols-2 gap-3">
                <flux:input wire:model="firstName" label="First name" required autocomplete="given-name" class:input="min-h-11" />
                <flux:input wire:model="lastName" label="Last name" required autocomplete="family-name" class:input="min-h-11" />
            </div>
            <flux:input wire:model="email" label="Email address" type="email" required autocomplete="email" placeholder="you@example.com" class:input="min-h-11" />
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="enter" class="min-h-12 w-full text-base">
                I'm in
            </flux:button>
            <p class="text-center text-xs text-zinc-500 dark:text-zinc-400" data-bowl-promise>{{ App\Support\Voice::line('bowl.door.promise') }}</p>
        </form>
    @endif
</div>
