<?php

namespace App\Enums;

/**
 * Which unit the budget report's Net Cash Flow gauge reads in.
 *
 * Deliberately *not* App\Enums\ReportGaugeView, next door, even though both are
 * a card-header select on a gauge and both name a monthly average. The two cards
 * do different things with the choice. The spend gauge's two views are two
 * different readings — a whole-year progress dial and a per-tracked-month pace
 * dial — while these two are one reading in two units: both the net and the plan
 * it is measured against divide by the same elapsed months, so the needle sits in
 * exactly the same place either way and only the figures under it change. Sharing
 * one enum would mean one of the two cards wearing a label that lies about what
 * its select does, which is the thing the labels exist to prevent.
 *
 * Stored as the `report.cash_gauge_view` view preference. Like the spend gauge's
 * key it governs one card and overrides `report.amount_display` there; see the
 * report's card-select rule in docs/budget-planner-rules.md.
 */
enum ReportCashGaugeView: string
{
    case YearToDate = 'year_to_date';

    case MonthlyAverage = 'monthly_average';

    public function label(): string
    {
        return match ($this) {
            self::YearToDate => 'Year to Date',
            self::MonthlyAverage => 'Monthly Average',
        };
    }
}
