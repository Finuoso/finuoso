<?php

namespace App\Enums;

/**
 * Which budget report the reader is on — the options of the report selector in
 * the page's top-right slot.
 *
 * Each report is its own route and its own server render rather than a section
 * the browser reveals: the selector names the *page* (the report's card-select
 * rule in docs/budget-planner-rules.md), and computing every report to show one
 * would spend each report's queries on every visit. Adding a report is a case
 * here, a route carrying its name, and a view.
 */
enum BudgetReport: string
{
    case Summary = 'summary';
    case Focus = 'focus';
    case Month = 'month';
    case Forecast = 'forecast';
    case Accuracy = 'accuracy';
    case Seasonality = 'seasonality';
    case Planner = 'planner';
    case Category = 'category';

    public function label(): string
    {
        return match ($this) {
            self::Summary => 'Summary',
            self::Focus => 'Where to Focus',
            self::Month => 'Month in Review',
            self::Forecast => 'Year-End Forecast',
            self::Accuracy => 'Plan Accuracy',
            self::Seasonality => 'Seasonality',
            self::Planner => 'Next-Year Planner',
            self::Category => 'Category Detail',
        };
    }

    /** Every report's route takes the year as its one parameter, which is what x-year-nav passes. */
    public function routeName(): string
    {
        return match ($this) {
            self::Summary => 'reports.budget',
            self::Focus => 'reports.budget.focus',
            self::Month => 'reports.budget.month',
            self::Forecast => 'reports.budget.forecast',
            self::Accuracy => 'reports.budget.accuracy',
            self::Seasonality => 'reports.budget.seasonality',
            self::Planner => 'reports.budget.planner',
            self::Category => 'reports.budget.category',
        };
    }

    /** The path suffix after /reports/budget/{year}, for the year arrows' script. */
    public function pathSuffix(): string
    {
        return $this === self::Summary ? '' : '/'.$this->value;
    }
}
