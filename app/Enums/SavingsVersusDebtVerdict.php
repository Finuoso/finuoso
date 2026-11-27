<?php

namespace App\Enums;

/**
 * Whether holding cash beside a debt is the cheaper move or the costlier one.
 *
 * Two cases and no third, because "no opinion" is the *absence* of a verdict
 * rather than a value of one — App\Support\SavingsVersusDebt answers null there,
 * the null-with-a-reason convention GoalTargetRecommendation and
 * PaymentCapacity::$missing both keep. A neutral case would be a value every
 * caller had to remember not to draw.
 */
enum SavingsVersusDebtVerdict: string
{
    /** The debt costs more than the cash earns: paying it down wins. */
    case Adverse = 'adverse';

    /** A promotional rate below what cash earns, with a date to beat. */
    case Favorable = 'favorable';

    /** The Bootstrap contextual class each verdict draws in. */
    public function alertClass(): string
    {
        return match ($this) {
            self::Adverse => 'alert-warning',
            self::Favorable => 'alert-info',
        };
    }
}
