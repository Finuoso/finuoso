<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\User;
use App\Support\PromoGoals;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * An ordinary promotional rate running out.
 *
 * Less urgent than deferred interest — nothing is charged retroactively — but
 * it is still a payment that is about to get worse without anyone doing
 * anything, and the window in which a transfer or a bigger payment can be
 * arranged is exactly this one.
 *
 * Deliberately excludes deferred-interest debts: those have their own rule with
 * its own far sharper copy, and two nudges about the same card would read as a
 * bug rather than as emphasis.
 */
class PromoRateEndingRule extends GuidanceRule
{
    private const MONTHS_AHEAD = 3;

    public function key(): string
    {
        return 'promo-ending';
    }

    public function label(): string
    {
        return 'Promotional rate ending soon';
    }

    public function description(): string
    {
        return 'Debts whose promotional APR expires within three months.';
    }

    public function helpKey(): ?string
    {
        return 'debt-promotional-rates';
    }

    public function priority(): int
    {
        return 30;
    }

    /** Also in the email digest, for a reader who has stopped signing in (docs/prompt-rules.md). */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return DebtAccount::forUser()->open()->whereNotNull('promo_ends_on')->doesntExist()
            ? 'once you have a debt with a promotional rate'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $ending = DebtAccount::forUser()->open()
            ->where('deferred_interest', false)
            ->whereNotNull('promo_ends_on')
            ->whereBetween('promo_ends_on', [UserClock::today(), UserClock::today()->addMonths(self::MONTHS_AHEAD)])
            ->orderBy('promo_ends_on')
            ->get();

        // A goal that will have the money is a decision already made.
        $ending = PromoGoals::onto($ending)->reject(fn (DebtAccount $debt) => $debt->promoGoal?->covers)->values();

        if ($ending->isEmpty()) {
            return null;
        }

        $first = $ending->first();
        $count = $ending->count();

        return new Nudge(
            key: $this->key(),
            title: $count > 1
                ? "{$count} promotional rates end within {$this->monthsLabel()}"
                : "{$first->name}'s promotional rate ends ".$first->promo_ends_on->format('M j, Y'),
            body: $count > 1
                ? 'Each of these goes back to its regular APR, so the same balance starts costing more. '
                    .'It is worth deciding now whether to clear them, move them, or simply pay more.'
                : 'The rate goes from '.$this->rate($first->promo_apr_pct).'% back to '
                    .$this->rate($first->apr_pct).'% on a balance of '
                    .Number::currency((float) $first->balance).'. Clearing it first, or moving it, is '
                    .'cheaper than letting the rate step up under it.',
            ctaLabel: 'Compare your options',
            ctaUrl: route('debt-advisor.analyzer'),
            context: ['debt_ids' => $ending->pluck('id')->all()],
        );
    }

    private function monthsLabel(): string
    {
        return self::MONTHS_AHEAD.' months';
    }

    private function rate(?string $pct): string
    {
        return rtrim(rtrim((string) $pct, '0'), '.') ?: '0';
    }
}
