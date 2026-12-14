<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the number in `tiebreaker_total` was saved (the founder's tie rule,
 * 2026-12-13): two Bowl Pick'em entries level on points, on the guess and on
 * winners picked go to whoever guessed first. It cannot be read off
 * `updated_at`, which any write to the row moves.
 *
 * Bowl Pick'em's own: a weekly tie is shared, so a weekly entry leaves it null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('slate_entries', function (Blueprint $table) {
            $table->timestamp('tiebreaker_at')->nullable()->after('tiebreaker_total');
        });
    }

    public function down(): void
    {
        Schema::table('slate_entries', function (Blueprint $table) {
            $table->dropColumn('tiebreaker_at');
        });
    }
};
