<?php

namespace App\Mcp\Figures;

use App\Giving\GivingLine;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingYear;
use App\Models\GivingCause;
use App\Support\Money;

/**
 * One year of giving as the Overview reads it (GivingYear::load(), whose
 * GivingSummary is the one statement of the arithmetic — docs/giving-rules.md):
 * the plan, what is allocated against it, and each cause's year.
 */
class GivingFigures
{
    /** @return array<string, mixed> */
    public function year(int $year): array
    {
        $giving = GivingYear::load($year);
        $summary = $giving->summary;
        $lines = $giving->lines;
        $budgets = $giving->plan === null ? collect() : app(GivingPoolAdvisor::class)->budgetRows($giving->plan->lineIds(), $year);

        return [
            'year' => $year,
            'has_plan' => $summary->hasPlan(),
            'plan' => $summary->pool === null ? null : Money::plain($summary->pool),
            // The main line alone, as it was before a plan could have more than one.
            'budget_line' => $giving->plan?->category?->name,
            'budget_lines' => array_map(fn (GivingLine $line) => [
                'name' => $line->category->name,
                'main' => $line->isMain,
                'planned' => Money::plain($line->planned),
                'budgeted' => $budgets->has($line->category->id) ? Money::plain((float) $budgets->get($line->category->id)->amount) : null,
                'allocated' => Money::plain($line->used),
            ], $lines->lines),
            'not_on_a_line' => $giving->plan === null ? null : Money::plain($lines->offLine),
            'allocated' => Money::plain($summary->allocated),
            'unallocated' => Money::plain($summary->unallocated()),
            'over_plan_by' => Money::plain($summary->over()),
            'percent_of_plan' => $summary->percentOfPool(),
            'state' => $summary->state(),
            'causes' => $giving->causes->map(function (GivingCause $cause) use ($summary, $giving, $lines) {
                $row = $summary->row($cause->id);

                return [
                    'name' => $cause->name,
                    'kind' => $cause->kind->label(),
                    'year_amount' => $row === null ? null : Money::plain($row['annual']),
                    'share_of_plan_pct' => $row['share'] ?? null,
                    'budget_line' => $row === null ? null : $lines->lineFor($giving->allocationFor($cause))?->category->name,
                ];
            })->values()->all(),
        ];
    }
}
