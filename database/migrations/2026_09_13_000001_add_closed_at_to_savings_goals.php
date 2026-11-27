<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A savings goal that has served its purpose.
 *
 * Until now the feature had no terminal state but `destroy()`: a finished goal
 * either sat at *Fully funded* for ever — still in the roll-up sentence, still
 * ordered by a date that had passed, its balance still banded by
 * PaymentCapacityService as money that could be drawn on — or it was deleted
 * outright and the record went with it.
 *
 * Three things about the shape.
 *
 * **`closed_at`, not a boolean, and not a SavingsGoalStatus case.** One column,
 * one truth — the enactment_items.completed_at idiom, and the date is worth
 * keeping, since "finished Sep 2026" is most of what the Finished section says.
 * It is emphatically *not* a fourth case on App\Enums\SavingsGoalStatus: that
 * enum is derived arithmetic (funded share against elapsed share) and this is a
 * stored fact about the world, so a Finished case would be a value no
 * comparison in status() can produce and barClass() would have to answer for a
 * goal that no longer draws a bar.
 *
 * **`closed_spent` and `closed_note` are frozen at write time**, the
 * enactment_items.source_label reasoning one level along. The note records what
 * the money went to *as it was named that day*, with no foreign key, so closing
 * a goal against a debt that is later deleted still reads correctly a year on.
 * `closed_spent` is what left; whatever remains stays in `current_amount` as the
 * leftover, so the two halves still describe the balance the goal was closed at.
 *
 * **Nothing is deleted.** Closing detaches a goal's linked accounts (frozen
 * first — App\Services\AccountLinkReleaser::releaseGoal) and takes the row out
 * of every live query, but the ledger is untouched and the goal is still there
 * to read. See the close-out rule in docs/savings-goal-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('started_on');
            $table->decimal('closed_spent', 12, 2)->nullable()->after('closed_at');
            $table->string('closed_note', 120)->nullable()->after('closed_spent');

            // Every live reader now asks for whereNull('closed_at') on top of
            // the user scope, which is the pair worth indexing.
            $table->index(['user_id', 'closed_at']);
        });
    }

    public function down(): void
    {
        Schema::table('savings_goals', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'closed_at']);
            $table->dropColumn(['closed_at', 'closed_spent', 'closed_note']);
        });
    }
};
