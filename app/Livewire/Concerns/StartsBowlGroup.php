<?php

namespace App\Livewire\Concerns;

use App\Actions\CreateBowlGroup;
use App\Exceptions\BowlNotOpen;
use App\Support\Voice;
use Illuminate\Validation\ValidationException;

/**
 * "Start a group": the server half of `partials/bowl-start`. It lands on the
 * new group's standings, where its link is, from whichever screen asked.
 */
trait StartsBowlGroup
{
    public string $groupName = '';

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

        // The new group's standings, where its link is.
        $this->redirectRoute('bowl.standings', ['group' => $group->code], navigate: true);
    }
}
