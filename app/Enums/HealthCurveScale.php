<?php

namespace App\Enums;

/**
 * How the health Overview's break-even chart lays its money axis out.
 *
 * `Log` is log(1 + x), not a plain log: the axis has to start at $0, which a
 * plain log cannot draw. It gives $0–1K, $1K–10K and $10K–100K the same width,
 * which is where the deductibles and out-of-pocket maximums happen to spread.
 * Only the x axis ever takes it — yearly costs span a few times over, not
 * orders of magnitude. Stored as the `health.curve_scale` view preference;
 * see the curve-drivers rule in docs/health-insurance-rules.md.
 */
enum HealthCurveScale: string
{
    case Linear = 'linear';

    case Log = 'log';

    public function label(): string
    {
        return match ($this) {
            self::Linear => 'Linear',
            self::Log => 'Log',
        };
    }
}
