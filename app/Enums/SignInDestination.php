<?php

namespace App\Enums;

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
 * member who knocks on /bowl/{code} is mailed a link that lands back on that
 * same /bowl/{code} and seats them there. The code is a signed parameter of
 * its own, never part of a URL: it must match CODE_PATTERN or the link is
 * refused, the path is always built by route() here, and the bowl screen
 * looks the code up where it lands — a dead code says so on the page. No
 * other destination takes a code.
 */
enum SignInDestination: string
{
    case Home = 'home';

    case Bowl = 'bowl';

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
     * @throws InvalidArgumentException for a code this destination does not accept
     */
    public function url(?string $code = null): string
    {
        if (! $this->accepts($code)) {
            throw new InvalidArgumentException("Destination {$this->value} does not take that code.");
        }

        return match ($this) {
            self::Home => route('home', absolute: false),
            self::Bowl => $code === null
                ? route('bowl', absolute: false)
                : route('bowl.group', ['code' => $code], absolute: false),
        };
    }
}
