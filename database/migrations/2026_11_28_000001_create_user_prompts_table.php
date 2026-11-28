<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each delivery of a sign-in prompt, and what the user said back to it.
 *
 * The opposite of user_nudges in one respect, and it is the reason this is its
 * own table: a guidance row only remembers an *answer* to a condition the app
 * works out again from the data every time, while a prompt has no condition to
 * re-read, so this row *is* the state. A prompt that has been answered for an
 * occurrence is finished, whatever the data says afterwards.
 *
 * `occurrence` names which time this is — '' for a prompt that happens once in
 * an account's life, a year or a version for one that comes round again — so a
 * prompt shown every November is one row per November rather than one row
 * re-opened. It is a non-null string because a unique index treats nulls as
 * distinct on both SQLite and MySQL, and null would let duplicates in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_prompts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A PromptRegistry::TYPES key; not a foreign key to anything, for the
            // user_nudges reason — a withdrawn prompt leaves a harmless orphan.
            $table->string('key', 40);
            $table->string('occurrence', 20)->default('');
            $table->timestamp('shown_at')->nullable();
            $table->unsignedInteger('shown_count')->default(0);
            // "Remind me later": held back until this moment, then free to show
            // at the next sign-in. Cleared by an answer.
            $table->timestamp('remind_at')->nullable();
            // acted / dismissed — App\Models\UserPrompt's ANSWER_* constants. Null
            // while unanswered, which is also what lets an ignored prompt return
            // at the next sign-in: walking past it was not an answer.
            $table->string('answer', 12)->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'key', 'occurrence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_prompts');
    }
};
