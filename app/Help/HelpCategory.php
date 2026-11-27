<?php

namespace App\Help;

/**
 * The shelves the help index is laid out on.
 *
 * A string enum owning its own label and blurb, the App\Guidance\RuleState /
 * App\Enums\SavingsGoalStatus idiom, so resources/views/help/index.blade.php
 * holds no copy of the mapping and declaration order *is* display order.
 *
 * Deliberately coarse. Five shelves is enough to find something on a page that
 * lists every topic at once, and a taxonomy with more shelves than topics tells
 * the reader nothing. A topic naming a category that is not here fails
 * HelpRegistryTest rather than landing in an "Other" bucket, because a silent
 * Other bucket is how a taxonomy rots.
 */
enum HelpCategory: string
{
    case GettingStarted = 'getting-started';
    case BringingDataIn = 'bringing-data-in';
    case Budgeting = 'budgeting';
    case PlanningTools = 'planning-tools';
    case Reference = 'reference';

    public function label(): string
    {
        return match ($this) {
            self::GettingStarted => 'Getting started',
            self::BringingDataIn => 'Bringing your data in',
            self::Budgeting => 'Budgeting and tracking',
            self::PlanningTools => 'Planning tools',
            self::Reference => 'Reference',
        };
    }

    /** One line under the heading on the index, saying what is on this shelf. */
    public function description(): string
    {
        return match ($this) {
            self::GettingStarted => 'New here? Start with these.',
            self::BringingDataIn => 'Moving records over from another app, a bank, or a spreadsheet.',
            self::Budgeting => 'Planning a year, tracking what actually happened, and reading the difference.',
            self::PlanningTools => 'Savings goals, debt payoff, life and health insurance, and retirement.',
            self::Reference => 'The details behind a screen, for when you want them.',
        };
    }
}
