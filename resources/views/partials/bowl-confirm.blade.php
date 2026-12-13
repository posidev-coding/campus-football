@if (! auth()->user()->hasVerifiedEmail())
    {{-- ONE band, and it cannot be waved away: inside the
         window it names the deadline, past it it says the
         one thing left to do. verify-callout owns the poll
         and the resend; the key remounts it when the window
         closes, because a child's props are not reactive. --}}
    <div data-bowl-confirm="{{ $this->counts ? 'window' : 'lapsed' }}">
        <livewire:verify-callout
            :body-key="$this->counts ? 'bowl.confirm.window' : 'bowl.confirm.lapsed'"
            :body-replace="['deadline' => (string) $this->deadlineLabel]"
            :dismissable="false"
            :wire:key="'bowl-confirm-'.($this->counts ? 'window' : 'lapsed')"
            @email-verified="$refresh"
        />
    </div>
@endif
