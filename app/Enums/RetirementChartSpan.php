<?php

namespace App\Enums;

/**
 * How much of the retirement Overview's balance axis to draw.
 *
 * `Auto` is the default and is resolved in the browser from the life stage
 * the axis payload already carries: the saving years while there is still
 * money going in, the whole plan once there is not. A twenty-five-year-old's
 * chart otherwise spends most of its width on a drawdown forty years away, and
 * the post-retirement tail can set the y scale and flatten the very years
 * their contribution moves. Stored as the `retirement.chart_span` view
 * preference; see the stage rule in docs/retirement-rules.md.
 */
enum RetirementChartSpan: string
{
    case Auto = 'auto';

    case SavingYears = 'saving_years';

    case WholePlan = 'whole_plan';

    public function label(): string
    {
        return match ($this) {
            self::Auto => 'For my stage',
            self::SavingYears => 'Saving years',
            self::WholePlan => 'Whole plan',
        };
    }
}
