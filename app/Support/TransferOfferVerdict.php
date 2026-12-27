<?php

namespace App\Support;

use App\Enums\OfferKind;
use App\Enums\PaymentTier;
use Illuminate\Support\Number;

/**
 * What to tell someone holding a balance-transfer offer or a loan offer.
 *
 * Advisory and nothing else — it blocks no save, corrects no figure, and stays
 * quiet rather than guessing when an input is missing. That is the footing
 * HistoryPlausibilityService already stands on, and it is what licenses copy
 * this direct: a wrong verdict costs a reader one paragraph of doubt, not a
 * corrupted record.
 *
 * The one thing it refuses to do is lead with the offer. Across every realistic
 * set of terms the payment level moves the total more than the fee does, so
 * when paying more beats transferring, that is the headline and the offer is
 * the footnote. Saying "yes, transfer" to someone who would do better simply
 * paying an extra $100 a month is technically true and practically useless.
 *
 * **Affordability qualifies the copy inside a branch; it never reorders the
 * branches.** The order below — never pays off, then deferred interest, then
 * paying-more-beats-this, then the saving — is load-bearing and was tuned to
 * stop this tool recommending transfers to people whose real problem is the
 * payment. What affordability adds is the other half of that same concern: a
 * "pay more" recommendation the reader's budget cannot fund is no more useful
 * than the transfer advice it replaced. So it changes what the paying-more
 * branch *says* and nothing about when it fires.
 *
 * **Both sides are always read at one payment.** Usually that is today's. An
 * offer that needs more than today's payment is read at the least it takes
 * ($leastPayment), and the copy names that figure, because "saves $1,982" is
 * only true of somebody paying it.
 *
 * A null or blind $affordability must produce byte-identical copy to what this
 * class produced before it existed. TransferOfferVerdictTest asserts that by
 * comparing the two results to each other rather than to a literal, so they
 * cannot drift.
 */
