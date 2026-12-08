<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * pickem:bowl-slate stopped rather than guess: the final CFP release is not
 * in `rankings`, a playoff note names no round it knows, there is no
 * postseason row, or the house contest is not the one thing it should be.
 *
 * An operator message, printed by the command and recorded on the run's
 * feed_runs row. No player ever reads it.
 */
class BowlSlateRefused extends RuntimeException {}
