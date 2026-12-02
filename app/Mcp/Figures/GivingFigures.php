<?php

namespace App\Mcp\Figures;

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

        return [
            'year' => $year,
            'has_plan' => $summary->hasPlan(),
            'plan' => $summary->pool === null ? null : Money::plain($summary->pool),
            'budget_line' => $giving->plan?->category?->name,
            'allocated' => Money::plain($summary->allocated),
            'unallocated' => Money::plain($summary->unallocated()),
            'over_plan_by' => Money::plain($summary->over()),
            'percent_of_plan' => $summary->percentOfPool(),
            'state' => $summary->state(),
            'causes' => $giving->causes->map(function (GivingCause $cause) use ($summary) {
                $row = $summary->row($cause->id);

                return [
                    'name' => $cause->name,
                    'kind' => $cause->kind->label(),
                    'year_amount' => $row === null ? null : Money::plain($row['annual']),
                    'share_of_plan_pct' => $row['share'] ?? null,
                ];
            })->values()->all(),
        ];
    }
}
