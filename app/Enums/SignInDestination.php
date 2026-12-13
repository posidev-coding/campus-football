<?php

namespace App\Enums;

use App\Models\User;
use InvalidArgumentException;

/**
 * The fixed list of places an emailed sign-in link may land.
 *
 * A list rather than a URL in the link, on purpose: the link signs somebody in
 * and then redirects, and a redirect target carried in the URL is an open
 * redirect the moment any caller mints one from input. The signature stops a
 * reader editing the value; this list stops the app itself from minting a link
 * to anywhere that is not named here. A value not on the list — an old link
 * minted before a case was removed — is refused, never sent somewhere instead.
 *
 * BOWL may carry a Bowl Group code (bowl-pickem.md, slice 5): an existing
 * member who knocks on /bowls/{code} is mailed a link that lands back on that
 * same /bowls/{code} and seats them there. The code is a signed parameter of
 * its own, never part of a URL: it must match CODE_PATTERN or the link is
 * refused, the path is always built by route() here, and the bowl screen
 * looks the code up where it lands — a dead code says so on the page. No
 * other destination takes a code.
 *
 * GROUP_STANDINGS (slice 7) is the season thank-you's "See how the season
 * finished": the final standings of the reader's OWN weekly group. It
 * carries nothing at all — no code, no group id. The group is read off the
 * account the link signs in (User::seasonGroup()) at the moment it lands,
 * so there is no value in the link to edit, and a link can only ever open
 * the group its own account sits in. A member who has left every group
 * since the mail went out lands on Home: signed in, with nowhere more
 * specific that is theirs.
 */
enum SignInDestination: string
{
    case Home = 'home';

    case Bowl = 'bowl';

    case GroupStandings = 'group-standings';

    /** A group code as CreateGroup and BuildBowlSlate mint it: groups.code is char(8). */
    public const CODE_PATTERN = '/^[A-Z0-9]{8}$/';

    /**
     * Whether this destination may carry `$code`. Null is always allowed; a
     * code only on Bowl, and only in the shape a group code has.
     */
    public function accepts(?string $code): bool
    {
        if ($code === null) {
            return true;
        }

        return $this === self::Bowl && preg_match(self::CODE_PATTERN, $code) === 1;
    }

    /**
     * Where the link lands, as a path route() built. `$for` is the account
     * the link signs in; only GroupStandings reads it.
     *
     * @throws InvalidArgumentException for a code this destination does not accept
     */
    public function url(?string $code = null, ?User $for = null): string
    {
        if (! $this->accepts($code)) {
            throw new InvalidArgumentException("Destination {$this->value} does not take that code.");
        }

        return match ($this) {
            self::Home => route('home', absolute: false),
            self::Bowl => $code === null
                ? route('bowl', absolute: false)
                : route('bowl.group', ['code' => $code], absolute: false),
            self::GroupStandings => self::standingsOf($for),
        };
    }

    /**
     * The account's own weekly group, opened on its standings — or Home when
     * it has none. Never another group in its place.
     */
    private static function standingsOf(?User $for): string
    {
        $group = $for?->seasonGroup();

        return $group === null
            ? route('home', absolute: false)
            : route('pickem.group', ['group' => $group, 'view' => 'standings'], absolute: false);
    }
}
