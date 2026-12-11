<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bowl Pick'em's line stopped being frozen once (decided 2026-12-11). It
 * moves with the book until kickoff, and the Undercard's upset bonus is
 * graded against the CLOSING line, read from ESPN after the game is final.
 *
 * `line_closed_at` says the line on this row IS that closing line: settled,
 * and never rewritten again. Null means the line can still move, or the
 * close has not been read yet — and BowlMode pays no upset bonus against a
 * line that is not closed, so a bonus is never paid and then taken back.
 *
 * Weekly slates never set it: their line is frozen at publish.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('slate_games', function (Blueprint $table) {
            $table->timestamp('line_closed_at')->nullable()->after('odds_captured_at');
        });
    }

    public function down(): void
    {
        Schema::table('slate_games', function (Blueprint $table) {
            $table->dropColumn('line_closed_at');
        });
    }
};