final readonly class TransferOfferVerdict
{
    private function __construct(
        public string $tone,
        public string $headline,
        public string $detail,
    ) {}

    /**
     * @param  float  $stayCost  total cost of staying put at today's payment, or at $leastPayment
     * @param  float  $transferCost  total cost of transferring at that same payment
     * @param  float  $stayMoreCost  total cost of staying put at the higher payment
     * @param  float  $transferMoreCost  total cost of transferring at the higher payment
     * @param  float  $fee  the one-time transfer fee
     * @param  float  $deferredAtRisk  retroactive interest exposed if not cleared
     * @param  PaymentAffordability|null  $affordability  what funds the higher payment, if known
     * @param  OfferKind  $kind  supplies the nouns, nothing else
     * @param  float|null  $leastPayment  what the offer needs a month, when that is more than today's payment
     * @param  float|null  $currentPayment  today's payment, to say how much more that is
     */
    public static function make(
        ?float $stayCost,
        ?float $transferCost,
        ?float $stayMoreCost,
        ?float $transferMoreCost,
        float $fee,
        float $deferredAtRisk,
        ?PaymentAffordability $affordability = null,
        OfferKind $kind = OfferKind::BalanceTransfer,
        ?float $leastPayment = null,
        ?float $currentPayment = null,
    ): self {
        $noun = $kind->noun();
        // Two fragments, both empty in the ordinary case, so an offer today's
        // payment covers reads exactly as it always did.
        $at = $leastPayment === null ? '' : ' at '.Number::currency($leastPayment).'/mo';
        $needs = $leastPayment === null ? '' : ' It needs at least '.Number::currency($leastPayment).'/mo'
            .($currentPayment === null ? '' : ', '.Number::currency($leastPayment - $currentPayment)
                .' more than you pay now').', so staying put is compared at that same payment.';
        // A never-paid-off side has no total to compare; say so rather than
        // treating null as zero and declaring a winner.
        if ($stayCost === null || $transferCost === null) {
            return new self(
                'warning',
                'One of these never gets paid off.',
                'At this payment the balance outruns the interest, so there is no total to compare. '
                .'Raise the payment and try again — that is the decision that matters here, not the offer.'.$needs,
            );
        }

        $saving = round($stayCost - $transferCost, 2);

        if ($deferredAtRisk > 0) {
            return new self(
                'danger',
                'This offer defers interest rather than waiving it — and you would not clear it in time.',
                'At this payment, '.Number::currency($deferredAtRisk).' of interest would be charged '
                .'retroactively the month the promotion ends, on top of everything after. Deferred interest '
                .'is only a deal if the balance reaches zero before the deadline; otherwise it is the most '
                .'expensive way to borrow on this page.'.$needs,
            );
        }

        // The honest lead: paying more, changing nothing else, beats the offer.
        //
        // When the transfer *also* loses against simply doing nothing, that has
        // to be said in the same breath. "Pay more" alone is true but reads as
        // though the offer were merely second-best, and a reader who cannot
        // raise the payment would take it — which is the one outcome this
        // paragraph exists to prevent.
        if ($stayMoreCost !== null && $stayMoreCost < $transferCost) {
            $alsoLoses = $saving < 0
                ? ' And at '.($leastPayment === null ? 'your current payment' : Number::currency($leastPayment).'/mo').' the '.$noun.' is not second-best but actively worse: it '
                    .'costs '.Number::currency(abs($saving)).' more than leaving the balance alone.'
                : '';

            // The table below this paragraph shows all four cells, so if the
            // transfer wins at the higher payment the verdict has to say so —
            // a headline a reader can disprove by glancing down is worse than
            // a longer one.
            $edgesBack = $transferMoreCost !== null && $transferMoreCost < $stayMoreCost - 0.005
                ? ' At that higher payment the '.$noun.' does edge back ahead, by '
                    .Number::currency($stayMoreCost - $transferMoreCost).' — worth having, but a fraction '
                    .'of what raising the payment does on its own.'
                : '';

            // The unfundable case: the advice above is arithmetically right and
            // useless, because the payment it turns on is not one this reader
            // can make. Say the whole thing, and hand off to the affordable
            // comparison rather than repeating a recommendation they cannot act
            // on.
            if ($affordability?->tier === PaymentTier::Unfunded && $affordability->qualifies()) {
                return new self(
                    $saving < 0 ? 'danger' : 'warning',
                    'Paying more would beat this offer — but nothing here would fund that payment.',
                    'Putting more against the balance each month would cost '
                    .Number::currency($transferCost - $stayMoreCost).' less than taking the '.$noun.'. '
                    .'That payment is about '.Number::currency($affordability->overBudget).'/mo beyond what '
                    .'your budget and income cover, though, so it is not a plan you could hold. The best '
                    .'move you can actually fund is below.'
                    .$alsoLoses.$needs,
                );
            }

            // Both savings tiers, asked through fromSavings() rather than by
            // naming the pair: this sentence is about the money coming out of a
            // balance at all, and which half of the balance it lands in is the
            // band's business, not this verdict's.
            $fromSavings = $affordability?->tier->fromSavings() && $affordability->qualifies()
                ? ' That payment is above what your budget covers, though — about '
                    .Number::currency($affordability->overBudget).'/mo of it would come out of savings.'
                : '';

            return new self(
                $saving < 0 ? 'danger' : 'warning',
                'Paying more beats taking this offer.',
                'Keeping the balance where it is and putting more against it each month costs '
                .Number::currency($transferCost - $stayMoreCost).' less than transferring — and there is no '
                .'fee, no deadline and no new account. The offer is not the lever here; the payment is.'
                .$alsoLoses.$edgesBack.$fromSavings.$needs,
            );
        }

        if ($saving > 0) {
            return new self(
                'success',
                'This '.$noun.' is worth taking'.$at.' — it saves '.Number::currency($saving).'.',
                'That is after the '.Number::currency($fee).' fee. '.match ($kind) {
                    OfferKind::BalanceTransfer => 'It holds only if the rate after the promotion is what you '
                        .'entered: that number moves this answer further than the fee does.',
                    OfferKind::ConsolidationLoan => 'It holds only if you keep the balance cleared rather than '
                        .'borrowing on it again — a loan pays the card off, it does not close it.',
                }.$needs,
            );
        }

        if ($saving < 0) {
            return new self(
                'danger',
                'This '.$noun.' costs you '.Number::currency(abs($saving)).$at.'.',
                'The '.Number::currency($fee).' fee and '.match ($kind) {
                    OfferKind::BalanceTransfer => 'the rate that applies once the promotion ends outweigh what '
                        .'the promotional period saves.',
                    OfferKind::ConsolidationLoan => "the loan's own rate over its term outweigh what it saves "
                        .'against your current rate.',
                }.' Staying put is cheaper.'.$needs,
            );
        }

        return new self(
            'warning',
            'This '.$noun.' makes almost no difference'.$at.'.',
            'The fee cancels out what the '.match ($kind) {
                OfferKind::BalanceTransfer => 'promotional rate',
                OfferKind::ConsolidationLoan => 'lower rate',
            }.' saves. Neither choice is wrong; neither is worth the paperwork either.'.$needs,
        );
    }

    /**
     * How many months of interest at today's rate the fee is worth — the rule
     * of thumb a reader can check without the app. If the promotion is shorter
     * than this and the balance barely moves, the fee cannot pay for itself.
     *
     * Null when the balance accrues nothing, where the ratio is meaningless
     * rather than infinite.
     */
    public static function feeInMonthsOfInterest(float $balance, float $aprPct, float $fee): ?float
    {
        $monthlyInterest = $balance * $aprPct / 1200;

        return $monthlyInterest <= 0 ? null : round($fee / $monthlyInterest, 1);
    }
}
