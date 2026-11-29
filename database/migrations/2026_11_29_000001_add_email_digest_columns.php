<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The email digest (finuoso:send-digest, docs/prompt-rules.md).
 *
 * - `users.last_sign_in_at`: who has gone quiet. The digest mails only them,
 *   since anyone signing in already sees every nudge and prompt in the app.
 *   Stamped by App\Listeners\StampLastSignIn on every web sign-in.
 * - `user_settings.digest_emails`: the opt-out, a column beside
 *   `release_emails` and `bank_emails` for the reason those are, and separate
 *   from `guidance.enabled` because silencing an inbox and silencing a banner
 *   are different asks.
 * - `emailed_at` on both delivery tables: when this rule, or this occurrence
 *   of this prompt, last went out by email, so the digest never repeats itself
 *   faster than the in-app surfaces would.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('last_sign_in_at')->nullable();
        });

        Schema::table('user_settings', function (Blueprint $table) {
            $table->boolean('digest_emails')->default(true)->after('bank_emails');
        });

        Schema::table('user_nudges', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable();
        });

        Schema::table('user_prompts', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_prompts', fn (Blueprint $table) => $table->dropColumn('emailed_at'));
        Schema::table('user_nudges', fn (Blueprint $table) => $table->dropColumn('emailed_at'));
        Schema::table('user_settings', fn (Blueprint $table) => $table->dropColumn('digest_emails'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('last_sign_in_at'));
    }
};
