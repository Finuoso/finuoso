<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * What the edit-debt modal says about a debt's payoff constraints while they
 * are being typed.
 *
 * The two constraints are not a pair and the copy is what has to say so. A
 * balance target is a *floor* — it only ever lowers what gets paid, stopping
 * the debt early and holding it there. A pay-by date is a *deadline*, and the
 * only input in the app that raises a payment. Both are optional and they
 * compose, so all four combinations are reachable and two of them used to be
 * silent no-ops with nothing on screen to say so:
 *
 *   - a target with no date never changes a payment at all;
 *   - a date whose required payment lands at or under the minimum does nothing.
 *
 * Copy lives here rather than in the controller or in JS for the reason
 * TransferOfferVerdict does: the arithmetic behind it (DebtPayoffCalculator's
 * promo rate step) has one home, and a second phrasing of the same answer is
 * how two surfaces start disagreeing.
 *
 * `caveat` is separate from `text` because it is not about what the fields
 * demand — it is the one thing a reader cannot otherwise discover, that a
 * targeted debt is counted as finished by the projection while it still owes
 * the target and still spends its payment every month. The screens now say so
 * themselves — the date reads "Targets met", with what is still owed, through the
 * debt-free-label component — so this is the explanation behind that word rather
 * than the only place it is admitted. See the payoff-constraint rule.
 */
final readonly class PayoffConstraintNotice
{
    public function __construct(
        public string $text,
        public ?string $caveat = null,
    ) {}

    /**
     * @param  array{target: float, minimum: float, required: float|null, committed: float, promo_months: int}  $requirement
     */
    public static function of(array $requirement, ?Carbon $payBy): self
    {
        $target = $requirement['target'];
        $minimum = $requirement['minimum'];
        $required = $requirement['required'];

        $where = $target > 0
            ? self::money($target)
            : 'a zero balance';

        $caveat = $target > 0
            ? 'While it holds at '.self::money($target).', this debt keeps paying its committed amount every '
                .'month, and the projection counts it as finished — so the advisor shows the month it reaches '
                .'the target as "Targets met", with the balance still owed, rather than as debt-free. Interest '
                .'on the held balance is not counted.'
            : null;

        // No deadline: the target, if any, can only ever stop the debt early.
        if ($required === null) {
            if ($target <= 0) {
                return new self(
                    'No constraint set — this debt is paid its '.self::money($minimum)
                        .' minimum, and the plan decides what extra it gets.',
                );
            }

            return new self(
                'A target on its own never raises a payment. This debt keeps paying its '
                    .self::money($minimum).' minimum and stops at '.self::money($target).' instead of zero.',
                $caveat,
            );
        }

        $by = $payBy?->format('M Y') ?? 'the date';

        if ($required <= $minimum + 0.005) {
            return new self(
                'This debt already reaches '.$where.' by '.$by.' at its '.self::money($minimum)
                    .' minimum, so the date asks for nothing extra.',
                $caveat,
            );
        }

        return new self(
            'Reaching '.$where.' by '.$by.' needs '.self::money($required).'/mo — above this debt\'s '
                .self::money($minimum).' minimum, so that is what the plan commits to it every month.',
            $caveat,
        );
    }

    /** @return array{text: string, caveat: string|null} */
    public function toArray(): array
    {
        return ['text' => $this->text, 'caveat' => $this->caveat];
    }

    private static function money(float $amount): string
    {
        return Number::currency($amount);
    }
}
