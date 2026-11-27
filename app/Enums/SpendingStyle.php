<?php

namespace App\Enums;

enum SpendingStyle: int
{
    case Fixed = 0;
    case Variable = 1;
    case Discretionary = 2;

    public function label(): string
    {
        return match ($this) {
            self::Fixed => 'Fixed',
            self::Variable => 'Variable',
            self::Discretionary => 'Discretionary',
        };
    }

    /**
     * Bootstrap theme color for this style — shared by the planner's row badges
     * and the Type button group in the New/Edit Category modals, so a category's
     * color means the same thing wherever it is shown.
     */
    public function color(): string
    {
        return match ($this) {
            self::Fixed => 'secondary',
            self::Variable => 'primary',
            self::Discretionary => 'warning',
        };
    }
}
