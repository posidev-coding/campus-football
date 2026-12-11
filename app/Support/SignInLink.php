<?php

namespace App\Support;

use App\Enums\SignInDestination;
use App\Models\SignInLinkUse;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The emailed link that signs a person in to their own account, ONCE.
 *
 * A temporary signed URL over the account, a random nonce and a destination
 * from a fixed list. The signature stops anybody editing the account or the
 * destination; the nonce is what makes it single-use. Slice 7 mails these to
 * members, and members forward mail — a forwarded link that still worked would
 * hand the account to whoever it was forwarded to. So the first use records
 * the nonce (claim()), and every later opening, in any browser, signs nobody
 * in and only goes to the destination.
 *
 * Minting writes nothing: a bulk mail of a thousand links costs no rows, and
 * only a link somebody actually uses leaves one behind.
 *
 * Opening the link does NOT spend it — App\Http\Controllers\Auth\SignInLinkController
 * shows a "Sign me in" button and spends it on that POST, because mail
 * scanners open every link in a message before the reader does, and a
 * single-use link opened by a scanner is a dead link by the time the person
 * taps it.
 */
final class SignInLink
{
    /** A link the reader just asked for on the login screen. */
    public const REQUESTED_MINUTES = 60;

    /**
     * A link mailed to the reader unasked: the sign-up confirmation, its
     * resend, the day-11 warning, and slice 7's member messages. Seven days,
     * the length of the bowl confirmation window, so a confirmation mail never
     * dies before the deadline it is about.
     */
    public const MAILED_DAYS = 7;

    /** The session key a signed-in session carries its account's epoch under. */
    public const EPOCH_KEY = 'auth.session_epoch';

    /** `$code` is a Bowl Group code, for SignInDestination::Bowl only. */
    public static function requested(User $user, SignInDestination $to = SignInDestination::Home, ?string $code = null): string
    {
        return self::mint($user, $to, now()->addMinutes(self::REQUESTED_MINUTES), $code);
    }

    public static function mailed(User $user, SignInDestination $to = SignInDestination::Home, ?string $code = null): string
    {
        return self::mint($user, $to, now()->addDays(self::MAILED_DAYS), $code);
    }

    /**
     * Spend a link. True for exactly one caller per nonce, ever: the primary
     * key on `nonce` makes a second insert a zero-row no-op, so two taps racing
     * each other cannot both sign somebody in.
     */
    public static function claim(string $nonce, User $user, CarbonInterface $expiresAt): bool
    {
        return SignInLinkUse::query()->insertOrIgnore([
            'nonce' => $nonce,
            'user_id' => $user->getKey(),
            'used_at' => now(),
            'expires_at' => $expiresAt,
        ]) === 1;
    }

    public static function spent(string $nonce): bool
    {
        return SignInLinkUse::query()->whereKey($nonce)->exists();
    }

    /**
     * Sign the account out everywhere it is signed in.
     *
     * A new epoch makes every existing session's stamp stale, and
     * EndStaleSessions signs those out on their next request. A new remember
     * token kills every "keep me logged in" cookie, which would otherwise
     * sign the same browser straight back in and stamp it with the new epoch.
     * Whoever signs in AFTER this call is stamped with the new epoch by
     * StampSessionEpoch and stays signed in.
     */
    public static function endSessions(User $user): void
    {
        $user->forceFill(['session_epoch' => Str::random(40)]);
        $user->setRememberToken(Str::random(60));
        $user->save();
    }

    /**
     * @throws InvalidArgumentException for a code the destination does not take —
     *                                  the app never mints a link it would refuse
     */
    private static function mint(User $user, SignInDestination $to, CarbonInterface $expiresAt, ?string $code = null): string
    {
        if (! $to->accepts($code)) {
            throw new InvalidArgumentException("Refusing to mint a {$to->value} link with that code.");
        }

        return URL::temporarySignedRoute('sign-in.link', $expiresAt, array_filter([
            'user' => $user->getKey(),
            'nonce' => Str::random(40),
            'to' => $to->value,
            'code' => $code,
        ], fn ($value) => $value !== null));
    }
}
