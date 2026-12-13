{{-- The invite's dry run: every ticked person, and what they would get.
     App\Filament\Resources\Users\Actions\InviteToBowlGroup decides it. --}}
<div class="flex flex-col gap-3" data-bowl-invite-plan>
    <p class="text-sm font-semibold">
        {{ $plan->where('mail', true)->count() }} by email, {{ $plan->where('sends', true)->where('mail', false)->count() }} in the app only, {{ $plan->where('sends', false)->count() }} skipped
    </p>

    <ul class="flex max-h-80 flex-col divide-y divide-gray-200 overflow-y-auto rounded-lg border border-gray-200 dark:divide-white/10 dark:border-white/10">
        @foreach ($plan as $row)
            <li class="flex flex-wrap items-baseline justify-between gap-x-4 px-3 py-2 text-sm" wire:key="invite-{{ $row['user']->id }}">
                <span class="min-w-0">
                    <span class="font-medium">{{ $row['user']->name }}</span>
                    <span class="break-all text-gray-500 dark:text-gray-400">{{ $row['user']->email }}</span>
                </span>
                <span @class(['text-gray-500 dark:text-gray-400' => ! $row['sends'], 'font-medium text-amber-700 dark:text-amber-400' => $row['sends'] && ! $row['mail']])>{{ $row['note'] }}</span>
            </li>
        @endforeach
    </ul>

    @if ($link !== null && $plan->contains(fn (array $row): bool => $row['sends'] && ! $row['mail']))
        <p class="text-sm">Text this to anybody marked "In the app only": <span class="font-medium break-all select-all">{{ $link }}</span></p>
    @endif
</div>
