<?php

namespace Tests\Unit;

use App\Enums\BulkAction;
use App\Enums\BulkSkipReason;
use App\Models\User;
use App\Support\BulkEditResult;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * The copy and the contract of a bulk edit, without a database.
 *
 * LedgerBulkTest proves the writes land; this proves the *sentence* is right,
 * which is the half a reader actually sees. A batch that applies 47 of 50 and
 * says "Categorized 50" is a lie that surfaces weeks later as a category that
 * never took, so the wording is pinned rather than left to drift.
 */
class BulkActionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // SetCategory's rule scopes its exists() to the signed-in user, exactly as
        // TransactionController::category() does, so building the rule set needs a
        // user. make() rather than create(): nothing here touches the database, and
        // this stays a unit test about copy and contract.
        Auth::setUser(User::factory()->make(['id' => 1]));
    }

    public function test_every_action_states_a_label_and_a_verb(): void
    {
        foreach (BulkAction::cases() as $action) {
            $this->assertNotSame('', $action->label(), $action->value);
            $this->assertNotSame('', $action->verb(), $action->value);
        }
    }

    /**
     * Each action's payload rules mirror the single-row endpoint it generalizes,
     * so a rule can never be looser fifty rows at a time than one at a time.
     */
    public function test_each_action_declares_the_payload_it_needs(): void
    {
        $this->assertArrayHasKey('category_id', BulkAction::SetCategory->rules());
        $this->assertArrayHasKey('payee', BulkAction::SetPayee->rules());
        $this->assertArrayHasKey('cleared', BulkAction::SetCleared->rules());
        $this->assertSame([], BulkAction::Delete->rules());
    }

    /**
     * `present` rather than `required` on the category: null is a real answer —
     * "— Uncategorized —" is a choice a reader makes on purpose — while an absent
     * key is still a malformed request.
     */
    public function test_a_null_category_is_a_valid_answer_but_a_missing_one_is_not(): void
    {
        $rules = BulkAction::SetCategory->rules()['category_id'];

        $this->assertContains('present', $rules);
        $this->assertContains('nullable', $rules);
        $this->assertNotContains('required', $rules);
    }

    public function test_only_categorizing_can_skip_rows(): void
    {
        $this->assertSame(
            [BulkSkipReason::Transfer->value, BulkSkipReason::Split->value],
            array_keys(BulkAction::SetCategory->skips()),
        );

        // A transfer's name is only where it starts, so a rename reaches one.
        $this->assertSame([], BulkAction::SetPayee->skips());
        // Clearing is a fact about a row whatever kind it is, and a delete that
        // refused transfers could not undo a bad import.
        $this->assertSame([], BulkAction::SetCleared->skips());
        $this->assertSame([], BulkAction::Delete->skips());
    }

    public function test_a_clean_batch_reads_as_one_plain_sentence(): void
    {
        $this->assertSame(
            'Categorized 47 transactions',
            (new BulkEditResult(BulkAction::SetCategory, 47))->message(),
        );
    }

    public function test_one_row_is_not_pluralised(): void
    {
        $this->assertSame(
            'Deleted 1 transaction',
            (new BulkEditResult(BulkAction::Delete, 1))->message(),
        );
    }

    public function test_skipped_rows_are_counted_and_named(): void
    {
        $result = new BulkEditResult(BulkAction::SetCategory, 47, ['transfer' => 2, 'split' => 1]);

        $this->assertSame(3, $result->skippedCount());
        $this->assertSame(
            'Categorized 47 transactions · skipped 3 (2 transfers, 1 split)',
            $result->message(),
        );
    }

    /**
     * The all-skipped case must not read as a success with a zero in it —
     * "Categorized 0 transactions" invites the reader to wonder what broke.
     */
    public function test_a_batch_that_changed_nothing_says_so(): void
    {
        $this->assertSame(
            'Nothing to change · skipped 2 (2 transfers)',
            (new BulkEditResult(BulkAction::SetPayee, 0, ['transfer' => 2]))->message(),
        );
    }

    /** The peer note: rows removed from a ledger the reader is not looking at. */
    public function test_a_note_is_appended_to_the_sentence(): void
    {
        $this->assertSame(
            'Deleted 5 transactions · 1 transfer also removed the matching entry in the other account',
            (new BulkEditResult(
                BulkAction::Delete,
                5,
                [],
                '1 transfer also removed the matching entry in the other account',
            ))->message(),
        );
    }

    public function test_skip_reasons_pluralise_their_own_nouns(): void
    {
        $this->assertSame('1 transfer', BulkSkipReason::Transfer->label(1));
        $this->assertSame('2 transfers', BulkSkipReason::Transfer->label(2));
        $this->assertSame('1 split', BulkSkipReason::Split->label(1));
        $this->assertSame('3 splits', BulkSkipReason::Split->label(3));
    }

    public function test_the_response_shape_carries_what_the_page_needs(): void
    {
        $result = (new BulkEditResult(BulkAction::SetCleared, 4))->toArray();

        $this->assertSame(4, $result['applied']);
        $this->assertSame('Marked 4 transactions', $result['message']);
        $this->assertArrayHasKey('skipped', $result);
    }
}
