<?php

namespace App\Exceptions;

use Exception;

/**
 * A bowl write from somebody the bowl pick'em is not open to yet: BOWL_OPEN
 * is off (or the postseason is not in view) and they are not an admin, or
 * the bowl house has not been built. Nothing was written. The screen shows
 * its plain "not open yet" page, through Voice. Developer message only.
 */
class BowlNotOpen extends Exception
{
    public function __construct(string $why = 'The bowl pick\'em is not open to this reader yet.')
    {
        parent::__construct($why);
    }
}
