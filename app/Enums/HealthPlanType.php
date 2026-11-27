<?php

namespace App\Enums;

/**
 * What the insurer calls the plan. A label only: nothing in the estimate keys
 * off it. HSA eligibility in particular is its own flag on the plan, because
 * "HDHP" is a marketing word while eligibility is a set of IRS figures — and
 * since 2026 some bronze and catastrophic marketplace plans qualify too.
 */
enum HealthPlanType: string
{
    case Ppo = 'ppo';
    case Hmo = 'hmo';
    case Epo = 'epo';
    case Pos = 'pos';
    case Hdhp = 'hdhp';

    public function label(): string
    {
        return match ($this) {
            self::Ppo => 'PPO',
            self::Hmo => 'HMO',
            self::Epo => 'EPO',
            self::Pos => 'POS',
            self::Hdhp => 'HDHP',
        };
    }
}
