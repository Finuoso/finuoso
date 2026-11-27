<?php

namespace App\Guidance;

/**
 * How loudly a nudge is drawn. Two levels only, on purpose: guidance that can
 * shout in three different ways stops meaning anything.
 *
 * Info is the default and covers every "here is the next thing to do" nudge.
 * Warning is for a nudge about something already going wrong — the plan and the
 * reality have diverged — which today is OverBudgetRule alone.
 *
 * An enum rather than a bare string because the alternative is a whitelist of
 * class names living in a Blade file: both surfaces have to agree on the mapping,
 * and App\Enums is full of precedent for exactly this shape.
 */
enum Severity: string
{
    case Info = 'info';
    case Warning = 'warning';

    /** Bootstrap contextual suffix — `alert-info`, `border-warning`, and so on. */
    public function variant(): string
    {
        return $this->value;
    }

    /**
     * What the call to action is drawn as. Not variant(): a `btn-info` on an
     * `alert-info` is the same color as the box it sits in and stops reading as
     * a button, so the ordinary case takes the app's primary and only a warning
     * carries its own color through.
     */
    public function buttonVariant(): string
    {
        return $this === self::Warning ? 'warning' : 'primary';
    }
}
