<?php

namespace Tests\Unit;

use App\Enums\FundingGap;
use Tests\TestCase;

class FundingGapTest extends TestCase
{
    public function test_every_case_carries_copy_a_severity_and_a_reachable_fix(): void
    {
        foreach (FundingGap::cases() as $gap) {
            $this->assertNotSame('', $gap->message(2026), $gap->value.' has no message');
            $this->assertNotSame('', $gap->actionLabel(2026), $gap->value.' has no action');
            $this->assertContains($gap->alertClass(), ['alert-info', 'alert-warning', 'alert-secondary']);
            // route() throws on an unknown name, which is the assertion.
            $this->assertNotSame('', route($gap->actionRoute()));
        }
    }

    public function test_every_state_about_the_budget_names_the_year(): void
    {
        // Which year is the whole of these three sentences — a budget is annual
        // and the reader may be looking at any of them. Unlinked is excluded on
        // purpose: it is about a link, which no year qualifies.
        foreach ([FundingGap::NoBudget, FundingGap::LinkedNoBudget, FundingGap::LinkedUnbudgeted] as $gap) {
            $this->assertStringContainsString('2026', $gap->message(2026), $gap->value.' does not name the year');
        }

        $this->assertStringNotContainsString('2026', FundingGap::Unlinked->message(2026));
    }

    public function test_only_the_blind_states_may_claim_the_bands_are_missing(): void
    {
        // The two non-blind states draw their bands on screen. Telling a reader
        // the funding bands are missing while they are looking at them is the
        // confident wrong answer this whole layer exists to stop, so the
        // sentence is fenced to the states where it is true.
        foreach ([FundingGap::NoBudget, FundingGap::LinkedNoBudget] as $blind) {
            $this->assertStringContainsString('funding bands are missing', $blind->message(2026));
        }

        foreach ([FundingGap::LinkedUnbudgeted, FundingGap::Unlinked] as $banded) {
            $this->assertStringNotContainsString('bands are missing', $banded->message(2026));
        }
    }

    public function test_the_unlinked_notice_says_linking_can_raise_the_bands(): void
    {
        // It used to call linking cosmetic ("it only sharpens which line the
        // money comes from"), and for a reader whose Student Loans line already
        // paid the loans, linking raised the ceiling from $582 to $1,030. The
        // notice is how the app asks which line pays the debts, so it has to
        // say the answer matters.
        $message = FundingGap::Unlinked->message(2026);

        $this->assertStringNotContainsString('only sharpens', $message);
        $this->assertStringContainsString('link your debts to it', $message);
        $this->assertStringContainsString('can reach higher', $message);
    }

    public function test_the_fix_travels_with_the_notice(): void
    {
        // "Link a debt" is the wrong instruction for a reader whose debt is
        // already linked, and sends them to redo what they did.
        $this->assertSame('debt-advisor.debts', FundingGap::Unlinked->actionRoute());

        foreach ([FundingGap::NoBudget, FundingGap::LinkedNoBudget, FundingGap::LinkedUnbudgeted] as $gap) {
            $this->assertSame('budget.index', $gap->actionRoute());
        }
    }

    public function test_the_linked_states_are_the_ones_that_warn(): void
    {
        // The severity ladder: a warning that fires in every state is one
        // nobody reads. Linking is optional, so failing to link is muted;
        // linking and then funding nothing is a contradiction the reader made.
        $this->assertSame('alert-warning', FundingGap::LinkedNoBudget->alertClass());
        $this->assertSame('alert-warning', FundingGap::LinkedUnbudgeted->alertClass());
        $this->assertSame('alert-info', FundingGap::NoBudget->alertClass());
        $this->assertSame('alert-secondary', FundingGap::Unlinked->alertClass());
    }
}
