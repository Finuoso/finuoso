<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the user has said back to a guidance rule — shaped like dashboard_widgets
 * rather than folded into user_settings.view_preferences as a JSON blob, because
 * a nudge carries per-item timestamps, counts and snooze dates that a blob would
 * make un-queryable.
 *
 * A row is written the first time a nudge is *shown*, not when the rule is
 * registered, so a user only accumulates rows for guidance they have actually
 * seen. No row at all means "never shown, nothing said" and is the normal state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_nudges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Matches a GuidanceRegistry::TYPES key. Deliberately not a foreign
            // key to anything: the rules are code, and a key whose rule is later
            // withdrawn must leave a harmless orphan rather than block the change.
            $table->string('key', 40);
            // open / dismissed / done — App\Models\UserNudge's STATE_* constants.
            $table->string('state', 12)->default('open');
            $table->date('snoozed_until')->nullable();
            $table->timestamp('last_shown_at')->nullable();
            $table->unsignedInteger('shown_count')->default(0);
            $table->json('context')->nullable();
            $table->timestamps();

            // One row per rule per user: the evaluator upserts on this pair.
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_nudges');
    }
};
