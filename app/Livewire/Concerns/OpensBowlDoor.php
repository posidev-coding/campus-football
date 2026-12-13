<?php

namespace App\Livewire\Concerns;

use App\Actions\EnterBowlDoor;
use App\Models\Group;
use App\Support\Voice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

/**
 * The bowl door's server half: first name, last name, email and one button,
 * through EnterBowlDoor. `partials/bowl-door` is the markup. A new address
 * is signed in with `remember` and lands on {@see here()}; a held address
 * is mailed a sign-in link.
 *
 * Used beside PlaysBowl, whose seat() answers a reader who turns out to be
 * signed in already.
 */
trait OpensBowlDoor
{
    public string $firstName = '';

    public string $lastName = '';

    public string $email = '';

    /** The held-address answer is showing. */
    public bool $linkSent = false;

    /** The Bowl Group this door also opens. None, unless the screen came by a group's link. */
    protected function doorGroup(): ?Group
    {
        return null;
    }

    /** Where somebody who comes through the door lands. */
    protected function here(): string
    {
        return route('bowl', absolute: false);
    }

    public function enter(EnterBowlDoor $door): void
    {
        if (auth()->check()) {
            $this->seat($this->doorGroup());

            return;
        }

        $this->linkSent = false;

        $this->validate([
            'firstName' => ['required', 'string', 'max:255'],
            'lastName' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $result = $door->handle($this->firstName, $this->lastName, $this->email, request()->ip(), $this->doorGroup());

        if ($result['outcome'] === EnterBowlDoor::WAIT) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', [
                    'seconds' => $result['wait'],
                    'minutes' => ceil($result['wait'] / 60),
                ]),
            ]);
        }

        if ($result['outcome'] === EnterBowlDoor::CLOSED) {
            throw ValidationException::withMessages(['email' => Voice::line('bowl.closed')]);
        }

        if ($result['outcome'] === EnterBowlDoor::LINK_SENT) {
            // The password route back lands here too.
            session()->put('url.intended', $this->here());
            $this->linkSent = true;

            return;
        }

        Auth::login($result['user'], remember: true);
        Session::regenerate();

        $this->redirect($this->here(), navigate: true);
    }
}
