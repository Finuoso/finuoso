<?php

namespace App\Enums;

/**
 * Which window the budget report's spending gauge reads its budget over.
 *
 * `AnnualTotal` is a progress dial: the year's actual so far against the whole
 * twelve-month budget, deliberately *not* prorated, so the needle sitting low in
 * March means what it looks like. That holds only while every finished month is
 * tracked; with one missing, it is measured against the tracked months' share of
 * the budget and says so. `MonthlyAverage` is a pace dial: the average
 * across the months that actually carry data, against one month's budget.
 *
 * The second one exists because the first cannot be made honest by proration.
 * A prorated reference divides by *calendar* months elapsed, so a user who has
 * tracked through June while it is August is shown six months of spending against
 * eight months of budget and reads a surplus that is only the missing months.
 * Months with data is the denominator that answers the question actually asked;
 * see the report's card-select rule in docs/budget-planner-rules.md.
 *
 * Stored as the `report.gauge_view` view preference. It governs one card, and on
 * that card it **overrides** the View menu's `report.amount_display`: both are a
 * choice of unit, and letting a page-wide "Per month" argue with a card-local
 * "Annual total" would leave the reader no way to tell which one the needle
 * obeyed. App\Enums\ReportCashGaugeView is the same arrangement on the Net Cash
 * Flow card, and the docblock there says why it is not this enum.
 */
enum ReportGaugeView: string
{
    case AnnualTotal = 'annual_total';

    case MonthlyAverage = 'monthly_average';

    public function label(): string
    {
        return match ($this) {
            self::AnnualTotal => 'Annual total',
            self::MonthlyAverage => 'Monthly average',
        };
    }
}
