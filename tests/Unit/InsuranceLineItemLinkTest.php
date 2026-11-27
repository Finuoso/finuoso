<?php

namespace Tests\Unit;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use PHPUnit\Framework\TestCase;

class InsuranceLineItemLinkTest extends TestCase
{
    /**
     * The invariant the matrix is built on, and the reason it is a test rather
     * than a derivation.
     *
     * InsuranceNeedsProjector suffix-sums the cumulative kinds, so a source that
     * yields a *balance* must never serve one: the same dollars would be counted
     * once per remaining horizon year. That is exactly what an alternate income
     * linked to a retirement balance used to do — a $500k pot subtracting $10m
     * from a twenty-year need.
     */
    public function test_no_balance_source_serves_a_cumulative_kind(): void
    {
        foreach (InsuranceLineItemLink::cases() as $link) {
            foreach ($link->kinds() as $kind) {
                $this->assertFalse(
                    $link->isBalance() && $kind->isCumulative(),
                    "{$link->value} yields a balance and must not serve the cumulative kind {$kind->value}",
                );
            }
        }
    }

    /** A source that serves nothing is unreachable — the picker would never offer it. */
    public function test_every_source_serves_at_least_one_kind(): void
    {
        foreach (InsuranceLineItemLink::cases() as $link) {
            $this->assertNotEmpty($link->kinds(), "{$link->value} serves no kind");
        }
    }

    public function test_the_matrix_reads_the_same_from_either_side(): void
    {
        foreach (InsuranceLineItemLink::cases() as $link) {
            foreach (InsuranceLineItemKind::cases() as $kind) {
                $this->assertSame(
                    $link->servesKind($kind),
                    in_array($link, InsuranceLineItemLink::forKind($kind), true),
                    "forKind() and kinds() disagree about {$kind->value} x {$link->value}",
                );
            }
        }
    }

    /** The one two-sided source: the kind picks which side of the balance is read. */
    public function test_an_account_serves_both_liabilities_and_assets(): void
    {
        $this->assertSame(
            [InsuranceLineItemKind::Liability, InsuranceLineItemKind::Asset],
            InsuranceLineItemLink::Account->kinds(),
        );
    }

    public function test_retirement_is_a_balance_for_assets_and_a_flow_for_income(): void
    {
        $this->assertSame([InsuranceLineItemKind::Asset], InsuranceLineItemLink::RetirementTotal->kinds());
        $this->assertTrue(InsuranceLineItemLink::RetirementTotal->isBalance());

        $this->assertSame([InsuranceLineItemKind::AlternateIncome], InsuranceLineItemLink::RetirementIncome->kinds());
        $this->assertFalse(InsuranceLineItemLink::RetirementIncome->isBalance());
    }

    /** Only a source that supplies its own start year overrides the year window. */
    public function test_only_the_drawdown_owns_its_timing(): void
    {
        foreach (InsuranceLineItemLink::cases() as $link) {
            $this->assertSame(
                $link === InsuranceLineItemLink::RetirementIncome,
                $link->ownsTiming(),
                "{$link->value} disagrees about owning its timing",
            );
        }
    }

    /** Both strings are drawn under the modal's picker, so neither may be blank. */
    public function test_every_source_labels_and_describes_itself(): void
    {
        foreach (InsuranceLineItemLink::cases() as $link) {
            $this->assertNotSame('', $link->label());
            $this->assertNotSame('', $link->description());
        }
    }

    /** Only the two record-bound sources take a linked_id. */
    public function test_only_record_bound_sources_require_an_id(): void
    {
        $this->assertTrue(InsuranceLineItemLink::DebtAccount->requiresId());
        $this->assertTrue(InsuranceLineItemLink::Account->requiresId());
        $this->assertFalse(InsuranceLineItemLink::RetirementTotal->requiresId());
        $this->assertFalse(InsuranceLineItemLink::RetirementIncome->requiresId());
    }
}
