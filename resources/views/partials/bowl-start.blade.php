{{--
    Start a Bowl Group. The server half is App\Livewire\Concerns\StartsBowlGroup.

    Expects $pitch. `folded` is the Standings tab's: one row under the boards
    that opens into the form, so it never outweighs the standings. An address
    ending in #bowl-start arrives with it open. The focus waits a moment because
    x-show reveals the field on a timer, and a hidden field takes no focus.
--}}
@php $folded ??= false; @endphp

<form
    wire:submit="createGroup"
    wire:key="bowl-start"
    x-data="{ open: window.location.hash === '#bowl-start' }"
    @class([
        'flex flex-col rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900' => $folded,
        'flex flex-col gap-3 rounded-2xl bg-zinc-900 p-4 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset' => ! $folded,
    ])
    data-bowl-start="{{ $folded ? 'folded' : 'open' }}"
>
    @if ($folded)
        <button
            type="button"
            x-on:click="open = ! open; if (open) setTimeout(() => $root.querySelector('input').focus(), 50)"
            aria-expanded="false"
            x-bind:aria-expanded="open"
            aria-controls="bowl-start-form"
            class="focus-ring flex w-full items-center gap-3 rounded-xl p-3.5 text-start"
        >
            <span class="flex size-10 shrink-0 items-center justify-center rounded-full border border-dashed border-zinc-400 text-zinc-600 dark:border-zinc-600 dark:text-zinc-300" aria-hidden="true">
                <flux:icon name="plus" variant="mini" />
            </span>
            <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                <span class="text-base leading-tight font-bold">Start your own group</span>
                <span class="text-sm leading-snug text-pretty text-zinc-600 dark:text-zinc-300" data-bowl-start-pitch>{{ $pitch }}</span>
            </span>
            <flux:icon name="chevron-down" variant="micro" class="shrink-0 text-zinc-500 transition-transform dark:text-zinc-400" x-bind:class="open && 'rotate-180'" />
        </button>
    @else
        <div class="flex flex-col gap-1">
            <h2 class="text-base leading-tight font-bold">Start your own group</h2>
            <p class="text-sm text-zinc-300" data-bowl-start-pitch>{{ $pitch }}</p>
        </div>
    @endif

    <div id="bowl-start-form" @class(['flex flex-col gap-3', 'px-3.5 pb-3.5' => $folded]) @if ($folded) x-show="open" x-cloak @endif>
        <flux:input wire:model="groupName" aria-label="Group name" placeholder="Group name" maxlength="{{ App\Actions\CreateBowlGroup::MAX_NAME }}" required class:input="min-h-11" />

        @error('groupName')
            <p class="text-sm font-medium" role="alert">{{ $message }}</p>
        @enderror

        <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createGroup" class="min-h-11 w-full text-base">
            Create group
        </flux:button>
    </div>
</form>
