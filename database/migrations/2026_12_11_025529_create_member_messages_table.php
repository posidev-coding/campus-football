<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who has been sent which one-off member message (bowl-pickem.md, slice 7).
 *
 * The app has no broadcast tool: the season's thank-you and the bowl opening
 * are each sent once, by a command a person runs. A row here is the CLAIM
 * that makes a second run send nothing — written before the batch is
 * dispatched, the way `results_announced_at` claims a slate's announcement,
 * and unique on (user_id, message) so two runs racing each other cannot both
 * take the same reader.
 *
 * `message` is the message's own name and its season ("season-wrap:2026"),
 * so next year's thank-you is not blocked by this year's row. Named `message`
 * and not `key`: KEY is a reserved word, and an unbackticked one in a raw
 * select is a syntax error, not a wrong answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('message', 40);
            $table->timestamp('created_at');

            // The claim. Leads with user_id, which is also what the cascade walks.
            $table->unique(['user_id', 'message']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_messages');
    }
};
