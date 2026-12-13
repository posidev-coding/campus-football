{{-- Start a Bowl Group. The server half is App\Livewire\Concerns\StartsBowlGroup. Expects $pitch. --}}
<form wire:submit="createGroup" wire:key="bowl-start" class="flex flex-col gap-3 rounded-2xl bg-zinc-900 p-4 text-white dark:ring-1 dark:ring-white/10 dark:ring-inset" data-bowl-start>
    <div class="flex flex-col gap-1">
        <h2 class="text-base leading-tight font-bold">Play your own people</h2>
        <p class="text-sm text-zinc-300" data-bowl-start-pitch>{{ $pitch }}</p>
    </div>

    <flux:input wire:model="groupName" aria-label="Group name" placeholder="Group name" maxlength="{{ App\Actions\CreateBowlGroup::MAX_NAME }}" required class:input="min-h-11" />

    @error('groupName')
        <p class="text-sm font-medium" role="alert">{{ $message }}</p>
    @enderror

    <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="createGroup" class="min-h-11 w-full text-base">
        Start a group
    </flux:button>
</form>
