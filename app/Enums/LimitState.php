<?php

namespace App\Enums;

/**
 * How close a measured figure is to the ceiling it is measured against —
 * see App\Support\LimitWatch and docs/status-reporting.md.
 *
 * Three states rather than two because the whole point of the status page is to
 * report a number that is *climbing*, and a boolean can only report one that
 * has already arrived. Watch is the state that gives an operator time to act.
 */
enum LimitState: string
{
    case Ok = 'ok';
    case Watch = 'watch';
    case Critical = 'critical';

    /** Bootstrap contextual suffix — `text-{$x}`, `bg-{$x}`, `border-{$x}`. */
    public function variant(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Watch => 'warning',
            self::Critical => 'danger',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'OK',
            self::Watch => 'Watch',
            self::Critical => 'Critical',
        };
    }
}
