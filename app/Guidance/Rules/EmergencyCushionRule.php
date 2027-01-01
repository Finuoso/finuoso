<?php

namespace App\Guidance\Rules;

use App\Enums\LadderStage;
use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Support\EmergencyLadder;
use App\Support\Rate;
use Illuminate\Support\Number;

/**
 * The first rung of the emergency-fund ladder: a modest cushion before extra
 * money goes at an expensive debt.
 *
 * It speaks in the three states where the ladder cannot yet send money at the
 * debt, each with the one thing that moves it on:
 *
 * - **NoFund**: no goal is marked as the emergency fund. Said plainly, with how
 *   to mark one, rather than guessed from a goal's name.
 * - **Unsized**: the fund exists but no cushion has been chosen. The figure is
 *   the user's to pick (seed-never-invent), so the nudge opens the fund's edit
 *   modal on the cushion field and offers no number of its own.
 * - **Cushion**: the fund is below its cushion. It names the gap, and money
 *   past other goals' targets that could close it, which is where the
 *   balanced approach sends a vacation fund's surplus before any debt.
 *
 * Silent in the Payoff stage, where high-apr-vs-savings takes over, and in
 * Reserve, where there is no expensive debt for the ladder to be about. The
 * general "you have no buffer at all" question with no debt in sight is the
 * catalog's thin-cash-buffer, not this. See the emergency-fund ladder rule in
 * docs/savings-goal-rules.md.
 */
class EmergencyCushionRule extends GuidanceRule
{
    public function key(): string
    {
        return 'emergency-cushion';
    }

    public function label(): string
    {
        return 'A starter emergency cushion before paying down expensive debt';
    }

    public function description(): string
    {
        return 'Whether a starter emergency cushion is in place while a high-interest debt is open.';
    }

    /** Just ahead of high-apr-vs-savings: the cushion is the step before it. */
    public function priority(): int
    {
        return 50;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function helpKey(): ?string
    {
        return 'debt-versus-savings';
    }

    public function dormantReason(User $user): ?string
    {
        $rate = EmergencyLadder::highRate();

        return DebtAccount::forUser()->open()->payingDown()->where('apr_pct', '>=', $rate)->doesntExist()
            ? 'once you have a debt at '.Rate::plain($rate).' APR or more'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $ladder = EmergencyLadder::read();
        $debt = $ladder->debt();

        if ($debt === null) {
            return null;
        }

        $rate = rtrim(rtrim(number_format($debt->currentApr(), 2, '.', ''), '0'), '.');
        $context = ['stage' => $ladder->stage->value, 'debt_id' => $debt->id];

        return match ($ladder->stage) {
            LadderStage::NoFund => new Nudge(
                key: $this->key(),
                title: "Set up an emergency fund before paying extra on {$debt->name}",
                body: "Paying down {$debt->name} at {$rate}% works best with a small cushion behind it, so "
                    .'the next surprise bill does not go straight back on the card. None of your savings goals '
                    .'is marked as an emergency fund yet. Create one, or edit the one you have, and choose '
                    .'"Months of expenses" under "Work this out for me". Then set the starter cushion to keep '
                    .'while the debt is paid off.',
                ctaLabel: 'Go to savings goals',
                ctaUrl: route('savings-goals.index'),
                context: $context,
            ),
            LadderStage::Unsized => $this->unsized($ladder, $debt, $rate, $context),
            LadderStage::Cushion => $this->short($ladder, $debt, $context),
            default => null,
        };
    }

    /** @param  array<string, mixed>  $context */
    private function unsized(EmergencyLadder $ladder, DebtAccount $debt, string $rate, array $context): Nudge
    {
        /** @var SavingsGoal $fund */
        $fund = $ladder->funds->first(fn (SavingsGoal $goal) => EmergencyLadder::floorOf($goal) === null);

        return new Nudge(
            key: $this->key(),
            title: "Choose a starter cushion for {$fund->name}",
            body: "While {$debt->name} is paid down at {$rate}%, the balanced approach keeps a modest cushion "
                ."in {$fund->name} and sends the rest toward the debt, then builds the fund to its full target "
                .'once the debt is gone. How big the cushion should be is your call. Enough for a surprise '
                .'repair or an insurance deductible is the usual starting point.',
            ctaLabel: 'Set the cushion',
            ctaUrl: Arrival::url(route('savings-goals.index'), $this->key(), $fund->id, 'cushion'),
            context: $context + ['fund_id' => $fund->id],
        );
    }

    /** @param  array<string, mixed>  $context */
    private function short(EmergencyLadder $ladder, DebtAccount $debt, array $context): Nudge
    {
        $shortfall = $ladder->shortfall();
        $other = $ladder->otherSpare();

        $body = 'Before putting extra toward '.$debt->name.', finish the '.Number::currency((float) $ladder->floor)
            .' cushion you chose. Your emergency fund holds '.Number::currency($ladder->saved)
            .'. Keep paying at least the minimum on the debt meanwhile.';

        if ($other > 0) {
            $body .= ' '.Number::currency($other)." is saved past other goals' targets, which could close "
                .($other >= $shortfall ? 'the whole gap.' : 'part of it.');
        }

        return new Nudge(
            key: $this->key(),
            title: 'Your emergency cushion is '.Number::currency($shortfall).' short',
            body: $body,
            ctaLabel: 'Go to savings goals',
            ctaUrl: route('savings-goals.index'),
            context: $context + ['shortfall' => $shortfall, 'floor' => $ladder->floor],
        );
    }

    /** What the Got it row says brings a dismissal back early; see rearms(). */
    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if your emergency fund moves to another stage, or a different debt is the costly one.';
    }

    /**
     * Back when the stage or the debt changes. A shortfall that merely shrinks
     * is progress, not news; one that reappears after the fund was drawn down
     * moves the stage from Payoff back to Cushion, which re-arms by itself.
     */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['stage'])) {
            return false;
        }

        return $answered['stage'] !== $nudge->context['stage']
            || ($answered['debt_id'] ?? null) !== $nudge->context['debt_id'];
    }
}
