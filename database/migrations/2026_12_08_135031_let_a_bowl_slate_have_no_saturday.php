<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A bowl slate has no Saturday (docs/plans/bowl-pickem.md, slice 4), and a
 * made-up one would be the default-for-missing-data bug: every weekly
 * reader keyed on `saturday` would take it for a Saturday card. NULL now
 * means exactly that — the house bowl slate, which every weekly sweep
 * leaves alone — and a weekly slate still always carries its Saturday.
 *
 * The (contest_id, saturday) unique stays: MySQL lets several NULLs share it,
 * so it still holds every weekly card to one Saturday and says nothing about
 * the bowl contest, whose one slate pickem:bowl-slate keeps single itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('slates', function (Blueprint $table) {
            $table->date('saturday')->nullable()->change();
        });
    }

    /**
     * Refuses rather than inventing a date: a slate with no Saturday cannot
     * be given one by a rollback, so a rollback with a bowl slate present is
     * stopped and the operator decides what happens to it.
     */
    public function down(): void
    {
        if (DB::table('slates')->whereNull('saturday')->exists()) {
            throw new RuntimeException('A slate with no Saturday exists (the bowl slate); it cannot be rolled back onto a NOT NULL column.');
        }

        Schema::table('slates', function (Blueprint $table) {
            $table->date('saturday')->nullable(false)->change();
        });
    }
};
