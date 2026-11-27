<?php

namespace Tests\Unit;

use App\Enums\InsuranceLineItemKind;
use PHPUnit\Framework\TestCase;

/**
 * The needs-analysis line-item modal draws description() and effect() under its
 * Kind picker, and effect() is derived from isCumulative()/isSubtracted() so the
 * copy cannot claim something the projector does not do. These pin that: a kind
 * added later with prose contradicting its own predicates fails here rather than
 * misleading a user about how their figure is counted.
 */
class InsuranceLineItemKindTest extends TestCase
{
    public function test_every_kind_describes_itself(): void
    {
        foreach (InsuranceLineItemKind::cases() as $kind) {
            $this->assertNotSame('', trim($kind->description()), "{$kind->value} has no description");
            $this->assertNotSame('', trim($kind->effect()), "{$kind->value} has no effect line");
        }
    }

    public function test_effect_names_every_remaining_year_for_exactly_the_cumulative_kinds(): void
    {
        foreach (InsuranceLineItemKind::cases() as $kind) {
            $this->assertSame(
                $kind->isCumulative(),
                str_contains($kind->effect(), 'every year after it'),
                "{$kind->value}'s effect line disagrees with isCumulative()",
            );
        }
    }

    public function test_effect_says_reduces_for_exactly_the_subtracted_kinds(): void
    {
        foreach (InsuranceLineItemKind::cases() as $kind) {
            $this->assertSame(
                $kind->isSubtracted(),
                str_starts_with($kind->effect(), 'Reduces'),
                "{$kind->value}'s effect line disagrees with isSubtracted()",
            );
        }
    }

    public function test_the_four_combinations_read_as_expected(): void
    {
        $this->assertSame(
            'Adds to the need in the year of death only.',
            InsuranceLineItemKind::CostAtDeath->effect(),
        );
        $this->assertSame(
            'Adds to the need, counted for the year of death and every year after it.',
            InsuranceLineItemKind::OngoingCost->effect(),
        );
        $this->assertSame(
            'Reduces the need in the year of death only.',
            InsuranceLineItemKind::Asset->effect(),
        );
        $this->assertSame(
            'Reduces the need, counted for the year of death and every year after it.',
            InsuranceLineItemKind::AlternateIncome->effect(),
        );
    }
}
