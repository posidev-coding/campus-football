<?php

namespace App\Actions;

use App\Enums\SignInDestination;
use App\Jobs\Middleware\ThrottleMail;
use App\Models\Group;
use App\Models\User;
use App\Support\Bowl;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * THE BOWL DOOR: first name, last name, email, one button
 * (bowl-pickem.md, slice 5). Three answers:
 *
 *  - An address nobody holds: an account is created with NO password (null,
 *    never a random hash), `Registered` fires — CountRegistration counts it,
 *    and the one sign-in-and-confirm mail goes out behind them — and they are
 *    seated. The screen signs them in with `remember`; they are picking.
 *  - An address somebody holds: nobody is signed in here. A sign-in link
 *    goes to that inbox through SendSignInLink, landing back on this same
 *    door and seating them there. This is what makes a second account
 *    impossible for an existing member.
 *  - Not open to this reader: nothing is created, nobody is seated.
 *
 * The answer does differ by whether the address has an account — the
 * locked design signs a new address straight in, so it cannot not. What
 * bounds that, and the mail a stranger's address can be sent, are the named
 * limits below, counted on EVERY submission before anything is looked up,
 * plus the mail budget: a new account's confirmation mail is counted with
 * ThrottleMail::count(), and an existing address's link is counted by
 * MailSignInLink, behind SendSignInLink's own per-address and per-IP limits.
 */
class EnterBowlDoor
{
    public const SEATED = 'seated';

    public const LINK_SENT = 'link-sent';

    public const WAIT = 'wait';

    public const CLOSED = 'closed';

    /** Spelled-out constants: a derived window has failed open here before. */
    public const PER_ADDRESS = 3;

    public const ADDRESS_WINDOW_SECONDS = 900;

    public const PER_IP = 10;

    public const IP_WINDOW_SECONDS = 3600;

    public function __construct(private JoinBowl $join, private SendSignInLink $sendLink) {}

    /**
     * `$bowlGroup` is the live Bowl Group behind the code the reader came
     * with, already looked up by the screen — never the raw input — so a
     * mailed link only ever carries a code that resolved.
     *
     * @return array{outcome: string, user: ?User, wait: ?int}
     */
    public function handle(string $firstName, string $lastName, string $email, ?string $ip, ?Group $bowlGroup = null): array
    {
        // The door is for guests, and a guest is never an admin: before
        // opening there is no door at all.
        if (! Bowl::isOpen() || Bowl::house() === null) {
            return ['outcome' => self::CLOSED, 'user' => null, 'wait' => null];
        }

        $email = Str::lower(trim($email));

        $limits = [
            'bowl-door:address:'.hash('sha256', $email) => [self::PER_ADDRESS, self::ADDRESS_WINDOW_SECONDS],
            'bowl-door:ip:'.($ip ?? 'unknown') => [self::PER_IP, self::IP_WINDOW_SECONDS],
        ];

        foreach ($limits as $key => [$attempts]) {
            if (RateLimiter::tooManyAttempts($key, $attempts)) {
                return ['outcome' => self::WAIT, 'user' => null, 'wait' => RateLimiter::availableIn($key)];
            }
        }

        foreach ($limits as $key => [, $window]) {
            RateLimiter::hit($key, $window);
        }

        if (User::query()->where('email', $email)->exists()) {
            return $this->mailLink($email, $ip, $bowlGroup);
        }

        try {
            $user = DB::transaction(function () use ($firstName, $lastName, $email, $bowlGroup) {
                $user = User::query()->create([
                    'first_name' => trim($firstName),
                    'last_name' => trim($lastName),
                    'email' => $email,
                    'password' => null,
                ]);

                $this->join->handle($user, $bowlGroup);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody took the address between the lookup and the insert:
            // it is held now, so it is answered the way a held one is.
            return $this->mailLink($email, $ip, $bowlGroup);
        }

        // Seated BEFORE Registered, so the confirmation mail it triggers
        // finds the house seat and lands its link on /bowls.
        ThrottleMail::count();

        event(new Registered($user));

        return ['outcome' => self::SEATED, 'user' => $user, 'wait' => null];
    }

    /** @return array{outcome: string, user: null, wait: ?int} */
    private function mailLink(string $email, ?string $ip, ?Group $bowlGroup): array
    {
        $wait = $this->sendLink->handle($email, $ip, SignInDestination::Bowl, $bowlGroup?->code);

        return $wait === null
            ? ['outcome' => self::LINK_SENT, 'user' => null, 'wait' => null]
            : ['outcome' => self::WAIT, 'user' => null, 'wait' => $wait];
    }
}
