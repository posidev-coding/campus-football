<?php

namespace App\Exceptions;

use Exception;

/**
 * A bowl pick from somebody whose entry has stopped counting: their email is
 * still unconfirmed past Bowl::CONFIRMATION_DAYS after joining. Confirming
 * puts them straight back on — the screen says that one thing, through
 * Voice. Developer message only.
 */
class BowlEntryUnconfirmed extends Exception
{
    public function __construct()
    {
        parent::__construct('This bowl entry does not count until the email is confirmed.');
    }
}
