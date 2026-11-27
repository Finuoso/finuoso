<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Follow-ups: the things a reader has to go and do in the world after applying
 * a debt plan or a retirement strategy, so that the records the app just wrote
 * are actually true.
 *
 * **Nothing may compute from a row in this table.** No calculator, projector,
 * capacity tier, health score or funding band reads it, and a tick moves no
 * figure on any page. That is not an oversight to be tidied up later — it is
 * the whole reason the feature is allowed to exist. The debt Overview
 * deliberately refuses to offer a button for cutting spending, on the grounds
 * that "a control that only *recorded* the intention would be a plan to spend
 * less rather than spending less"; a follow-up escapes that objection only by
 * being inert. The moment a tick improves a forecast, this table has become
 * the thing that comment rejects. See docs/enactment-rules.md.
 *
 * Four choices worth stating:
 *
 * - **Morph-lite, and deliberately no foreign key.** The app has no polymorphic
 *   relations, it has type-string + id pairs that degrade quietly
 *   (`insurance_line_items`, `debt_plan_actions.type`). Here the absent FK also
 *   carries meaning: deleting a plan must *not* erase the record that you still
 *   owe someone a phone call. Nothing dereferences `source_id` for display —
 *   `source_label` is the frozen name.
 * - **The sentence is frozen at write time.** An applied plan stays live and
 *   editable, so re-deriving the text later would silently rewrite a promise
 *   the reader agreed to on a date. Same reasoning as `user_nudges.context`,
 *   and as AccountLinkReleaser freezing a linked value on release. The one
 *   thing *not* frozen is who to deal with, which is derived from `kind` so
 *   improving that sentence improves it everywhere.
 * - **`completed_at` rather than a boolean.** One column, one truth — the
 *   `snoozed_until` / `applied_at` precedent.
 * - **No amount column.** Every figure is already inside `title`. A numeric
 *   column would be an invitation to total or rank these, which is exactly the
 *   arithmetic the first paragraph forbids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enactment_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('source_type', 24);
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_label', 60);

            $table->string('kind', 24);
            $table->string('subject', 120);
            $table->string('title', 200);
            $table->text('detail')->nullable();
            $table->date('due_on')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);

            $table->timestamp('applied_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            // The page's own query: this user's open items, oldest batch first.
            $table->index(['user_id', 'completed_at', 'applied_at']);
            // Superseding on re-apply, and the card on a plan's own tab.
            $table->index(['user_id', 'source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enactment_items');
    }
};
