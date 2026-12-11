<?php

namespace App\Http\Controllers\Auth;

use App\Enums\SignInDestination;
use App\Models\User;
use App\Support\SignInLink;
use App\Support\Voice;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;

/**
 * Where an emailed sign-in link lands. See App\Support\SignInLink.
 *
 * GET never spends the link. It shows one button, and the POST behind it
 * spends it — mail scanners open every link in a message before the reader
 * does, and they do not submit forms. The one exception is a browser already
 * signed in to the link's own account: nobody is being signed in, so a
 * scanner cannot be the one opening it.
 *
 * Refusals come in a fixed order, cheapest and most certain first:
 * a signature that does not match is a 403 (somebody edited the URL); a
 * destination off the list is a 403 (never "somewhere else instead"); an
 * admin is a 403 (they sign in through the panel, with a password); a
 * code the destination does not take is a 403 (only Bowl takes one, and only
 * shaped like a group code — the bowl screen then looks it up where it lands,
 * so the redirect is always a path route() built, never a URL from input); an
 * expired link signs nobody in and lands on login, where a fresh one is one
 * tap away; a spent link signs nobody in and goes to its destination.
 *
 * The destination is always resolved for the link's OWN account, never for
 * whoever holds the browser: GroupStandings reads the group off that account
 * (SignInDestination), so a spent or forwarded link names a clubhouse whose
 * own seat check then answers a stranger with a 403.
 */
class SignInLinkController
{
    public function show(Request $request, User $user, string $nonce): View|RedirectResponse
    {
        $to = $this->destination($request, $user);

        if ($to instanceof RedirectResponse) {
            return $to;
        }

        if (SignInLink::spent($nonce)) {
            return redirect($to->url($this->code($request), $user));
        }

        if (Auth::id() === $user->getKey()) {
            return $this->signIn($request, $user, $nonce, $to);
        }

        return view('sign-in-link', [
            'line' => Voice::line('auth.link.confirm', ['name' => $user->first_name], $user),
            'action' => $request->fullUrl(),
        ]);
    }

    public function store(Request $request, User $user, string $nonce): RedirectResponse
    {
        $to = $this->destination($request, $user);

        if ($to instanceof RedirectResponse) {
            return $to;
        }

        return $this->signIn($request, $user, $nonce, $to);
    }

    /**
     * Spend the link and sign its account in.
     *
     * Confirming comes first: a reader holding the link has just proved they
     * own the inbox, so the first use confirms an unconfirmed address — and on
     * that first confirmation every other session of the account ends, so
     * whoever typed the address in somewhere else is not left signed in to it.
     * The session is then started fresh for the link's account, whoever was
     * signed in to this browser before.
     *
     * Ending the sessions is not enough on its own: a password set on an
     * unconfirmed account was set by somebody who never proved the inbox. If
     * it survived, whoever registered somebody else's address could let the
     * real owner confirm it, move in, and then sign straight back in with that
     * password. So the first confirmation by link clears it — the inbox owner
     * signs in by link from then on, and can set a password with a reset. A
     * CONFIRMED account's password is never touched here.
     */
    private function signIn(Request $request, User $user, string $nonce, SignInDestination $to): RedirectResponse
    {
        $expiresAt = Carbon::createFromTimestamp((int) $request->query('expires'));

        $landing = $to->url($this->code($request), $user);

        if (! SignInLink::claim($nonce, $user, $expiresAt)) {
            return redirect($landing);
        }

        $confirming = ! $user->hasVerifiedEmail();

        if ($confirming) {
            $user->markEmailAsVerified();

            event(new Verified($user));

            $user->forceFill(['password' => null]);

            SignInLink::endSessions($user);
        }

        $request->session()->invalidate();

        Auth::guard('web')->login($user, remember: true);

        $request->session()->regenerateToken();

        if ($confirming) {
            $request->session()->flash('verify.moment', true);
        }

        return redirect($landing);
    }

    /** The signed Bowl Group code, already checked by destination(). */
    private function code(Request $request): ?string
    {
        $code = $request->query('code');

        return is_string($code) ? $code : null;
    }

    private function destination(Request $request, User $user): SignInDestination|RedirectResponse
    {
        abort_unless(URL::hasCorrectSignature($request), 403);

        $to = SignInDestination::tryFrom((string) $request->query('to'));

        abort_if($to === null, 403);

        $code = $request->query('code');

        abort_unless($code === null || (is_string($code) && $to->accepts($code)), 403);

        abort_if($user->isAdmin(), 403);

        if (! URL::signatureHasNotExpired($request)) {
            return redirect()->route('login')->with('status', Voice::line('auth.link.expired', for: $user));
        }

        return $to;
    }
}
