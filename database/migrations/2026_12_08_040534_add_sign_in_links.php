<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sign in by emailed link (bowl pick'em, slice 3).
 *
 * `users.password` becomes nullable, and NULL means the account HAS no
 * password — never a random hash standing in for one, which would be the
 * default-for-missing-data bug in a place nobody could see it.
 *
 * `users.session_epoch` is what ends an account's other sessions. Sessions
 * live in Redis, which cannot list a user's sessions, and the framework's
 * AuthenticateSession skips an account with no password. So each new session
 * carries the epoch it signed in under (StampSessionEpoch) and EndStaleSessions
 * signs out any whose stamp no longer matches. NULL — every account until a
 * link first confirms it — means nothing is ever ended.
 *
 * `sign_in_link_uses` makes a link single-use. A signed URL is stateless, so
 * the nonce inside it is recorded here the one time it signs somebody in; the
 * primary key is the claim. Rows outlive nothing: they are pruned once the
 * link they burned has expired anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
            $table->string('session_epoch', 40)->nullable()->after('remember_token');
        });

        Schema::create('sign_in_link_uses', function (Blueprint $table) {
            $table->string('nonce', 40)->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('used_at');
            $table->timestamp('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sign_in_link_uses');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('session_epoch');
            $table->string('password')->nullable(false)->change();
        });
    }
};
