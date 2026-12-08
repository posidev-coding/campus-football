<?php

namespace App\Enums;

/**
 * The fixed list of places an emailed sign-in link may land.
 *
 * A list rather than a URL in the link, on purpose: the link signs somebody in
 * and then redirects, and a redirect target carried in the URL is an open
 * redirect the moment any caller mints one from input. The signature stops a
 * reader editing the value; this list stops the app itself from minting a link
 * to anywhere that is not named here. A value not on the list — an old link
 * minted before a case was removed — is refused, never sent somewhere instead.
 */
enum SignInDestination: string
{
    case Home = 'home';

    public function url(): string
    {
        return match ($this) {
            self::Home => route('home', absolute: false),
        };
    }
}
