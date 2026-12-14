<?php

namespace App\Exceptions;

use Exception;

/**
 * A tiebreaker guess from somebody who has picked no game. A pick is what
 * puts a person on the standings, and a guess is not one. Developer message
 * only.
 */
class NoBowlEntry extends Exception
{
    public function __construct()
    {
        parent::__construct('A tiebreaker guess needs a bowl entry, and a first pick is what makes one.');
    }
}
